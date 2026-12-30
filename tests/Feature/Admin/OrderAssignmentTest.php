<?php

namespace Tests\Feature\Admin;

use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class OrderAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private string $url;
    private Plan $plan;
    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->url = dirname(route('admin-theme.index', [], false)) . '/order/assign';
        $this->actingAs(User::create([
            'email' => 'assign-admin@example.test', 'password' => 'test', 'uuid' => 'assign-admin',
            'token' => 'assign-admin', 'is_admin' => 1,
        ]), 'sanctum');
        $this->member = User::create([
            'email' => 'assign-member@example.test', 'password' => 'test', 'uuid' => 'assign-member',
            'token' => 'assign-member', 'expired_at' => 0, 'transfer_enable' => 1024, 'banned' => 0,
        ]);
        $this->plan = Plan::create([
            'group_id' => 1, 'transfer_enable' => 100, 'name' => 'Standard',
            'prices' => [Plan::PERIOD_MONTHLY => 10], 'show' => 1, 'renew' => 1, 'sell' => 1,
        ]);
    }

    private function fields(): array
    {
        return [
            'email' => $this->member->email, 'plan_id' => (string) $this->plan->id,
            'period' => 'month_price', 'total_amount' => '29',
        ];
    }

    public function test_manual_amount_is_in_cents_and_pending_orders_block_repeat_assignments(): void
    {
        $reply = $this->postJson($this->url, $this->fields())->assertOk();
        $order = Order::sole();
        $this->assertSame($order->trade_no, $reply->json('data'));
        $this->assertSame(Order::TYPE_NEW_PURCHASE, (int) $order->type);
        $this->assertSame(Order::STATUS_PENDING, (int) $order->status);
        $this->assertSame(29, (int) $order->total_amount);
        $this->assertSame(Plan::PERIOD_MONTHLY, $order->period);
        $this->postJson($this->url, $this->fields())->assertBadRequest();
        $order->update(['status' => Order::STATUS_PROCESSING]);
        $this->postJson($this->url, $this->fields())->assertBadRequest();
        $this->assertSame(1, Order::count());
        $this->assertNull($this->member->fresh()->plan_id);
    }

    public function test_invalid_amounts_and_plan_numbers_cannot_create_an_order(): void
    {
        foreach ([-1, 0.29, '1.5', 'bad', 2147483648] as $amount) {
            $this->postJson($this->url, ['total_amount' => $amount] + $this->fields())->assertUnprocessable();
        }
        $this->postJson($this->url, ['plan_id' => 0] + $this->fields())->assertUnprocessable();
        $this->assertSame(0, Order::count());
    }

    public function test_same_permanent_subscription_is_a_renewal_and_accepts_explicit_zero_price(): void
    {
        $this->member->update(['plan_id' => $this->plan->id, 'expired_at' => null]);
        $this->postJson($this->url, ['period' => 'onetime_price', 'total_amount' => 0] + $this->fields())->assertOk();
        $order = Order::sole();
        $this->assertSame(Order::TYPE_RENEWAL, (int) $order->type);
        $this->assertSame(0, (int) $order->total_amount);
    }

    public function test_expired_subscription_on_a_different_plan_is_a_new_purchase(): void
    {
        $this->member->update(['plan_id' => $this->plan->id + 1, 'expired_at' => time() - 10]);
        $this->postJson($this->url, $this->fields())->assertOk();
        $this->assertSame(Order::TYPE_NEW_PURCHASE, (int) Order::sole()->type);
    }

    public function test_reset_only_applies_to_the_current_active_plan(): void
    {
        $fields = ['period' => 'reset_price'] + $this->fields();
        $this->member->update(['plan_id' => $this->plan->id, 'expired_at' => time() - 10]);
        $this->postJson($this->url, $fields)->assertBadRequest();
        $this->member->update(['plan_id' => $this->plan->id + 1, 'expired_at' => time() + 3600]);
        $this->postJson($this->url, $fields)->assertBadRequest();
        $this->assertSame(0, Order::count());
        $this->member->update(['plan_id' => $this->plan->id]);
        $this->postJson($this->url, $fields)->assertOk();
        $this->assertSame(Order::TYPE_RESET_TRAFFIC, (int) Order::sole()->type);
    }
}
