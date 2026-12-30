<?php

namespace Tests\Feature\Console;

use App\Console\Commands\CheckCommission;
use App\Models\CommissionLog;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderService;
use App\Support\CommissionCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class CheckCommissionTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;
    private User $first;
    private User $second;
    private User $third;
    private string $base;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->third = $this->member('third');
        $this->second = $this->member('second', $this->third);
        $this->first = $this->member('first', $this->second);
        $this->buyer = $this->member('buyer', $this->first);
        $this->base = dirname(route('admin-theme.index', [], false));
        admin_setting(['commission_auto_check_enable' => 0, 'withdraw_close_enable' => 0,
            'commission_distribution_enable' => 0, 'invite_commission' => 10]);
    }

    private function member(string $name, ?User $parent = null): User
    {
        return User::create([
            'email' => "$name@example.test", 'password' => 'test', 'uuid' => $name, 'token' => $name,
            'invite_user_id' => $parent?->id, 'commission_type' => User::COMMISSION_TYPE_PERIOD,
        ]);
    }

    private function order(int $amount = 1000, int $commissionStatus = 1, int $status = Order::STATUS_COMPLETED): Order
    {
        $order = new Order([
            'user_id' => $this->buyer->id, 'plan_id' => 1, 'period' => 'monthly',
            'type' => Order::TYPE_NEW_PURCHASE, 'trade_no' => 'commission-' . ++$this->sequence,
            'total_amount' => $amount, 'status' => $status, 'commission_status' => $commissionStatus,
        ]);
        (new OrderService($order))->setInvite($this->buyer);
        $order->saveOrFail();
        return $order->refresh();
    }

    private function levels(float $one, float $two, float $three): void
    {
        admin_setting([
            'commission_distribution_enable' => 1, 'commission_distribution_l1' => $one,
            'commission_distribution_l2' => $two, 'commission_distribution_l3' => $three,
        ]);
    }

    public function test_zero_override_and_unset_rate_match_the_invitation_page(): void
    {
        $this->actingAs($this->first, 'sanctum');
        $this->first->update(['commission_rate' => 0]);
        $this->assertSame(0, (int) $this->order(999)->commission_balance);
        $this->getJson('/api/v1/user/invite/fetch')->assertOk()->assertJsonPath('data.stat.3', 0);
        $this->first->update(['commission_rate' => null]);
        $this->assertSame(3, (int) $this->order(29)->commission_balance);
        $this->getJson('/api/v1/user/invite/fetch')->assertOk()->assertJsonPath('data.stat.3', 10);
        $this->artisan('check:commission')->assertSuccessful();
        $this->assertSame(3, (int) $this->first->refresh()->commission_balance);
        $this->assertSame(1, CommissionLog::count());
    }

    public function test_a_zero_level_advances_to_the_next_inviter_and_logs_exact_cents_once(): void
    {
        $this->levels(0, 66.67, 33.33);
        $order = $this->order(1010);
        $this->artisan('check:commission')->assertSuccessful();
        $this->artisan('check:commission')->assertSuccessful();
        $this->assertSame(0, (int) $this->first->refresh()->commission_balance);
        $this->assertSame(67, (int) $this->second->refresh()->commission_balance);
        $this->assertSame(34, (int) $this->third->refresh()->commission_balance);
        $this->assertSame(2, (int) $order->refresh()->commission_status);
        $this->assertSame(101, (int) $order->actual_commission_balance);
        $this->assertSame(2, CommissionLog::count());
        $this->assertDatabaseHas('v2_commission_log', ['invite_user_id' => $this->second->id, 'get_amount' => 67]);
        $this->assertDatabaseHas('v2_commission_log', ['invite_user_id' => $this->third->id, 'get_amount' => 34]);
    }

    public function test_amounts_round_per_order_and_never_issue_two_cents_from_one(): void
    {
        $this->levels(50, 50, 0);
        $this->assertSame([1, 0, 0], CommissionCalculator::split(1));
        $this->assertSame([2, 1, 0], CommissionCalculator::split(3));
        admin_setting(['withdraw_close_enable' => 1]);
        $this->actingAs($this->first, 'sanctum');
        $one = $this->order(10, 0);
        $two = $this->order(10, 0);
        $this->getJson('/api/v1/user/invite/fetch')->assertOk()->assertJsonPath('data.stat.2', 2);
        Order::whereKey([$one->id, $two->id])->update(['commission_status' => 1]);
        $this->artisan('check:commission')->assertSuccessful();
        $this->assertSame(2, (int) CommissionLog::sum('get_amount'));
        $this->assertSame(2, (int) $this->first->refresh()->balance);
        $this->assertSame(0, (int) $this->second->refresh()->balance);
        $this->assertSame(0, (int) $this->first->commission_balance);
    }

    public function test_approval_cannot_be_replayed_after_payment_or_applied_to_cancelled_orders(): void
    {
        $this->actingAs($this->member('admin')->forceFill(['is_admin' => 1]), 'sanctum');
        $cancelled = $this->order(500, 0, Order::STATUS_CANCELLED);
        $this->order(500, 1, Order::STATUS_PENDING);
        $completed = $this->order(500, 0);
        $approve = fn (Order $order) => $this->postJson($this->base . '/order/update', [
            'trade_no' => $order->trade_no, 'commission_status' => 1,
        ]);
        $approve($cancelled)->assertBadRequest();
        $approve($completed)->assertOk();
        $this->artisan('check:commission')->assertSuccessful();
        $approve($completed)->assertStatus(409);
        $this->artisan('check:commission')->assertSuccessful();
        $this->assertSame(50, (int) $this->first->refresh()->commission_balance);
        $this->assertSame(1, CommissionLog::count());
    }

    public function test_a_failed_log_write_rolls_back_credit_and_allows_retry(): void
    {
        $order = $this->order();
        $this->levels(50, 50, 0);
        $block = true;
        CommissionLog::creating(function (CommissionLog $log) use (&$block) {
            return !($block && (int) $log->invite_user_id === $this->second->id);
        });
        try {
            app(CheckCommission::class)->autoPayCommission();
            $this->fail('Expected the second commission log write to fail.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('佣金入账失败', $exception->getMessage());
        }
        $this->assertSame(1, (int) $order->refresh()->commission_status);
        $this->assertSame(0, (int) $this->first->refresh()->commission_balance);
        $this->assertSame(0, (int) $this->second->refresh()->commission_balance);
        $this->assertSame(0, CommissionLog::count());
        $block = false;
        app(CheckCommission::class)->autoPayCommission();
        $this->assertSame(100, (int) CommissionLog::sum('get_amount'));
    }

    public function test_a_failed_order_does_not_hold_back_the_rest_of_the_batch(): void
    {
        $blocked = $this->order();
        $next = $this->order(400);
        $reject = true;
        CommissionLog::creating(function (CommissionLog $log) use ($blocked, &$reject) {
            return !$reject || $log->trade_no !== $blocked->trade_no;
        });
        try {
            app(CheckCommission::class)->autoPayCommission();
            $this->fail('An incomplete batch must still signal failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('佣金入账失败', $exception->getMessage());
        }
        $this->assertSame(1, (int) $blocked->refresh()->commission_status);
        $this->assertSame(2, (int) $next->refresh()->commission_status);
        $this->assertSame(40, (int) $this->first->refresh()->commission_balance);
        $this->assertSame(1, CommissionLog::count());
        $reject = false;
        $this->artisan('check:commission')->assertSuccessful();
        $this->assertSame(140, (int) $this->first->refresh()->commission_balance);
        $this->assertSame(2, CommissionLog::count());
    }

    public function test_partial_distribution_changes_are_validated_with_existing_settings(): void
    {
        $this->actingAs($this->member('admin')->forceFill(['is_admin' => 1]), 'sanctum');
        $this->levels(65, 25, 10);
        $url = $this->base . '/config/save';
        $this->postJson($url, ['commission_distribution_l3' => 10.01])->assertUnprocessable();
        $this->postJson($url, ['commission_distribution_l2' => -5])->assertUnprocessable();
        $this->postJson($url, ['invite_commission' => 101])->assertUnprocessable();
        $this->assertSame([6500, 2500, 1000], CommissionCalculator::levels());
        $this->postJson($url, ['commission_distribution_l1' => 50.5, 'commission_distribution_l3' => 24.5])->assertOk();
        $this->assertSame([5050, 2500, 2450], CommissionCalculator::levels());
    }
}
