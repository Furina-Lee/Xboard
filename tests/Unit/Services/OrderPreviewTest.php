<?php

namespace Tests\Unit\Services;

use App\Exceptions\ApiException;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 下单前试算：金额与真实下单一致，且不建订单、不扣券次数、不动余额。
 */
class OrderPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_purchase_with_coupon_and_balance(): void
    {
        $plan = $this->makePlan(100, 30);
        $user = $this->makeUser(null, 500);
        $coupon = Coupon::create([
            'code' => 'PREVIEW10',
            'name' => '九折',
            'type' => 2,
            'value' => 10,
            'show' => 1,
            'limit_use' => 5,
            'started_at' => time() - 60,
            'ended_at' => time() + 86400,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        $r = OrderService::preview($user, $plan, Plan::PERIOD_MONTHLY, 'PREVIEW10');

        $this->assertSame(Order::TYPE_NEW_PURCHASE, $r['type']);
        $this->assertSame(3000, $r['original_amount']);
        $this->assertSame(300, $r['coupon_amount']);
        $this->assertSame(0, $r['surplus_amount']);
        $this->assertSame(500, $r['balance_amount']);
        $this->assertSame(2200, $r['payable_amount']);

        // 试算没有副作用
        $this->assertSame(5, (int) $coupon->fresh()->limit_use);
        $this->assertSame(500, (int) $user->fresh()->balance);
        $this->assertSame(0, Order::count());
    }

    public function test_upgrade_shows_surplus_capped_at_half(): void
    {
        $small = $this->makePlan(50, 20);
        $big = $this->makePlan(100, 30);
        $user = $this->makeUser($small, 0);
        // 刚买的 20 元月付，剩余价值接近 20 元，封顶为新套餐价 30 元的一半
        Order::create([
            'user_id' => $user->id,
            'plan_id' => $small->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => '202612140000001',
            'total_amount' => 2000,
            'status' => Order::STATUS_COMPLETED,
            'created_at' => time() - 3600,
            'updated_at' => time() - 3600,
        ]);

        $r = OrderService::preview($user, $big, Plan::PERIOD_MONTHLY);

        $this->assertSame(Order::TYPE_UPGRADE, $r['type']);
        $this->assertSame(1500, $r['surplus_amount']);
        $this->assertSame(1500, $r['payable_amount']);
        $this->assertSame(1, Order::count());
    }

    public function test_downgrade_is_rejected_in_preview(): void
    {
        $big = $this->makePlan(100, 30);
        $small = $this->makePlan(50, 20);
        $user = $this->makeUser($big, 0);

        $this->expectException(ApiException::class);
        OrderService::preview($user, $small, Plan::PERIOD_MONTHLY);
    }

    public function test_preview_endpoint_requires_login(): void
    {
        $plan = $this->makePlan(100, 30);
        $this->postJson('/api/v1/user/order/preview', ['plan_id' => $plan->id, 'period' => 'month_price'])
            ->assertStatus(403);
    }

    public function test_api_preview_is_optional_and_does_not_change_settlement_or_ledger(): void
    {
        $before = $this->makePlan(10, 80);
        $plan = $this->makePlan(20, 100);
        $user = $this->makeUser($before, 1000);
        $user->update(['discount' => 5]);
        $this->actingAs($user, 'sanctum');
        $old = Order::create(['user_id'=>$user->id, 'plan_id'=>$before->id, 'type'=>1, 'period'=>Plan::PERIOD_MONTHLY,
            'trade_no'=>'past','status'=>3, 'total_amount'=>8000,'created_at'=>time()-7200]);
        $coupon = Coupon::create(['name'=>'test','type'=>1,'code'=>'TEST','value'=>1001,'limit_use'=>1,
            'show'=>1,'started_at'=>time()-60,'ended_at'=>time()+86400]);
        $request = ['period'=>'month_price', 'plan_id'=>$plan->id, 'coupon_code'=>'TEST'];
        $url='/api/v1/user/order/';
        $this->getJson('/api/v1/user/comm/config')->assertOk()->assertJsonPath('data.order_preview_enabled', true);
        admin_setting(['experimental_features' => 0]);
        $this->getJson('/api/v1/user/comm/config')->assertOk()->assertJsonPath('data.order_preview_enabled', false);
        $this->postJson($url.'preview',$request)->assertNotFound();
        admin_setting(['experimental_features'=>1]);
        $this->getJson('/api/v1/user/comm/config')->assertOk()->assertJsonPath('data.order_preview_enabled', true);
        $preview = $this->postJson($url.'preview',$request)->assertOk()->assertJsonPath('data.original_amount',10000)
            ->assertJsonPath('data.vip_amount',500)->assertJsonPath('data.surplus_amount',4249)->assertJsonPath('data.payable_amount',3250);
        $this->assertSame(1, Order::count());
        $this->assertSame(1, $coupon->fresh()->limit_use);
        $this->postJson($url.'save',$request+['expected_amount'=>3251])->assertStatus(400);
        $this->assertSame(1, $coupon->fresh()->limit_use);
        $this->assertSame(1000, $user->fresh()->balance);
        admin_setting(['experimental_features'=>0]);
        $this->postJson($url.'save',$request+['expected_amount'=>$preview->json('data.payable_amount')])->assertOk();
        $new = Order::latest('id')->firstOrFail();
        $this->assertSame(3250, $new->total_amount);
        $this->assertSame(4249, $new->surplus_amount);
        $this->assertEquals(0, $new->surplus_credit);
        $this->assertSame(0, $user->fresh()->balance);
        $this->assertSame(0, $coupon->fresh()->limit_use);
        $this->assertSame(3, $old->fresh()->status);
    }

    public function test_active_downgrade_cannot_be_submitted_with_experiments_off(): void
    {
        $before = $this->makePlan(100, 20);
        $smaller = $this->makePlan(50, 50);
        $user = $this->makeUser($before, 100);
        $this->actingAs($user, 'sanctum');
        $this->postJson('/api/v1/user/order/save', ['period'=>'month_price','plan_id'=>$smaller->id])->assertStatus(400);
        $this->assertSame(0, Order::count());
        $this->assertSame(100, $user->fresh()->balance);
    }

    public function test_existing_renewal_and_reset_continue_with_the_switch_off(): void
    {
        $plan = $this->makePlan(100, 20);
        $plan->update(['prices' => [Plan::PERIOD_MONTHLY => 20, Plan::PERIOD_RESET_TRAFFIC => 2.5], 'capacity_limit' => 1]);
        $user = $this->makeUser($plan, 0);
        $user->update(['transfer_enable' => 107374182400]);
        $user->plan_id = (string) $plan->id;
        $quote = OrderService::preview($user, $plan, 'reset_price');
        $this->assertSame(Order::TYPE_RESET_TRAFFIC, $quote['type']);
        $this->assertSame(250, $quote['payable_amount']);
        $this->assertSame(Order::TYPE_RENEWAL, OrderService::preview($user, $plan, 'month_price')['type']);
        $this->actingAs($user, 'sanctum');
        $this->postJson('/api/v1/user/order/save', ['period'=>'month_price', 'plan_id'=>$plan->id])->assertOk();
        $order = Order::sole();
        $this->assertSame(Order::TYPE_RENEWAL, $order->type);
        $this->assertSame(2000, $order->total_amount);
    }

    public function test_expired_plan_can_change_to_a_smaller_plan_without_credit(): void
    {
        $before = $this->makePlan(100, 20);
        $smaller = $this->makePlan(50, 10);
        $user = $this->makeUser($before, 0);
        $user->update(['expired_at' => time() - 60]);
        $order = OrderService::createFromRequest($user, $smaller, 'month_price');
        $this->assertSame(Order::TYPE_NEW_PURCHASE, $order->type);
        $this->assertSame(1000, $order->total_amount);
        $this->assertEquals(0, $order->surplus_amount);
    }

    private function makePlan(int $transferGb, int $price): Plan
    {
        return Plan::create([
            'group_id' => null,
            'transfer_enable' => $transferGb,
            'name' => "Plan {$transferGb}G",
            'speed_limit' => null,
            'show' => 1,
            'sort' => 0,
            'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => $price],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
            'sell' => 1,
            'device_limit' => null,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    private function makeUser(?Plan $plan, int $balance): User
    {
        return User::create([
            'email' => 'preview-test@example.com',
            'password' => 'password',
            'uuid' => '00000000-0000-0000-0000-000000000099',
            'token' => str_repeat('9', 32),
            'balance' => $balance,
            'commission_balance' => 0,
            'transfer_enable' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'is_admin' => 0,
            'is_staff' => 0,
            'plan_id' => $plan?->id,
            'expired_at' => $plan ? time() + 86400 * 29 : null,
            'remind_expire' => 1,
            'remind_traffic' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }
}
