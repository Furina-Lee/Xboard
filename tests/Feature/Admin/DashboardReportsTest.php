<?php

namespace Tests\Feature\Admin;

use App\Models\GiftCardUsage;
use App\Models\Notice;
use App\Models\Server;
use App\Models\Stat;
use App\Models\StatServer;
use App\Models\StatUser;
use App\Models\User;
use App\Services\StatisticalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class DashboardReportsTest extends TestCase
{
    use RefreshDatabase;

    private string $url;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->url = dirname(route('admin-theme.index', [], false));
        $this->admin = $this->member(['is_admin' => true]);
        $this->actingAs($this->admin, 'sanctum');
    }

    private function member(array $fields): User
    {
        $id = User::count() + 1;
        return User::create($fields + [
            'email' => "dash-$id@example.test", 'password' => 'test', 'uuid' => "report-$id",
            'token' => "report-$id", 'expired_at' => null, 'banned' => false, 'transfer_enable' => 0,
        ]);
    }

    public function test_update_notice_requires_an_existing_id_and_accepts_old_clients(): void
    {
        $url = $this->url . '/notice';
        $data = ['title' => 'Old', 'content' => 'Body', 'show' => true, 'tags' => ['News'], 'popup' => false];
        $this->postJson("$url/update", $data)->assertUnprocessable();
        $this->assertSame(0, Notice::count());
        $this->postJson("$url/save", $data)->assertOk();
        $notice = Notice::sole();
        $this->postJson("$url/update", ['id' => $notice->id, 'title' => 'Updated'] + $data)->assertOk();
        $this->assertSame('Updated', Notice::sole()->title);
        $this->assertTrue($notice->fresh()->show);
        $this->postJson("$url/update", ['id' => $notice->id + 100] + $data)->assertNotFound();
        $this->postJson("$url/save", ['id' => $notice->id, 'tags' => [str_repeat('x', 260)]] + $data)
            ->assertUnprocessable();
        $this->assertSame(['News'], $notice->fresh()->tags);
    }

    public function test_dashboard_counts_active_subscriptions_including_exhausted_plans_but_not_empty_accounts(): void
    {
        $plan = ['plan_id' => 1, 'transfer_enable' => 1024];
        $this->member($plan);
        $this->member(['expired_at' => time() + 300, 'd' => 1024] + $plan);
        $this->member(['banned' => true] + $plan);
        $this->member(['expired_at' => time() - 1] + $plan);
        $this->member(['transfer_enable' => 1024]);
        $this->member(['plan_id' => 1]);
        $this->getJson("$this->url/stat/getStats")->assertOk()
            ->assertJsonPath('data.totalUsers', 7)->assertJsonPath('data.activeUsers', 2);
    }

    public function test_rankings_and_totals_only_count_the_requested_daily_records(): void
    {
        $server = Server::create([
            'name' => 'MX', 'host' => 'node.example.test', 'port' => 443, 'server_port' => 9001,
            'type' => 'mx', 'group_ids' => [1], 'rate' => 1, 'u' => 4000, 'd' => 1000,
        ]);
        $today = today();
        $yesterday = $today->copy()->subDay()->timestamp;
        foreach ([0 => 60, 1 => 30, 2 => 20, 7 => 1000, 10 => 6000] as $days => $amount) {
            $values = [
                'record_at' => $today->copy()->subDays($days)->timestamp,
                'record_type' => $days === 10 ? 'm' : 'd', 'u' => 3, 'd' => $amount - 3,
                'created_at' => time(), 'updated_at' => time(),
            ];
            StatServer::create(['server_type' => 'mx', 'server_id' => $server->id] + $values);
            StatUser::create(['user_id' => $this->admin->id, 'server_rate' => 1] + $values);
        }

        $url = $this->url . '/stat';
        $this->getJson("$url/getServerLastRank")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.total', 60);
        $this->getJson("$url/getServerYesterdayRank")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.total', 30);
        foreach (['node', 'user'] as $type) {
            $result = $this->getJson("$url/getTrafficRank?type=$type&days=1")->assertOk()->json('data.0');
            $this->assertEquals(60, $result['value']);
            $this->assertEquals(30, $result['previousValue']);
            $this->assertEquals(100, $result['change']);
            $week = $this->getJson("$url/getTrafficRank?type=$type&days=7")->assertOk()->json('data.0');
            $this->assertEquals(110, $week['value']);
            $this->assertEquals(1000, $week['previousValue']);
            $range = "start_time=$yesterday&end_time=" . ($yesterday + 3600);
            $legacy = $this->getJson("$url/getTrafficRank?type=$type&$range")->assertOk()->json('data.0');
            $this->assertEquals(30, $legacy['value']);
            $this->assertEquals(20, $legacy['previousValue']);
        }
        $this->assertEquals(1110, $this->getJson("$url/getStats")->assertOk()->json('data.totalTraffic.total'));
        $this->assertEquals(1110, $this->getJson("$url/getOverride")->assertOk()->json('data.total_traffic.total'));
        $service = app(StatisticalService::class);
        $service->setStartAt($yesterday);
        $service->setEndAt($today->timestamp);
        $this->assertEquals(30, $service->generateStatData()['transfer_used_total']);
        $period = "start_at=$yesterday&end_at=$today->timestamp";
        foreach (['server_traffic_rank', 'user_consumption_rank'] as $type) {
            $result = $this->getJson("$url/getRanking?type=$type&$period")->assertOk()->json('data.0');
            $this->assertEquals(30, $result['total']);
        }
        $this->getJson("$url/getRanking?type=server_traffic_rank&start_at=100&end_at=90")->assertUnprocessable();
        $this->getJson("$url/getTrafficRank?type=user&start_time=1800000000&end_time=1700000000")->assertUnprocessable();
    }

    public function test_daily_redemptions_use_the_panel_day_including_both_midnight_boundaries(): void
    {
        $url = "$this->url/gift-card/statistics";
        $start = strtotime('2026-01-01 00:00:00');
        foreach ([-1, 0, 86399, 86400] as $offset) {
            GiftCardUsage::create([
                'code_id' => 1, 'template_id' => 1, 'user_id' => $this->admin->id,
                'rewards_given' => ['balance' => 100], 'created_at' => $start + $offset,
            ]);
        }
        $this->postJson($url, ['start_date' => '2026-01-01', 'end_date' => '2026-01-01'])
            ->assertOk()->assertJsonPath('data.daily_usages', [['date' => '2026-01-01', 'count' => 2]])
            ->assertJsonPath('data.total_stats.usages_count', 4);
        $this->postJson($url, ['start_date' => '2026-01-01', 'end_date' => '2025-12-31'])->assertUnprocessable();
    }

    public function test_legacy_charts_default_to_a_real_period_and_preserve_fractional_currency(): void
    {
        $url = $this->url . '/stat';
        $this->member(['invite_user_id' => $this->admin->id]);
        $this->getJson("$url/getRanking?type=invite_rank")->assertOk()
            ->assertJsonPath('data.0.email', $this->admin->email);
        foreach ([1, 90] as $age) {
            Stat::create([
                'record_at' => today()->subDays($age)->timestamp, 'record_type' => 'd',
                'order_count' => 1, 'order_total' => 1099, 'paid_count' => 1, 'paid_total' => 1099,
                'commission_count' => 1, 'commission_total' => 29, 'register_count' => 3, 'invite_count' => 0,
                'transfer_used_total' => '0',
            ]);
        }
        foreach (['paid_total' => 10.99, 'commission_total' => 0.29, 'register_count' => 3] as $type => $value) {
            $this->getJson("$url/getStatRecord?type=$type")->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath("data.0.$type", $value);
        }
        $this->getJson("$url/getOrder")->assertOk()->assertJsonPath('data.summary.paid_total', 2198);
    }
}
