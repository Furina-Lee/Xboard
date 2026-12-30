<?php

namespace Tests\Feature\Console;

use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Models\Server;
use App\Models\StatServer;
use App\Models\StatUser;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

final class TrafficStatisticsTest extends TestCase
{
    use RefreshDatabase;

    private Server $server;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        admin_setting(['server_ws_enable' => 0]);
        $this->server = Server::create([
            'name' => 'Local', 'host' => 'node.example.test', 'port' => 443, 'server_port' => 9001,
            'type' => 'mx', 'group_ids' => [1], 'rate' => 0.29, 'u' => 0, 'd' => 0,
        ]);
        $this->user = User::create([
            'email' => 'account@example.test', 'password' => 'fixture', 'token' => 'qa', 'uuid' => 'qa',
            'group_id' => 1, 'transfer_enable' => 10000, 'u' => 0, 'd' => 0,
        ]);
    }

    public function test_usage_and_daily_stats_agree_on_whole_bytes_and_server_keeps_raw_traffic(): void
    {
        $uid = $this->user->id;
        foreach (['one', 'two', 'two'] as $report) {
            app(UserService::class)->trafficFetch($this->server, 'mx', [$uid => [100, 103]], $report);
        }
        Queue::assertPushed(StatUserJob::class, 2);
        Queue::assertPushed(StatServerJob::class, 2);
        foreach ([StatUserJob::class, StatServerJob::class] as $class) {
            Queue::pushed($class)->each(fn ($job) => unserialize(serialize($job))->handle());
        }
        $raw = DB::table('v2_user')->find($uid);
        $this->assertEquals(58, $raw->u);
        $this->assertEquals(60, $raw->d);
        $this->assertEquals(58, StatUser::sole()->u);
        $this->assertEquals(60, StatUser::sole()->d);
        $this->assertEquals(200, StatServer::sole()->u);
        $this->assertEquals(206, StatServer::sole()->d);
        $this->assertEquals(206, $this->server->fresh()->d);
    }

    public function test_delayed_jobs_keep_the_report_day_and_rate_across_midnight(): void
    {
        $before = Carbon::parse('2025-12-31 23:59:59');
        $this->travelTo($before);
        $this->server->rate_time_enable = true;
        $this->server->rate_time_ranges = [['start' => '23:00', 'end' => '23:59', 'rate' => 2]];
        app(UserService::class)->trafficFetch($this->server, 'mx', [$this->user->id => [25, 50]], 'late');
        $this->travelTo($before->copy()->addMinutes(2));
        foreach ([StatUserJob::class, StatServerJob::class] as $class) {
            unserialize(serialize(Queue::pushed($class)->sole()))->handle();
        }
        $this->assertEquals($before->copy()->startOfDay()->timestamp, StatUser::sole()->record_at);
        $this->assertEquals($before->copy()->startOfDay()->timestamp, StatServer::sole()->record_at);
        $this->assertEquals(50, StatUser::sole()->u);
        $this->assertEquals(25, StatServer::sole()->u);
    }

    public function test_failed_user_batch_cannot_count_the_first_users_twice_on_retry(): void
    {
        $job = new class(['rate' => 1], [1 => [60, 20], 2 => [30, 10]], 'mx') extends StatUserJob {
            private bool $fail = true;
            protected function processUserStat(int $uid, array $v, int $recordAt): void
            {
                if ($this->fail && $uid === 2) {
                    $this->fail = false;
                    throw new RuntimeException('interrupted batch');
                }
                parent::processUserStat($uid, $v, $recordAt);
            }
        };
        $this->retry($job);
        $this->assertEquals(90, StatUser::sum('u'));
        $this->assertEquals(30, StatUser::sum('d'));
    }

    public function test_older_queued_jobs_without_a_saved_day_can_still_finish(): void
    {
        // SerializesModels omits uninitialized fields on old job payloads.
        $this->travelTo(Carbon::parse('2025-01-18 18:00:00'));
        foreach ([StatUserJob::class, StatServerJob::class] as $class) {
            $job = new $class(['id' => $this->server->id, 'rate' => 0.5], [$this->user->id => [1, 4]], 'mx');
            $serialized = $job->__serialize();
            foreach (array_keys($serialized) as $key) {
                if (str_ends_with($key, 'recordAt')) {
                    unset($serialized[$key]);
                }
            }
            $oldJob = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
            $oldJob->__unserialize($serialized);
            $oldJob->handle();
        }
        $this->assertEquals(now()->startOfDay()->timestamp, StatUser::sole()->record_at);
        $this->assertEquals(now()->startOfDay()->timestamp, StatServer::sole()->record_at);
        $this->assertEquals(1, StatUser::sole()->u);
        $this->assertEquals(2, StatUser::sole()->d);
        $this->assertEquals(4, StatServer::sole()->d);
    }

    public function test_node_totals_and_daily_statistics_roll_back_together_on_retry(): void
    {
        $job = new class(['id' => $this->server->id], [1 => [60, 20]], 'mx') extends StatServerJob {
            private bool $fail = true;
            protected function updateServerTraffic(int $u, int $d): void
            {
                if ($this->fail) {
                    $this->fail = false;
                    throw new RuntimeException('interrupted batch');
                }
                parent::updateServerTraffic($u, $d);
            }
        };
        $this->retry($job);
        $this->assertEquals(60, StatServer::sole()->u);
        $this->assertEquals(60, $this->server->fresh()->u);
    }

    private function retry(StatUserJob|StatServerJob $job): void
    {
        try {
            $job->handle();
            $this->fail('Expected interrupted batch');
        } catch (RuntimeException $error) {
            $this->assertSame('interrupted batch', $error->getMessage());
        }
        $job->handle();
    }
}
