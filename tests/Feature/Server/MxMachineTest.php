<?php

namespace Tests\Feature\Server;

use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\ServerMachineLoadHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class MxMachineTest extends TestCase
{
    use RefreshDatabase;

    public static function cases(): array
    {
        return [
            ['mc1', ['path' => '/connect', 'host' => 'edge.example.com', 'mode' => 'auto'], 0],
            ['mundordp', ['username' => 'demo-user'], 1],
            ['ws', ['path' => '/ws'], 0],
            ['xhttp', ['path' => '/xhttp'], 1],
        ];
    }

    public function test_machine_status_preserves_fractional_and_zero_cpu_percentages(): void
    {
        $machine = ServerMachine::create(['name' => 'MX', 'token' => 'fixture', 'is_active' => true]);
        foreach ([0.23, 0.04, 0.0, 100.0] as $cpu) {
            $this->postJson('/api/v2/server/machine/status', [
                'machine_id' => $machine->id,
                'token' => 'fixture',
                'cpu' => $cpu,
                'mem' => ['total' => 1024, 'used' => 256],
            ])->assertOk()->assertJsonPath('data', true);

            $status = $machine->refresh()->load_status;
            $this->assertIsNumeric($status['cpu']);
            $this->assertEqualsWithDelta($cpu, $status['cpu'], 0.0001);
            $history = ServerMachineLoadHistory::where('machine_id', $machine->id)->latest('id')->firstOrFail();
            $this->assertEqualsWithDelta($cpu, $history->cpu, 0.0001);
        }
    }

    public function test_plan_move_removes_the_old_group_and_adds_the_new_group_after_commit(): void
    {
        $user = User::create([
            'email'=>'move@example.com', 'password'=>'test', 'uuid'=>'move-mx', 'token'=>str_repeat('e', 32),
            'group_id'=>1, 'plan_id'=>1, 'transfer_enable'=>1000, 'expired_at'=>time()+3600, 'banned'=>0, 'u'=>0, 'd'=>0,
        ]);
        $events = [];
        foreach ([1, '2'] as $group) {
            $node = Server::create([
                'type'=>Server::TYPE_MX, 'name'=>'group-'.$group, 'host'=>'edge.example.com', 'port'=>443,
                'server_port'=>21411+$group, 'group_ids'=>[$group], 'rate'=>1, 'enabled'=>true, 'show'=>true,
            ]);
            \Illuminate\Support\Facades\Cache::put("node_ws_alive:{$node->id}", true, 60);
            $events[] = [$node->id, $group === 1 ? 'remove' : 'add', $user->id];
        }
        $sent = [];
        \Illuminate\Support\Facades\Redis::shouldReceive('publish')->twice()
            ->andReturnUsing(function ($channel, $payload) use (&$sent) {
                $event = json_decode($payload, true);
                $sent[] = [$event['node_id'], $event['data']['action'], $event['data']['users'][0]['id']];
                return 1;
            });
        \Illuminate\Support\Facades\DB::transaction(function () use ($user, &$sent) {
            $user->update(['group_id'=>2, 'plan_id'=>2]);
            $this->assertSame([], $sent);
        });
        $this->assertSame($events, $sent);
    }

    #[DataProvider('cases')]
    public function test_machine_config_user_sync_and_traffic_receipt(string $network, array $settings, int $enabled): void
    {
        Bus::fake();
        admin_setting(['experimental_features' => $enabled, 'server_ws_enable' => 0]);
        $machine = ServerMachine::create(['name' => 'MX', 'token' => 'fixture', 'is_active' => true]);
        $node = Server::create([
            'machine_id' => $machine->id, 'type' => Server::TYPE_MX, 'name' => 'test',
            'host' => 'edge.example.com', 'port' => 443, 'server_port' => 21411,
            'group_ids' => [$enabled ? '1' : 1], 'rate' => 2, 'enabled' => true, 'show' => true,
            'protocol_settings' => ['tls' => 1, 'network' => $network, 'network_settings' => $settings],
        ]);
        $user = User::create(['email' => 'demo@example.com', 'password' => 'test', 'uuid' => 'demo-mx',
            'token' => str_repeat('d', 32), 'group_id' => 1, 'plan_id' => 1, 'transfer_enable' => 1000, 'expired_at' => time() + 3600, 'banned' => 0, 'u' => 0, 'd' => 0]);
        $auth = ['machine_id' => $machine->id, 'token' => 'fixture'];
        $this->postJson('/api/v2/server/machine/nodes', $auth)->assertOk()->assertJsonPath('nodes.0.type', 'mx');
        $auth['node_id'] = $node->id;

        $query = '?' . http_build_query($auth);
        $this->getJson('/api/v2/server/config' . $query)->assertOk()
            ->assertJson(['network' => $network, 'server_port' => 21411, 'network_settings' => $settings, 'networkSettings' => $settings]);
        $this->getJson('/api/v2/server/user' . $query)->assertOk()->assertJsonPath('users.0.uuid', $user->uuid);
        $this->assertSame([$node->id], array_column(\App\Services\ServerService::getAvailableServers($user->fresh()), 'id'));
        $this->assertFalse(Server::forGroup(2)->whereKey($node->id)->exists());
        $this->assertFalse(Server::forGroup(1)->where('show', false)->exists());
        \Illuminate\Support\Facades\Cache::put("node_ws_alive:{$node->id}", true, 60);
        \Illuminate\Support\Facades\Redis::shouldReceive('publish')->once()
            ->with('node:push', \Mockery::on(fn ($json) => json_decode($json, true)['data']['action'] === 'add'));
        \Illuminate\Support\Facades\Redis::shouldReceive('publish')->twice()
            ->with('node:push', \Mockery::on(fn ($json) => json_decode($json, true)['data']['action'] === 'remove'));
        \App\Services\NodeSyncService::notifyUserChanged($user->fresh());
        $data = $auth + ['traffic' => [$user->id => [200, 300]], 'report_id' => str_repeat('b', 32)];
        foreach ([1,2] as $_) {
            $this->postJson('/api/v2/server/report', $data)->assertOk()->assertJsonPath('data', true);
        }
        $this->assertDatabaseHas('v2_user', ['id' => $user->id, 'u' => 400, 'd' => 600]);
        $this->assertDatabaseCount('node_traffic_reports', 1);
        $this->assertSame([], \App\Services\ServerService::getAvailableServers($user->fresh()));
        Bus::assertDispatchedTimes(StatUserJob::class, 1);
        Bus::assertDispatchedTimes(StatServerJob::class, 1);
        $this->getJson('/api/v2/server/user' . $query)->assertOk()->assertJsonCount(0, 'users');
    }
}
