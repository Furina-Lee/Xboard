<?php

namespace Tests\Unit\WebSocket;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\DeviceStateService;
use App\Services\NodeRegistry;
use App\WebSocket\NodeConnectionState;
use App\WebSocket\NodeWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Mockery;
use Tests\Support\FakeNodeConnection;
use Tests\TestCase;
use Workerman\Events\EventInterface;
use Workerman\Timer;
use Workerman\Worker;

class NodeWorkerTest extends TestCase
{
    use RefreshDatabase;

    private NodeWorker $worker;

    /** The Workerman worker carrying the callbacks exactly as they are wired in production. */
    private Worker $callbacks;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cache.default', 'array');

        $devices = Mockery::mock(DeviceStateService::class);
        $devices->shouldReceive('clearNodesDevices')->andReturn([])->byDefault();
        $devices->shouldReceive('clearAllNodeDevices')->andReturn([])->byDefault();
        $this->app->instance(DeviceStateService::class, $devices);

        $this->worker = new NodeWorker('127.0.0.1', 0);
        $reflection = new \ReflectionClass($this->worker);
        $reflection->getMethod('setupCallbacks')->invoke($this->worker);
        $this->callbacks = $reflection->getProperty('worker')->getValue($this->worker);
    }

    protected function tearDown(): void
    {
        foreach (NodeRegistry::getConnectedNodeIds() as $nodeId) {
            NodeRegistry::remove($nodeId);
        }
        foreach (NodeRegistry::getConnectedMachineIds() as $machineId) {
            NodeRegistry::removeMachine($machineId);
        }
        $workers = array_filter(Worker::getAllWorkers(), fn($worker) => $worker !== $this->callbacks);
        (new \ReflectionClass(Worker::class))->setStaticPropertyValue('workers', $workers);
        parent::tearDown();
    }

    private function failNextQuery(): void
    {
        DB::connection()->beforeExecuting(function () {
            static $failed = false;
            if (!$failed) {
                $failed = true;
                throw new \RuntimeException('Simulated DB disconnect');
            }
        });
    }

    private function connect(FakeNodeConnection $conn, ServerMachine $machine): void
    {
        ($this->callbacks->onWebSocketConnect)($conn, "/ws?machine_id={$machine->id}&token={$machine->token}");
    }

    public function test_socket_state_preserves_workerman_context_and_cancels_the_timer_once(): void
    {
        [$machine, $nodes] = $this->makeMachineWithNodes(2);
        $conn = new FakeNodeConnection();
        $context = $conn->context = (object) ['streamSending' => true];
        $loop = Mockery::mock(EventInterface::class);
        $loop->shouldReceive('delay')->once()->andReturn(123);
        $loop->shouldReceive('offDelay')->once()->with(123)->andReturn(true);
        $event = new \ReflectionProperty(Timer::class, 'event');
        $previous = $event->getValue();
        Timer::init($loop);
        try {
            ($this->callbacks->onConnect)($conn);
            $state = NodeConnectionState::forConnection($conn);
            $this->assertSame(123, $state->authTimer);
            $this->assertNotSame($state, NodeConnectionState::forConnection(new FakeNodeConnection()));
            $this->connect($conn, $machine);
            $this->assertSame($context, $conn->context);
            $this->assertTrue($context->streamSending);
            $this->assertNull($state->authTimer);
            $this->assertSame($machine->id, $state->machineId);
            $this->assertSame($nodes, $state->machineNodeIds);
            foreach (['authTimer', 'nodeId', 'machineId', 'machineNodeIds'] as $field) {
                $this->assertFalse(property_exists($conn, $field));
            }
            ($this->callbacks->onClose)($conn);
        } finally {
            $event->setValue(null, $previous);
        }
    }

    public function test_machine_handshake_is_acknowledged_before_any_full_sync(): void
    {
        [$machine, $nodes] = $this->makeMachineWithNodes(2);
        $conn = new FakeNodeConnection();

        $this->connect($conn, $machine);

        $this->assertSame(['auth.success'], $conn->sentEvents());
        $this->assertSame($nodes, $conn->sent[0]['data']['node_ids']);
        $this->assertTrue($conn->sent[0]['data']['traffic_report_ack']);
    }

    public function test_legacy_mx_node_still_advertises_traffic_ack_and_queues_its_sync(): void
    {
        admin_setting(['server_token' => 'test-token']);
        [, $nodes] = $this->makeMachineWithNodes(1);
        $conn = new FakeNodeConnection();
        ($this->callbacks->onWebSocketConnect)($conn, "/ws?node_id={$nodes[0]}&token=test-token");
        $this->assertSame(['auth.success'], $conn->sentEvents());
        $this->assertTrue($conn->sent[0]['data']['traffic_report_ack']);
        $this->drain();
        $this->assertSame(['auth.success', 'sync.config', 'sync.users'], $conn->sentEvents());
        $this->assertSame('mx', $conn->sent[1]['data']['config']['protocol']);
    }

    public function test_replaced_machine_close_cannot_clear_current_devices_or_cancel_sync(): void
    {
        [$machine, $nodes] = $this->makeMachineWithNodes(2);
        $stale = new FakeNodeConnection();
        $current = new FakeNodeConnection();
        app(DeviceStateService::class)->shouldReceive('clearNodesDevices')->twice()->with($nodes)->andReturn([]);
        $this->connect($stale, $machine);
        $this->connect($current, $machine);
        ($this->callbacks->onClose)($stale);
        $this->drain();

        $this->assertSame($current, NodeRegistry::getMachine($machine->id));
        foreach ($nodes as $id) {
            $this->assertTrue(Cache::has("node_ws_alive:{$id}"));
            $this->assertSame($current, NodeRegistry::get($id));
        }
        $this->assertSame(['auth.success', 'sync.config', 'sync.users', 'sync.config', 'sync.users'], $current->sentEvents());
    }

    public function test_cache_failure_while_closing_cannot_leave_half_registered_machines(): void
    {
        [$machine, $nodes] = $this->makeMachineWithNodes(2);
        $conn = new FakeNodeConnection();
        $this->connect($conn, $machine);

        Cache::shouldReceive('forget')->once()->with("node_ws_alive:{$nodes[0]}")->andThrow(new \RuntimeException('Offline'));
        Cache::shouldReceive('forget')->once()->with("node_ws_alive:{$nodes[1]}");
        app(DeviceStateService::class)->shouldReceive('clearNodesDevices')->once()->with($nodes)->andReturn([]);
        ($this->callbacks->onClose)($conn);

        $this->assertSame(0, NodeRegistry::count());
        $this->assertSame(0, NodeRegistry::machineCount());
        $this->assertSame(0, $this->worker->drainFullSyncQueue());
        $this->assertSame(['auth.success'], $conn->sentEvents());
    }

    public function test_disconnected_empty_machine_is_removed_from_registry(): void
    {
        [$machine] = $this->makeMachineWithNodes(0);
        $conn = new FakeNodeConnection();
        $this->connect($conn, $machine);
        $this->assertSame([], $conn->sent[0]['data']['node_ids']);
        ($this->callbacks->onClose)($conn);
        $this->assertNull(NodeRegistry::getMachine($machine->id));
    }

    public function test_moving_a_node_to_a_second_live_machine_keeps_the_source_available_for_its_other_nodes(): void
    {
        [$source, [$moving, $kept]] = $this->makeMachineWithNodes(2);
        [$target, [$other]] = $this->makeMachineWithNodes(1);
        $old = new FakeNodeConnection();
        $new = new FakeNodeConnection();
        $this->connect($old, $source);
        $this->connect($new, $target);
        $this->drain();
        Server::whereKey($moving)->update(['machine_id' => $target->id]);

        // The destination notification can arrive before the source notification.
        $this->syncNodes($target, [$other, $moving]);
        $this->assertFalse($old->closed);
        $this->assertTrue(NodeRegistry::isOnline($kept));
        $this->assertSame($old, NodeRegistry::getMachine($source->id));
        $this->assertSame($new, NodeRegistry::get($moving));
        $this->syncNodes($source, [$kept]);
        $this->assertSame($new, NodeRegistry::get($moving));
        $this->assertTrue(Cache::has("node_ws_alive:{$moving}"));
        $this->drain();
        $this->assertSame(['sync.config', 'sync.users'], array_slice($new->sentEvents(), -2));
        $this->assertSame($moving, end($new->sent)['data']['node_id']);
        $this->assertTrue(NodeRegistry::send($kept, 'sync.users', ['users' => []]));
        $this->assertSame($kept, end($old->sent)['data']['node_id']);
        ($this->callbacks->onClose)($old);
        $this->assertTrue(NodeRegistry::isOnline($moving));
        $this->assertTrue(NodeRegistry::isOnline($other));
    }

    public function test_switching_to_standalone_before_detach_keeps_the_other_machine_nodes_connected(): void
    {
        admin_setting(['server_token' => 'test-token']);
        [$machine, [$moving, $kept]] = $this->makeMachineWithNodes(2);
        $shared = new FakeNodeConnection();
        $single = new FakeNodeConnection();
        $this->connect($shared, $machine);
        Server::whereKey($moving)->update(['machine_id' => null]);

        // The standalone agent starts before the worker receives the machine update.
        ($this->callbacks->onWebSocketConnect)($single, "/ws?node_id={$moving}&token=test-token");
        $this->assertFalse($shared->closed);
        $this->syncNodes($machine, [$kept]);
        $this->drain();
        $this->assertSame($single, NodeRegistry::get($moving));
        $this->assertTrue(Cache::has("node_ws_alive:{$moving}"));
        $this->assertTrue(NodeRegistry::isOnline($kept));
        $this->assertSame(['auth.success', 'sync.config', 'sync.users'], $single->sentEvents());
        $this->assertSame(['auth.success', 'sync.config', 'sync.users'], $shared->sentEvents());
        $this->assertSame($kept, $shared->sent[1]['data']['node_id']);

        Server::whereKey($moving)->update(['machine_id' => $machine->id]);
        $this->syncNodes($machine, [$kept, $moving]);
        $this->assertTrue($single->closed);
        ($this->callbacks->onClose)($single);
        $this->drain();
        $this->assertTrue(NodeRegistry::isOnline($kept));
        $this->assertSame($shared, NodeRegistry::get($moving));
        $this->assertSame($moving, end($shared->sent)['data']['node_id']);
    }

    public function test_live_removal_clears_only_the_detached_node_and_addition_syncs_once(): void
    {
        [$machine, [$removed, $kept]] = $this->makeMachineWithNodes(2);
        $conn = new FakeNodeConnection();
        $this->connect($conn, $machine);
        app(DeviceStateService::class)->shouldReceive('clearNodesDevices')->twice()->with([$removed])->andReturn([]);
        $this->syncNodes($machine, [$kept]);
        $this->assertFalse(Cache::has("node_ws_alive:{$removed}"));
        $this->assertTrue(Cache::has("node_ws_alive:{$kept}"));
        $this->drain();
        $this->assertSame(['auth.success', 'sync.config', 'sync.users'], $conn->sentEvents());
        $this->assertSame($kept, $conn->sent[1]['data']['node_id']);
        $this->syncNodes($machine, [$kept, $removed]);
        $this->syncNodes($machine, [$kept, $removed]);
        $this->assertTrue(Cache::has("node_ws_alive:{$removed}"));
        $this->drain();
        $this->assertCount(5, $conn->sent);
        $this->assertSame($removed, $conn->sent[3]['data']['node_id']);
    }

    public function test_reassigning_an_offline_node_does_not_leave_it_online_when_cache_cleanup_fails(): void
    {
        [$machine, [$removed, $kept]] = $this->makeMachineWithNodes(2);
        $conn = new FakeNodeConnection();
        $this->connect($conn, $machine);
        app(DeviceStateService::class)->shouldReceive('clearNodesDevices')->once()->with([$removed])
            ->andThrow(new \RuntimeException('Simulated device cache failure'));
        $this->syncNodes($machine, [$kept]);
        $this->assertNull(NodeRegistry::get($removed));
        $this->assertFalse(Cache::has("node_ws_alive:{$removed}"));
        $this->assertTrue(NodeRegistry::isOnline($kept));
        $this->assertTrue(NodeRegistry::sendMachine($machine->id, 'sync.nodes', ['nodes' => [['id' => $kept]]]));
        $this->assertSame('sync.nodes', end($conn->sent)['event']);
    }

    public function test_queued_sync_skips_nodes_disabled_before_the_timer_runs(): void
    {
        [$machine, $nodes] = $this->makeMachineWithNodes(2);
        $conn = new FakeNodeConnection();
        $this->connect($conn, $machine);
        Server::whereKey($nodes[0])->update(['enabled' => false]);
        $this->drain();
        $this->assertSame(['auth.success', 'sync.config', 'sync.users'], $conn->sentEvents());
        $this->assertSame($nodes[1], $conn->sent[1]['data']['node_id']);
    }

    public function test_traffic_retries_during_initial_sync_are_acknowledged_and_accounted_once(): void
    {
        Bus::fake();
        [$machine, $nodes] = $this->makeMachineWithNodes(2);
        $user = User::create([
            'email' => 'sample@example.com', 'password' => 'test', 'uuid' => 'mx-test',
            'token' => str_repeat('a', 32), 'group_id' => 1, 'transfer_enable' => 1000,
            'u' => 0, 'd' => 0, 'banned' => 0,
        ]);
        $conn = new FakeNodeConnection();
        $this->connect($conn, $machine);
        $id = str_repeat('b', 32);
        $msg = json_encode(['event' => 'report.traffic', 'data' => [
            'node_id' => $nodes[1], 'report_id' => $id, 'traffic' => [$user->id => [40, 50]],
        ]]);
        ($this->callbacks->onMessage)($conn, $msg);
        ($this->callbacks->onMessage)($conn, $msg);
        $this->assertSame(['auth.success', 'report.traffic.ack', 'report.traffic.ack'], $conn->sentEvents());
        $this->assertSame(['node_id' => $nodes[1], 'report_id' => $id, 'accepted' => true], $conn->sent[2]['data']);
        $this->assertDatabaseHas('v2_user', ['id' => $user->id, 'u' => 40, 'd' => 50]);
        $this->assertDatabaseCount('node_traffic_reports', 1);
    }

    public function test_failed_device_push_is_requeued_and_does_not_block_other_nodes(): void
    {
        [$machine, $nodes] = $this->makeMachineWithNodes(2);
        $conn = new FakeNodeConnection();
        $this->connect($conn, $machine);
        Redis::shouldReceive('spop')->once()->andReturn($nodes);
        Redis::shouldReceive('sadd')->once()->with('device:push_pending_nodes', $nodes[0]);
        app(DeviceStateService::class)->shouldReceive('getUsersDevices')->once()->andReturn([]);
        $this->failNextQuery();
        (new \ReflectionMethod(NodeWorker::class, 'pushPendingDevices'))->invoke($this->worker);
        $this->assertSame(['auth.success', 'sync.devices'], $conn->sentEvents());
        $this->assertSame($nodes[1], $conn->sent[1]['data']['node_id']);
    }

    public function test_queued_full_sync_is_pushed_for_every_node_of_the_machine(): void
    {
        [$machine, $nodes] = $this->makeMachineWithNodes(2);
        $conn = new FakeNodeConnection();
        $this->connect($conn, $machine);

        $this->drain();

        $this->assertSame(
            ['auth.success', 'sync.config', 'sync.users', 'sync.config', 'sync.users'],
            $conn->sentEvents()
        );
        $this->assertSame($nodes, array_values(array_unique(array_column(array_column(array_slice($conn->sent, 1), 'data'), 'node_id'))));
    }

    public function test_full_sync_is_skipped_for_a_connection_that_closed_while_queued(): void
    {
        [$machine] = $this->makeMachineWithNodes(2);
        $conn = new FakeNodeConnection();
        $this->connect($conn, $machine);

        ($this->callbacks->onClose)($conn);
        $this->drain();

        $this->assertSame(['auth.success'], $conn->sentEvents());
    }

    public function test_full_sync_goes_only_to_the_connection_that_replaced_an_older_one(): void
    {
        [$machine] = $this->makeMachineWithNodes(1);
        $stale = new FakeNodeConnection();
        $current = new FakeNodeConnection();
        $this->connect($stale, $machine);
        $this->connect($current, $machine);

        $this->drain();

        $this->assertSame(['auth.success'], $stale->sentEvents());
        $this->assertSame(['auth.success', 'sync.config', 'sync.users'], $current->sentEvents());
    }

    public function test_database_failure_during_handshake_rejects_the_connection_without_throwing(): void
    {
        [$machine] = $this->makeMachineWithNodes(1);
        $conn = new FakeNodeConnection();
        $this->failNextQuery();

        $this->connect($conn, $machine);

        $this->assertTrue($conn->closed);
        $this->assertSame('error', $conn->closedWith['event']);
        $this->assertSame([], $conn->sentEvents());
    }

    public function test_database_failure_while_handling_a_message_does_not_throw(): void
    {
        [$machine, $nodes] = $this->makeMachineWithNodes(1);
        $conn = new FakeNodeConnection();
        $this->connect($conn, $machine);
        $this->failNextQuery();

        ($this->callbacks->onMessage)($conn, json_encode([
            'event' => 'node.status',
            'data' => ['node_id' => $nodes[0]],
        ]));

        $this->assertFalse($conn->closed);
        $this->drain();
        $this->assertSame(['auth.success', 'sync.config', 'sync.users'], $conn->sentEvents());
    }

    public function test_full_sync_failure_closes_only_the_affected_connection(): void
    {
        [$machine] = $this->makeMachineWithNodes(1);
        $conn = new FakeNodeConnection();
        $this->connect($conn, $machine);
        [$otherMachine] = $this->makeMachineWithNodes(1);
        $otherConn = new FakeNodeConnection();
        $this->connect($otherConn, $otherMachine);
        $this->failNextQuery();

        $this->drain();

        $this->assertTrue($conn->closed);
        $this->assertFalse($otherConn->closed);
        $this->assertSame(['auth.success', 'sync.config', 'sync.users'], $otherConn->sentEvents());
    }

    private function syncNodes(ServerMachine $machine, array $ids): void
    {
        $nodes = array_map(static fn (int $id) => ['id' => $id], $ids);
        (new \ReflectionMethod(NodeWorker::class, 'syncMachineNodes'))->invoke($this->worker, $machine->id, $nodes);
    }

    private function drain(): void
    {
        // The queue yields back to the event loop after a time budget; keep
        // ticking the way the timer would until it is empty.
        for ($i = 0; $i < 50 && $this->worker->drainFullSyncQueue() > 0; $i++) {
        }
    }

    /**
     * @return array{0: ServerMachine, 1: int[]}
     */
    private function makeMachineWithNodes(int $count): array
    {
        $machine = ServerMachine::create([
            'name' => 'test-machine',
            'token' => 'machine-token-' . $count . '-' . ServerMachine::count(),
            'is_active' => true,
        ]);

        $nodeIds = [];
        for ($i = 0; $i < $count; $i++) {
            $nodeIds[] = Server::create([
                'name' => "test-node-{$i}",
                'type' => Server::TYPE_MX,
                'host' => '127.0.0.1',
                'port' => 443,
                'server_port' => 443,
                'rate' => '1',
                'group_ids' => [1],
                'enabled' => true,
                'machine_id' => $machine->id,
                'sort' => $i,
            ])->id;
        }

        return [$machine, $nodeIds];
    }
}
