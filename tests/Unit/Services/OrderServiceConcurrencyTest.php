<?php

namespace Tests\Unit\Services;

use App\Exceptions\ApiException;
use App\Models\GiftCardCode;
use App\Models\GiftCardTemplate;
use App\Models\Order;
use App\Models\Plan;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Services\GiftCardService;
use App\Services\OrderService;
use App\Services\PlanService;
use App\Services\TrafficResetService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderServiceConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_cancel_only_refunds_once_when_called_with_stale_order_models(): void
    {
        $user = $this->makeUser(['balance' => 0]);
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan, [
            'status' => Order::STATUS_PENDING,
            'balance_amount' => 100,
            'total_amount' => 1000,
        ]);

        $firstStaleOrder = Order::findOrFail($order->id);
        $secondStaleOrder = Order::findOrFail($order->id);

        $this->assertTrue((new OrderService($firstStaleOrder))->cancel());
        $this->assertFalse((new OrderService($secondStaleOrder))->cancel());
        $this->assertSame(100, User::findOrFail($user->id)->balance);
    }

    public function test_open_only_applies_subscription_once_when_called_with_stale_order_models(): void
    {
        $user = $this->makeUser([
            'balance' => 0,
            'expired_at' => 0,
            'transfer_enable' => 0,
            'u' => 1073741824,
            'd' => 0,
        ]);
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan, [
            'status' => Order::STATUS_PROCESSING,
            'balance_amount' => 1100,
            'total_amount' => 0,
            // An upgrade created before the cap was introduced must honor its credit once.
            'surplus_credit' => 321,
        ]);

        $before = time();
        $firstStaleOrder = Order::findOrFail($order->id);
        $secondStaleOrder = Order::findOrFail($order->id);

        (new OrderService($firstStaleOrder))->open();
        (new OrderService($secondStaleOrder))->open();

        $user->refresh();
        $this->assertSame(321, $user->balance);
        $this->assertSame(1, $user->reset_count);
        $this->assertSame(Order::STATUS_COMPLETED, Order::findOrFail($order->id)->status);
        $this->assertLessThan($before + (45 * 86400), $user->expired_at);
    }

    public function test_new_order_event_and_initial_plan_activation_reset_the_same_usage_only_once(): void
    {
        admin_setting(['new_order_event_id' => 1]);
        $plan = $this->makePlan();
        $user = $this->makeUser(['u' => 11, 'd' => 21]);
        $order = $this->makeOrder($user, $plan, ['status' => Order::STATUS_PROCESSING]);
        (new OrderService($order))->open();
        $user->refresh();
        $this->assertSame(1, $user->reset_count);
        $this->assertGreaterThan(time(), $user->next_reset_at);
        $log = TrafficResetLog::where('user_id', $user->id)->sole();
        $this->assertSame(32, (int) $log->old_total);
        $this->assertSame(TrafficResetLog::TYPE_MONTHLY, $log->reset_type);
    }

    public function test_a_failed_reset_leaves_the_order_processing_and_can_be_retried(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['plan_id' => $plan->id, 'd' => 30, 'expired_at' => time() + 86400]);
        $order = $this->makeOrder($user, $plan, [
            'type' => Order::TYPE_RESET_TRAFFIC, 'period' => Plan::PERIOD_RESET_TRAFFIC,
            'status' => Order::STATUS_PROCESSING,
        ]);
        $this->mock(TrafficResetService::class)->shouldReceive('performReset')->once()->andReturnFalse();
        try {
            (new OrderService($order))->open();
            $this->fail('A reset failure must stop fulfillment.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('重置', $exception->getMessage());
        }
        $this->assertSame(Order::STATUS_PROCESSING, $order->fresh()->status);
        $this->assertSame(30, $user->fresh()->d);
        $this->app->forgetInstance(TrafficResetService::class);
        (new OrderService($order->fresh()))->open();
        $this->assertSame(Order::STATUS_COMPLETED, $order->fresh()->status);
        $this->assertSame(0, $user->fresh()->d);
    }

    public function test_switching_from_one_time_to_periodic_does_not_carry_exhausted_traffic_into_the_new_plan(): void
    {
        admin_setting(['change_order_event_id' => 0]);
        $old = $this->makePlan(['prices' => [Plan::PERIOD_ONETIME => 9]]);
        $new = $this->makePlan(['transfer_enable' => 10]);
        $user = $this->makeUser([
            'plan_id' => $old->id, 'transfer_enable' => 20 * 1024 ** 3, 'd' => 20 * 1024 ** 3,
            'expired_at' => null,
        ]);
        $order = $this->makeOrder($user, $new, [
            'type' => Order::TYPE_UPGRADE, 'status' => Order::STATUS_PROCESSING,
        ]);
        (new OrderService($order))->open();
        $user->refresh();
        $this->assertSame(0, $user->d);
        $this->assertSame(10 * 1024 ** 3, $user->transfer_enable);
        $this->assertGreaterThan(time(), $user->expired_at);
        $this->assertTrue($user->isAvailable());
        $this->assertSame(1, TrafficResetLog::where('user_id', $user->id)->count());
    }

    public function test_renewal_obeys_the_selected_reset_event(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['plan_id' => $plan->id, 'd' => 31, 'expired_at' => time() + 86400]);
        foreach ([0, 1] as $event) {
            admin_setting(['renew_order_event_id' => $event]);
            $order = $this->makeOrder($user, $plan, [
                'type' => Order::TYPE_RENEWAL, 'status' => Order::STATUS_PROCESSING,
            ]);
            (new OrderService($order))->open();
            $this->assertSame($event ? 0 : 31, $user->fresh()->d);
            $this->assertSame($event, TrafficResetLog::where('user_id', $user->id)->count());
        }
    }

    public function test_renewal_clamps_february_in_the_panel_timezone_even_with_legacy_periods(): void
    {
        $zone = 'Asia/Shanghai';
        config(['app.timezone' => $zone]);
        $plan = $this->makePlan();
        $user = $this->makeUser(['plan_id' => $plan->id, 'expired_at' => Carbon::parse('2032-01-31 01:02:03', $zone)->timestamp]);
        foreach (['month_price' => '2032-02-29 01:02:03', Plan::PERIOD_YEARLY => '2033-02-28 01:02:03'] as $period => $expected) {
            $order = $this->makeOrder($user, $plan, [
                'type' => Order::TYPE_RENEWAL, 'period' => $period, 'status' => Order::STATUS_PROCESSING,
            ]);
            (new OrderService($order))->open();
            $this->assertSame(Carbon::parse($expected, $zone)->timestamp, $user->refresh()->expired_at);
        }
    }

    public function test_plan_helpers_preserve_cent_precision_and_configured_free_periods(): void
    {
        $plan = $this->makePlan();
        $plan->setPeriodPrice(Plan::PERIOD_MONTHLY, 10.99);
        $plan->setPeriodPrice(Plan::PERIOD_QUARTERLY, 0);
        $plan->setResetTrafficPrice(0.99);
        $plan->save();
        $plan->refresh();
        $this->assertSame(10.99, $plan->getPriceByPeriod(Plan::PERIOD_MONTHLY));
        $this->assertSame(0.99, $plan->getResetTrafficPrice());
        $this->assertTrue($plan->canResetTraffic());
        $this->assertSame([Plan::PERIOD_MONTHLY, Plan::PERIOD_QUARTERLY, Plan::PERIOD_RESET_TRAFFIC],
            array_keys((new PlanService($plan))->getAvailablePeriods($plan)));
        $this->assertSame(0, $plan->getPriceList()[Plan::PERIOD_QUARTERLY]['price']);
    }

    public function test_legacy_reset_orders_are_not_credited_as_a_previous_subscription(): void
    {
        $old = $this->makePlan(['transfer_enable' => 10]);
        $new = $this->makePlan(['transfer_enable' => 20, 'prices' => [Plan::PERIOD_ONETIME => 50]]);
        $user = $this->makeUser(['plan_id' => $old->id, 'expired_at' => null, 'transfer_enable' => 10 * 1024 ** 3, 'u' => 1024 ** 3]);
        $paid = $this->makeOrder($user, $old, [
            'type' => Order::TYPE_NEW_PURCHASE, 'period' => 'onetime_price', 'total_amount' => 1000, 'status' => Order::STATUS_COMPLETED,
        ]);
        $this->makeOrder($user, $old, [
            'type' => Order::TYPE_RESET_TRAFFIC, 'period' => 'reset_price', 'total_amount' => 950, 'status' => Order::STATUS_COMPLETED,
        ]);
        $order = $this->makeOrder($user, $new, ['period' => 'onetime_price', 'total_amount' => 5000]);
        (new OrderService($order))->setOrderType($user);
        $this->assertSame(900, $order->surplus_amount);
        $this->assertSame([$paid->id], $order->surplus_order_ids);
    }

    public function test_only_the_current_traffic_pack_contributes_to_credit_and_whole_cents_are_exact(): void
    {
        $old = $this->makePlan(['transfer_enable' => 100]);
        $new = $this->makePlan(['transfer_enable' => 200, 'prices' => [Plan::PERIOD_ONETIME => 50]]);
        $user = $this->makeUser(['plan_id' => $old->id, 'expired_at' => null, 'transfer_enable' => 100 * 1024 ** 3, 'd' => 71 * 1024 ** 3]);
        $this->makeOrder($user, $old, [
            'period' => 'onetime_price', 'total_amount' => 900, 'status' => Order::STATUS_COMPLETED,
        ]);
        $active = $this->makeOrder($user, $old, [
            'type' => Order::TYPE_RENEWAL, 'period' => Plan::PERIOD_ONETIME, 'total_amount' => 100, 'status' => Order::STATUS_COMPLETED,
        ]);
        $order = OrderService::createFromRequest($user, $new, 'onetime_price');
        $this->assertSame(29, $order->surplus_amount);
        $this->assertSame([$active->id], $order->surplus_order_ids);
        $user->d += 1;
        $this->assertSame(28, OrderService::preview($user, $new, 'onetime_price')['surplus_amount']);
    }

    public function test_gift_card_redeem_only_grants_rewards_once_for_stale_code_models(): void
    {
        $user = $this->makeUser(['balance' => 0]);
        $template = GiftCardTemplate::create([
            'name' => 'race-test',
            'description' => 'race-test',
            'type' => GiftCardTemplate::TYPE_GENERAL,
            'status' => 1,
            'rewards' => ['balance' => 100],
            'admin_id' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        GiftCardCode::create([
            'template_id' => $template->id,
            'code' => 'RACEUNITTEST',
            'status' => GiftCardCode::STATUS_UNUSED,
            'usage_count' => 0,
            'max_usage' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        $firstService = (new GiftCardService('RACEUNITTEST'))->setUser(User::findOrFail($user->id));
        $secondService = (new GiftCardService('RACEUNITTEST'))->setUser(User::findOrFail($user->id));

        $firstService->validate();
        $secondService->validate();
        $firstService->redeem();

        try {
            $secondService->redeem();
            $this->fail('The second stale gift card redeem should fail.');
        } catch (ApiException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }

        $user->refresh();
        $code = GiftCardCode::where('code', 'RACEUNITTEST')->firstOrFail();
        $this->assertSame(100, $user->balance);
        $this->assertSame(1, $code->usage_count);
        $this->assertSame(1, $code->usages()->count());
    }

    public function test_checkout_rejects_negative_order_amount(): void
    {
        $user = $this->makeUser(['balance' => 0]);
        Sanctum::actingAs($user);

        $order = $this->makeOrder($user, $this->makePlan(), [
            'status' => Order::STATUS_PENDING,
            'total_amount' => -1,
        ]);

        $response = $this->postJson('/api/v1/user/order/checkout', [
            'trade_no' => $order->trade_no,
        ]);

        $response->assertStatus(400);
        $this->assertSame(Order::STATUS_PENDING, Order::findOrFail($order->id)->status);
        $this->assertNull(User::findOrFail($user->id)->plan_id);
    }

    private function makeUser(array $overrides = []): User
    {
        return User::create(array_merge([
            'email' => 'race-test@example.com',
            'password' => 'password',
            'uuid' => '00000000-0000-0000-0000-000000000001',
            'token' => '0123456789abcdef0123456789abcdef',
            'balance' => 0,
            'commission_balance' => 0,
            'transfer_enable' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'is_admin' => 0,
            'is_staff' => 0,
            'expired_at' => 0,
            'remind_expire' => 1,
            'remind_traffic' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    private function makePlan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'group_id' => null,
            'transfer_enable' => 1111,
            'name' => 'Race Test Plan',
            'speed_limit' => null,
            'show' => 1,
            'sort' => 0,
            'renew' => 1,
            'prices' => [
                Plan::PERIOD_MONTHLY => 11,
            ],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
            'sell' => 1,
            'device_limit' => null,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    private function makeOrder(User $user, Plan $plan, array $overrides = []): Order
    {
        return Order::create(array_merge([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => uniqid('race_', true),
            'total_amount' => 0,
            'balance_amount' => 0,
            'status' => Order::STATUS_PENDING,
            'commission_status' => 0,
            'commission_balance' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }
}
