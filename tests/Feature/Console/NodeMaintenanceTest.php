<?php

namespace Tests\Feature\Console;

use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Models\Server;
use App\Models\User;
use App\Services\NodeSyncService;
use App\Services\UserService;
use Illuminate\Support\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

final class NodeMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    private const PENDING = 'traffic:pending_check';

    public function test_an_invalid_websocket_port_is_rejected_before_starting_a_worker(): void
    {
        foreach (['', 'abc', '65536', '0', '-2', '8.5'] as $port) {
            $this->artisan('ws-server', ['--port' => $port])->assertExitCode(2);
        }
    }

    public function test_another_worker_drained_the_set_or_redis_failed(): void
    {
        Redis::shouldReceive('scard')->with(self::PENDING)->times(3)->andReturn(3, 4, false);
        Redis::shouldReceive('spop')->with(self::PENDING, 3)->once()->andReturn([]);
        Redis::shouldReceive('spop')->with(self::PENDING, 4)->once()->andReturn(false);
        Redis::shouldReceive('publish')->never();
        $this->artisan('check:traffic-exceeded')->assertSuccessful();
        $this->artisan('check:traffic-exceeded')->assertFailed();
        $this->artisan('check:traffic-exceeded')->assertFailed();
    }

    public function test_traffic_queue_uses_bounded_batches(): void
    {
        Redis::shouldReceive('scard')->with(self::PENDING)->once()->andReturn(501);
        Redis::shouldReceive('spop')->with(self::PENDING, 500)->once()->andReturn(range(1, 500));
        Redis::shouldReceive('spop')->with(self::PENDING, 1)->once()->andReturn(['501']);
        Redis::shouldReceive('publish')->never();
        $this->artisan('check:traffic-exceeded')
            ->expectsOutput('Checked 501 users and published 0 node notifications.')->assertSuccessful();
    }

    public function test_only_exhausted_users_are_rechecked_after_a_failed_publication_and_renewal(): void
    {
        Queue::fake();
        admin_setting(['server_ws_enable' => 0]);
        $ids = [];
        foreach (['quota', 'below'] as $name) {
            $ids[] = User::create([
                'email' => "$name@example.test", 'password' => 'test', 'token' => $name, 'uuid' => $name,
                'group_id' => 1, 'transfer_enable' => 100, 'u' => 20, 'd' => $name === 'quota' ? 80 : 40,
                'expired_at' => time() + 86400, 'banned' => false,
            ])->id;
        }
        $nodes = [];
        foreach (['first', 'second', 'offline'] as $index => $name) {
            $node = Server::create([
                'name' => $name, 'host' => 'node.example.test', 'port' => 443,
                'server_port' => 21200 + $index, 'type' => Server::TYPE_MX,
                'group_ids' => $index ? ['1'] : [1], 'rate' => 1, 'enabled' => true, 'show' => true,
            ]);
            if ($name !== 'offline') {
                Cache::put("node_ws_alive:{$node->id}", true, 60);
                $nodes[] = $node->id;
            }
        }
        Redis::shouldReceive('scard')->with(self::PENDING)->twice()->andReturn(2, 1);
        Redis::shouldReceive('spop')->with(self::PENDING, 2)->once()->andReturn($ids);
        Redis::shouldReceive('spop')->with(self::PENDING, 1)->once()->andReturn([$ids[0]]);
        Redis::shouldReceive('sadd')->with(self::PENDING, $ids[0])->once()->andReturn(1);
        $sent = [];
        Redis::shouldReceive('publish')->twice()->andReturnUsing(function ($channel, $body) use ($ids, &$sent) {
            $this->assertSame('node:push', $channel);
            $message = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('sync.user.delta', $message['event']);
            $this->assertSame(['action' => 'remove', 'users' => [['id' => $ids[0]]]], $message['data']);
            $sent[] = $message['node_id'];
            return count($sent) === 1 ? 1 : 0;
        });
        $this->artisan('check:traffic-exceeded')
            ->expectsOutput('Checked 2 users and published 1 node notifications.')->assertFailed();
        $this->assertEqualsCanonicalizing($nodes, $sent);
        User::whereKey($ids[0])->update(['u' => 0, 'd' => 0]);
        $this->artisan('check:traffic-exceeded')
            ->expectsOutput('Checked 1 users and published 0 node notifications.')->assertSuccessful();
    }

    public function test_realtime_delivery_failures_queue_a_quota_check_without_double_charging(): void
    {
        Queue::fake();
        $user = User::create([
            'email' => 'realtime@example.test', 'password' => 'test', 'token' => 'rt', 'uuid' => 'rt',
            'group_id' => 1, 'transfer_enable' => 100, 'u' => 0, 'd' => 0, 'banned' => false,
        ]);
        $node = Server::create([
            'name' => 'Realtime', 'host' => 'node.example.test', 'port' => 443,
            'server_port' => 9901, 'type' => Server::TYPE_MX, 'group_ids' => [1], 'rate' => 2, 'enabled' => true,
        ]);
        Cache::put("node_ws_alive:{$node->id}", true, 60);
        Redis::shouldReceive('publish')->times(3)->andReturn(0, 1, 1);
        Redis::shouldReceive('sadd')->with(self::PENDING, $user->id)->once()->andReturn(1);
        Redis::shouldReceive('scard')->with(self::PENDING)->once()->andReturn(1);
        Redis::shouldReceive('spop')->with(self::PENDING, 1)->once()->andReturn([(string) $user->id]);
        foreach ([1, 2] as $attempt) {
            app(UserService::class)->trafficFetch($node, 'mx', [$user->id => [30, 20]], str_repeat('a', 32));
        }
        $this->artisan('check:traffic-exceeded')
            ->expectsOutput('Checked 1 users and published 1 node notifications.')->assertSuccessful();
        $this->assertDatabaseHas('v2_user', ['id' => $user->id, 'u' => 60, 'd' => 40]);
        $this->assertDatabaseCount('node_traffic_reports', 1);
        Queue::assertPushed(StatUserJob::class, 1);
        Queue::assertPushed(StatServerJob::class, 1);
    }

    public function test_overnight_rates_cover_both_sides_of_midnight_and_preserve_the_base_rate(): void
    {
        Queue::fake();
        $user = User::create([
            'email' => 'night@example.test', 'password' => 'test', 'token' => 'night', 'uuid' => 'night',
            'group_id' => 1, 'transfer_enable' => 10000, 'u' => 0, 'd' => 0,
        ]);
        $node = Server::create([
            'name' => 'Night', 'host' => 'node.example.test', 'port' => 443,
            'server_port' => 9902, 'type' => Server::TYPE_MX, 'group_ids' => [1], 'rate' => 2,
            'rate_time_enable' => true, 'rate_time_ranges' => [
                ['start' => '23:00', 'end' => '06:00', 'rate' => '0.5'],
                ['start' => '12:00', 'end' => '13:00', 'rate' => '0'],
            ],
        ]);
        $total = 0;
        foreach (['22:59' => 2.0, '23:00' => 0.5, '00:00' => 0.5, '06:00' => 0.5, '06:01' => 2.0,
            '12:00' => 0.0, '13:00' => 0.0, '13:01' => 2.0] as $time => $rate) {
            $this->travelTo(Carbon::parse("2026-10-14 $time:00"));
            $this->assertSame($rate, $node->getCurrentRate(), $time);
            app(UserService::class)->trafficFetch($node, 'mx', [$user->id => [100, 0]]);
            $total += (int) (100 * $rate);
            $this->assertSame($total, (int) $user->fresh()->u, $time);
            $this->assertSame(2.0, (float) $node->rate);
        }
    }

    public function test_unavailable_publisher_does_not_report_success(): void
    {
        Redis::shouldReceive('publish')->once()->andReturn(false);
        $this->assertFalse(NodeSyncService::tryPush(1, 'sync.users', ['users' => []]));
    }
}
