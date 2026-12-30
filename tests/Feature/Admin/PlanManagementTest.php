<?php

namespace Tests\Feature\Admin;

use App\Jobs\NodeGroupSyncJob;
use App\Models\Plan;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class PlanManagementTest extends TestCase
{
    use RefreshDatabase;

    private string $url;
    private Plan $plan;
    private User $subscriber;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->url = dirname(route('admin-theme.index', [], false)) . '/plan/save';
        $this->actingAs(User::create([
            'email' => 'admin@example.test', 'password' => 'test', 'uuid' => 'admin',
            'token' => 'admin', 'is_admin' => 1,
        ]), 'sanctum');
        $this->plan = Plan::create([
            'name' => 'Original', 'group_id' => 1, 'transfer_enable' => 10, 'prices' => ['monthly' => 5.99],
            'speed_limit' => 30, 'device_limit' => 2, 'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
        ]);
        $this->subscriber = User::create([
            'email' => 'member@example.test', 'password' => 'test', 'uuid' => 'subscriber',
            'token' => 'member', 'plan_id' => $this->plan->id, 'group_id' => 1,
            'transfer_enable' => 10 * 1024 ** 3, 'speed_limit' => 55, 'device_limit' => 3,
        ]);
    }

    private function payload(): array
    {
        return ['id' => $this->plan->id, 'name' => 'Edited', 'transfer_enable' => 20];
    }

    public function test_sync_only_updates_submitted_fields_including_explicit_nulls(): void
    {
        $this->postJson($this->url, $this->payload() + ['force_update' => true, 'device_limit' => null])
            ->assertOk()->assertJsonPath('data', true);
        $this->subscriber->refresh();
        $this->assertSame(20 * 1024 ** 3, $this->subscriber->transfer_enable);
        $this->assertNull($this->subscriber->device_limit);
        $this->assertSame(1, $this->subscriber->group_id);
        $this->assertSame(55, $this->subscriber->speed_limit);
        $this->assertSame(30, $this->plan->refresh()->speed_limit);
        $this->assertNull($this->plan->device_limit);
        $this->assertSame(['monthly' => 5.99], $this->plan->prices);
    }

    public function test_disabled_sync_never_changes_subscriber_limits(): void
    {
        $this->postJson($this->url, $this->payload() + [
            'force_update' => 'false', 'device_limit' => 4, 'speed_limit' => null, 'group_id' => 3,
        ])->assertOk();
        $this->assertSame(4, $this->plan->refresh()->device_limit);
        $this->assertSame(3, $this->subscriber->refresh()->device_limit);
        $this->assertSame(10 * 1024 ** 3, $this->subscriber->transfer_enable);
        $this->assertSame(55, $this->subscriber->speed_limit);
    }

    public function test_invalid_period_data_returns_field_errors_without_altering_the_plan(): void
    {
        foreach (['monthly', ['unknown' => 2], ['monthly' => -1], ['monthly' => 0.001], ['monthly' => 21474836.48]] as $prices) {
            $this->postJson($this->url, $this->payload() + ['prices' => $prices])->assertUnprocessable();
        }
        $this->postJson($this->url, $this->payload() + ['reset_traffic_method' => 99])
            ->assertUnprocessable()->assertJsonValidationErrors('reset_traffic_method');
        $this->assertSame('Original', $this->plan->refresh()->name);
        $this->assertSame(['monthly' => 5.99], $this->plan->prices);
    }

    public function test_blank_prices_stop_sales_but_an_explicit_zero_remains_a_free_period(): void
    {
        $this->postJson($this->url, $this->payload() + [
            'prices' => ['monthly' => '0.00', 'quarterly' => '0.29', 'yearly' => null],
        ])->assertOk();
        $this->assertSame(0, $this->plan->refresh()->getPriceByPeriod('monthly'));
        $this->assertSame(0.29, $this->plan->getPriceByPeriod('quarterly'));
        $this->assertNull($this->plan->getPriceByPeriod('yearly'));
        $this->postJson($this->url, $this->payload() + ['prices' => null])->assertOk();
        $this->assertSame([], $this->plan->refresh()->getActivePeriods());
    }

    public function test_rolled_back_plan_changes_never_queue_a_refresh(): void
    {
        DB::beginTransaction();
        try {
            $this->postJson($this->url, $this->payload() + ['force_update' => true, 'group_id' => 2])->assertOk();
            $this->assertSame(2, (int) $this->subscriber->fresh()->group_id);
        } finally {
            DB::rollBack();
        }
        $this->assertSame(1, (int) $this->subscriber->fresh()->group_id);
        Queue::assertNotPushed(NodeGroupSyncJob::class);
    }

    public function test_refresh_job_signals_the_worker_to_retry_when_publication_fails(): void
    {
        $node = Server::create([
            'type' => Server::TYPE_MX, 'name' => 'Retry', 'host' => 'node.test', 'port' => 443,
            'server_port' => 8010, 'group_ids' => [1], 'rate' => 1, 'enabled' => true,
        ]);
        Cache::put("node_ws_alive:{$node->id}", true, 60);
        Redis::shouldReceive('publish')->once()->andReturn(0);

        $job = new NodeGroupSyncJob([1]);
        $this->assertSame('node_sync', $job->queue);
        $this->assertGreaterThan(1, $job->tries);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('部分节点的用户列表未能发布');
        $job->handle();
    }

    public function test_bulk_changes_refresh_each_affected_online_node_once_after_commit(): void
    {
        $this->subscriber->update(['expired_at' => time() + 86400, 'u' => 0, 'd' => 0, 'banned' => false]);
        $nodes = [];
        foreach ([[1], ['2'], [1, '2'], [3], [2]] as $index => $groups) {
            $node = Server::create([
                'type' => Server::TYPE_MX, 'name' => "Node $index", 'host' => 'node.test', 'port' => 443,
                'server_port' => 8010 + $index, 'group_ids' => $groups, 'rate' => 1, 'enabled' => true,
            ]);
            $nodes[] = $node->id;
            if ($index !== 4) {
                Cache::put("node_ws_alive:{$node->id}", true, 60);
            }
        }
        $messages = [];
        Redis::shouldReceive('publish')->andReturnUsing(function ($channel, $payload) use (&$messages) {
            $event = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
            $messages[$event['node_id']][] = [$event['event'], array_column($event['data']['users'], 'id')];
            return 1;
        });
        DB::transaction(function () {
            $this->postJson($this->url, $this->payload() + ['force_update' => true, 'group_id' => 2])->assertOk();
            Queue::assertNotPushed(NodeGroupSyncJob::class);
        });
        Queue::assertPushed(NodeGroupSyncJob::class, 1);
        Queue::pushed(NodeGroupSyncJob::class)->first()->handle();
        ksort($messages);
        $this->assertSame([
            $nodes[0] => [['sync.users', []]],
            $nodes[1] => [['sync.users', [$this->subscriber->id]]],
            $nodes[2] => [['sync.users', [$this->subscriber->id]]],
        ], $messages);

        $messages = [];
        $url = dirname(route('admin-theme.index', [], false)) . '/user/ban';
        $this->postJson($url, ['scope' => 'selected', 'user_ids' => [$this->subscriber->id]])->assertOk();
        Queue::assertPushed(NodeGroupSyncJob::class, 2);
        Queue::pushed(NodeGroupSyncJob::class)->last()->handle();
        ksort($messages);
        $this->assertSame([
            $nodes[1] => [['sync.users', []]],
            $nodes[2] => [['sync.users', []]],
        ], $messages);
    }
}
