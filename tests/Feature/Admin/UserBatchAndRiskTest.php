<?php

namespace Tests\Feature\Admin;

use App\Models\Order;
use App\Models\Plan;
use App\Models\StatUser;
use App\Models\User;
use App\Services\DeviceStateService;
use App\Services\RiskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * 用户批量操作（延长到期、加流量、换套餐、解封）和异常用户识别。
 */
class UserBatchAndRiskTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function login(): string
    {
        $this->actingAs($this->user(['is_admin' => 1]), 'sanctum');
        return dirname(route('admin-theme.index', [], false));
    }

    public function test_routes_are_admin_only_even_with_a_disabled_legacy_setting(): void
    {
        admin_setting(['experimental_features' => 0]);
        $base = $this->login();
        $id = $this->user()->id;
        \Illuminate\Support\Facades\Redis::shouldReceive('hgetall')->atLeast()->once()->andReturn([]);
        $today = date('Y-m-d');
        $period = "?start_date=$today&end_date=$today";
        foreach ([
            'user/operations', "user/timeline?id=$id", "analytics/overview$period",
            'analytics/monthly?year=' . date('Y'), "analytics/funnel$period", 'analytics/retention',
            'analytics/churn', 'risk/shared', 'risk/traffic', 'risk/invite', 'risk/register-ip',
        ] as $path) {
            $this->getJson("$base/$path")->assertOk();
        }
        foreach (['user/batchUpdate', 'user/reminders'] as $path) {
            $this->postJson("$base/$path")->assertUnprocessable();
        }
        $this->actingAs($this->user(), 'sanctum');
        $this->getJson("$base/user/operations")->assertForbidden();
        $this->postJson("$base/user/batchUpdate")->assertForbidden();
    }

    public function test_cancelled_batch_member_is_not_counted_and_rolls_back_the_chunk(): void
    {
        $url = $this->login() . '/user/batchUpdate';
        $first = $this->user();
        $second = $this->user();
        $params = [
            'scope' => 'selected', 'user_ids' => [$first->id, $second->id],
            'action' => 'add_traffic', 'traffic_gb' => 1,
        ];
        $params['confirmation'] = $this->postJson($url, $params)->assertOk()->json('data.confirmation');
        User::updating(static fn (User $user) => $user->id !== $second->id);
        $this->postJson($url, $params)->assertStatus(500)->assertJsonPath('status', 'fail')
            ->assertJsonPath('message', '处理已中断，已确认更新 0 人。请核对结果后再操作。');
        $this->assertSame(0, (int) $first->refresh()->transfer_enable);
        $this->assertSame(0, (int) $second->refresh()->transfer_enable);
        $this->postJson($url, $params)->assertStatus(409);
    }

    public function test_interrupted_second_batch_reports_only_the_first_committed_batch(): void
    {
        $url = $this->login() . '/user/batchUpdate';
        $ids = User::withoutEvents(fn () => array_map(fn () => $this->user()->id, range(1, 202)));
        $params = ['scope' => 'selected', 'user_ids' => $ids, 'action' => 'add_traffic', 'traffic_gb' => 1];
        $params['confirmation'] = $this->postJson($url, $params)->assertOk()
            ->assertJsonPath('data.matched', 202)->json('data.confirmation');
        User::updating(static fn (User $user) => $user->id !== $ids[201]);
        $this->postJson($url, $params)->assertStatus(500)->assertJsonPath('status', 'fail')
            ->assertJsonPath('message', '处理已中断，已确认更新 200 人。请核对结果后再操作。');
        $this->assertSame(200, User::whereIn('id', $ids)->where('transfer_enable', 1073741824)->count());
        $this->assertSame(2, User::whereIn('id', array_slice($ids, 200))->where('transfer_enable', 0)->count());
        $this->postJson($url, $params)->assertStatus(409);
    }

    public function test_batch_binds_scope_and_amount_to_an_idempotent_confirmation(): void
    {
        $base = $this->login();
        $u = $this->user(['banned' => 1, 'expired_at' => time() + 600, 'group_id' => 6]);
        $other = $this->user();
        $admin = $this->user(['is_admin' => 1]);
        $employee = $this->user(['is_staff' => 1]);
        $plan = Plan::create(['name' => 'New', 'group_id' => 3, 'transfer_enable' => 40, 'prices' => ['monthly' => 20]]);
        $this->getJson("$base/user/operations?state=banned")->assertOk()->assertJsonPath('data.total', 1);
        $path = "$base/user/batchUpdate";
        $this->postJson($path, ['action'=>'unban'])->assertUnprocessable();
        $this->postJson($path, ['action'=>'unban','scope'=>'filtered'])->assertUnprocessable();
        $this->postJson($path, ['action'=>'extend','scope'=>'selected','user_ids'=>[]])->assertUnprocessable();
        $expiry = $u->expired_at;
        foreach ([
            ['action'=>'extend','days'=>2],
            ['action'=>'add_traffic','traffic_gb'=>1.25],
            ['action'=>'set_plan','plan_id'=>$plan->id],
            ['action'=>'unban','scope'=>'filtered','state'=>'banned'],
        ] as $params) {
            $params += ['scope'=>'selected','user_ids'=>[$u->id,$admin->id,$employee->id]];
            $preview = $this->postJson($path, $params)->assertOk()->assertJsonPath('data.matched', 1);
            $params['confirmation'] = $preview->json('data.confirmation');
            $this->postJson($path, ['user_ids'=>[$other->id]] + $params)->assertStatus(409);
            $this->postJson($path, $params)->assertOk()->assertJsonPath('data.updated', 1);
            $this->postJson($path, $params)->assertStatus(409);
        }
        $u->refresh();
        $this->assertSame($expiry + 2 * 86400, $u->expired_at);
        $this->assertEquals(1.25 * 1073741824, $u->transfer_enable);
        $this->assertSame(3, $u->group_id);
        $this->assertSame($plan->id, $u->plan_id);
        $this->assertFalse($u->banned);
        foreach ([$other, $admin, $employee] as $protected) {
            $this->assertSame(0, $protected->fresh()->transfer_enable);
        }
    }

    public function test_batch_plan_preview_finds_a_missing_group_and_skips_already_matching_users(): void
    {
        $path = $this->login() . '/user/batchUpdate';
        $plan = Plan::create(['name' => 'Same', 'group_id' => 7, 'transfer_enable' => 10, 'prices' => ['monthly' => 2]]);
        $expiry = time() + 300;
        $missing = $this->user(['plan_id' => $plan->id, 'group_id' => null, 'transfer_enable' => 5678, 'expired_at' => $expiry]);
        $matching = $this->user(['plan_id' => $plan->id, 'group_id' => 7]);
        $params = ['scope' => 'selected', 'action' => 'set_plan', 'plan_id' => $plan->id, 'user_ids' => [$missing->id, $matching->id]];
        $preview = $this->postJson($path, $params)->assertOk()->assertJsonPath('data.matched', 1);
        $this->postJson($path, $params + ['confirmation' => $preview->json('data.confirmation')])
            ->assertOk()->assertJsonPath('data.updated', 1);
        $missing->refresh();
        $this->assertSame(7, $missing->group_id);
        $this->assertSame(5678, $missing->transfer_enable);
        $this->assertSame($expiry, $missing->expired_at);
        $this->postJson($path, $params)->assertOk()->assertJsonPath('data.matched', 0);
        $plan->update(['group_id' => null]);
        $this->postJson($path, $params)->assertOk()->assertJsonPath('data.matched', 2);
    }

    public function test_device_report_keeps_only_peak_counts_and_tolerates_a_failed_cache_write(): void
    {
        admin_setting(['experimental_features' => 0]);
        $u = $this->user();
        $state = app(DeviceStateService::class);
        $now = time();
        $ips = ['1:10.1.1.1'=>$now,'2:10.1.1.1'=>$now,'2:10.1.1.2'=>$now,
            '3:2001:db8::1'=>$now,'4:2001:db8:0:0::2'=>$now,'1:172.16.1.1'=>$now-800];
        Redis::shouldReceive('hgetall')->once()->andReturn($ips);
        $peak = null;
        $client = \Mockery::mock();
        Redis::shouldReceive('connection')->once()->andReturn(new PhpRedisConnection($client));
        $client->shouldReceive('eval')->once()->andReturnUsing(
            function ($script, $args, $keys) use (&$peak) {
                $peak = json_decode($args[3], true);
                throw new \RuntimeException('optional cache failed');
            }
        );
        $state->notifyUpdate($u->id);
        $this->assertSame(['n','at','subnets'], array_keys($peak));
        $this->assertSame(2, $peak['subnets']);
        $this->assertSame(4, $peak['n']);
        $this->assertSame(4, $u->fresh()->online_count);
    }

    public function test_filtered_preview_treats_wildcards_as_literal_characters(): void
    {
        $base = $this->login();
        $this->user(['email' => 'lucy_1@example.com']);
        $this->user(['email' => 'lucyx1@example.com']);
        foreach (['%' => 0, '_' => 1, 'lucy' => 2] as $q => $matched) {
            $this->postJson("$base/user/batchUpdate", [
                'scope' => 'filtered', 'action' => 'add_traffic', 'traffic_gb' => 1, 'q' => $q,
            ])->assertOk()->assertJsonPath('data.matched', $matched);
        }
    }

    public function test_timeline_is_scoped_and_excludes_mail_contents_and_credentials(): void
    {
        $base = $this->login();
        $user = $this->user();
        $other = $this->user();
        foreach ([$user,$other] as $u) {
            Order::create(['user_id'=>$u->id,'type'=>1,'plan_id'=>1,'period'=>'monthly','trade_no'=>'trade-'.$u->id,'total_amount'=>500,'status'=>3]);
            \App\Models\Ticket::create(['user_id'=>$u->id,'subject'=>'help-'.$u->id,'level'=>1]);
        }
        $result=$this->getJson("$base/user/timeline?id=".$user->id)->assertOk();
        $this->assertEqualsCanonicalizing(['register','order','ticket'],array_column($result->json('data'),'type'));
        $this->assertStringContainsString('trade-'.$user->id, $result->getContent());
        $this->assertStringNotContainsString('help-'.$other->id, $result->getContent());
        $this->assertStringNotContainsString($user->token, $result->getContent());
    }

    public function test_analytics_endpoints_handle_paid_and_expired_users(): void
    {
        $base = $this->login();
        $u=$this->user(['plan_id'=>1, 'expired_at'=>time()-3600]);
        Order::create(['user_id'=>$u->id,'type'=>1,'plan_id'=>1,'period'=>'monthly','trade_no'=>'sample','total_amount'=>500,'status'=>3]);
        $today=date('Y-m-d');
        $period="?start_date=$today&end_date=$today";
        $this->getJson("$base/analytics/overview$period")->assertOk()->assertJsonPath('data.current.income',500);
        $this->getJson("$base/analytics/funnel$period")->assertOk()->assertJsonPath('data.groups.all.paid',1);
        $this->getJson("$base/analytics/monthly?year=".date('Y'))->assertOk()->assertJsonPath('data.'.(date('n')-1).'.new',500);
        $this->getJson("$base/analytics/churn")->assertOk()->assertJsonPath('data.total',1);
        $this->getJson("$base/analytics/retention")->assertOk()->assertJsonCount(30,'data.calendar.days');
        $this->postJson("$base/user/reminders",['preview'=>true,'days'=>3,'enabled'=>true])->assertOk()->assertJsonPath('data.advance',0);
        $this->assertSame(0,admin_setting('experimental_remind_enable',0));
    }

    public function test_peak_requires_more_ips_than_the_plan_limit(): void
    {
        $u=$this->user(['device_limit'=>2]);
        $service = $this->mock(DeviceStateService::class);
        $service->shouldReceive('getPeaks')->once()->andReturn([$u->id=>['n'=>3,'at'=>time(),'subnets'=>2]]);
        $rows = app(RiskService::class)->sharedAccounts(1);
        $this->assertSame(3, $rows[0]['peak']);
        $this->assertSame(2, $rows[0]['subnets']);
    }

    public function test_traffic_spike_compares_with_previous_week_average(): void
    {
        $gb = 1073741824;
        $day = strtotime('today');
        $spiky = $this->user();
        $steady = $this->user();
        $newbie = $this->user();
        foreach (range(1, 7) as $i) {
            $this->stat($spiky, $day - $i * 86400, 2 * $gb);
            $this->stat($steady, $day - $i * 86400, 30 * $gb);
        }
        $this->stat($spiky, $day, 40 * $gb);
        $this->stat($steady, $day, 35 * $gb);
        $this->stat($newbie, $day, 25 * $gb);

        $rows = collect(app(RiskService::class)->trafficSpikes(date('Y-m-d'), 20, 3))->keyBy('id');
        $this->assertEqualsCanonicalizing([$spiky->id, $newbie->id], $rows->keys()->all());
        $this->assertSame(20.0, $rows[$spiky->id]['ratio']);
        $this->assertNull($rows[$newbie->id]['ratio']);
    }

    public function test_invite_abuse_and_register_ip_clusters(): void
    {
        $inviter = $this->user(['register_ip' => '8.8.8.8']);
        $honest = $this->user(['register_ip' => '7.7.7.7']);
        foreach (range(1, 4) as $i) {
            $this->user(['invite_user_id' => $inviter->id, 'register_ip' => $i <= 3 ? '5.5.5.5' : '8.8.8.8']);
        }
        foreach (range(1, 3) as $i) {
            $u = $this->user(['invite_user_id' => $honest->id, 'register_ip' => "6.6.6.{$i}"]);
            Order::create(['user_id' => $u->id, 'plan_id' => 1, 'type' => 1, 'period' => 'monthly', 'trade_no' => uniqid('r', true), 'total_amount' => 1000, 'balance_amount' => 0, 'status' => Order::STATUS_COMPLETED, 'commission_status' => 0, 'commission_balance' => 0]);
        }

        $rows = collect(app(RiskService::class)->inviteAbuse(90))->keyBy('id');
        $this->assertSame($inviter->id, $rows->keys()->first(), '可疑的排在前面');
        $this->assertSame(['same_ip', 'inviter_ip'], $rows[$inviter->id]['flags']);
        $this->assertSame(3, $rows[$inviter->id]['same_ip_max']);
        $this->assertSame(1, $rows[$inviter->id]['same_as_inviter']);
        $this->assertSame([], $rows[$honest->id]['flags']);
        $this->assertSame(3, $rows[$honest->id]['paid_invitees']);

        $clusters = app(RiskService::class)->registerIpClusters(30);
        $this->assertCount(1, $clusters);
        $this->assertSame('5.5.5.5', $clusters[0]['ip']);
        $this->assertSame(3, $clusters[0]['count']);
        $this->assertSame([$inviter->id], $clusters[0]['inviter_ids']);
    }

    private function stat(User $u, int $recordAt, int $bytes): void
    {
        StatUser::create(['user_id' => $u->id, 'server_rate' => 1, 'u' => 0, 'd' => $bytes, 'record_type' => 'd', 'record_at' => $recordAt, 'created_at' => time(), 'updated_at' => time()]);
    }

    private function user(array $overrides = []): User
    {
        $n = ++$this->seq;
        return User::create(array_merge([
            'email' => "batch-{$n}@example.com", 'password' => 'password',
            'uuid' => sprintf('00000000-0000-0000-0001-%012d', $n), 'token' => md5('batch-' . $n),
            'banned'=>0, 'is_admin'=>0, 'is_staff'=>0, 'balance' => 0, 'commission_balance' => 0, 'transfer_enable' => 0, 'u' => 0, 'd' => 0,
            'created_at' => time(), 'updated_at' => time(),
        ], $overrides));
    }
}
