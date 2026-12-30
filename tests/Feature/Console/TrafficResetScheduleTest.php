<?php

namespace Tests\Feature\Console;

use App\Models\Plan;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Services\TrafficResetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TrafficResetScheduleTest extends TestCase
{
    use RefreshDatabase;

    private function due(int $method): User
    {
        Queue::fake();
        $plan = Plan::create([
            'name' => 'Scheduled', 'transfer_enable' => 100, 'reset_traffic_method' => $method,
            'prices' => [Plan::PERIOD_MONTHLY => 10], 'sell' => 1, 'show' => 1, 'renew' => 1,
        ]);
        $user = User::create([
            'email' => "reset{$plan->id}@example.test", 'password' => 'test', 'uuid' => "test{$plan->id}", 'token' => "sample{$plan->id}",
            'u' => 15, 'd' => 35, 'transfer_enable' => 100, 'expired_at' => time() + 120 * 86400,
            'plan_id' => $plan->id, 'banned' => false,
        ]);
        $user->update(['next_reset_at' => time() - 10]);
        return $user->refresh();
    }

    public function test_old_snapshot_cannot_clear_traffic_reported_after_first_reset(): void
    {
        $user = $this->due(Plan::RESET_TRAFFIC_MONTHLY);
        $stale = $user->fresh();
        $service = new TrafficResetService();
        $this->assertTrue($service->checkAndReset($user));
        $this->assertSame(0, (int) $user->fresh()->d);
        User::whereKey($user->id)->update(['d' => 7]);
        $this->assertFalse($service->checkAndReset($stale));
        $this->assertSame(7, (int) $user->fresh()->d);
        $this->assertSame(1, TrafficResetLog::where('user_id', $user->id)->count());
        $this->assertSame(50, (int) TrafficResetLog::where('user_id', $user->id)->value('old_total'));
    }

    public function test_force_recalculation_clears_obsolete_timers_without_touching_usage(): void
    {
        $user = $this->due(Plan::RESET_TRAFFIC_NEVER);
        $this->artisan('reset:traffic --force')->assertSuccessful();
        $this->assertNull($user->fresh()->next_reset_at);
        $this->assertSame(35, (int) $user->fresh()->d);
    }

    public function test_scheduled_command_only_resets_due_active_subscriptions_once(): void
    {
        $eligible = $this->due(Plan::RESET_TRAFFIC_MONTHLY);
        $disabled = $this->due(Plan::RESET_TRAFFIC_MONTHLY);
        $expired = $this->due(Plan::RESET_TRAFFIC_MONTHLY);
        User::whereKey($disabled->id)->update(['banned' => true]);
        User::whereKey($expired->id)->update(['expired_at' => time() - 1]);
        $this->artisan('reset:traffic')->assertSuccessful();
        $this->artisan('reset:traffic')->assertSuccessful();
        $this->assertSame(0, $eligible->refresh()->d);
        $this->assertGreaterThan(time(), $eligible->next_reset_at);
        $this->assertSame(35, $disabled->fresh()->d);
        $this->assertSame(35, $expired->fresh()->d);
        $this->assertSame(1, TrafficResetLog::count());
        $this->assertSame(TrafficResetLog::SOURCE_CRON, TrafficResetLog::first()->trigger_source);
    }

    public function test_fix_null_does_not_move_existing_timers_or_reset_usage(): void
    {
        $missing = $this->due(Plan::RESET_TRAFFIC_MONTHLY);
        $existing = $this->due(Plan::RESET_TRAFFIC_MONTHLY);
        User::whereKey($missing->id)->update(['next_reset_at' => null]);
        $this->artisan('reset:traffic --fix-null')->assertSuccessful();
        $this->assertGreaterThan(time(), $missing->refresh()->next_reset_at);
        $this->assertSame(35, $missing->d);
        $this->assertSame($existing->next_reset_at, $existing->fresh()->next_reset_at);
        $this->assertSame(0, TrafficResetLog::count());
    }

    public function test_switching_reset_method_reschedules_users_without_overwriting_a_newer_timer(): void
    {
        $user = $this->due(Plan::RESET_TRAFFIC_MONTHLY);
        $before = $user->fresh('plan');
        $user->plan->update(['reset_traffic_method' => Plan::RESET_TRAFFIC_NEVER]);
        $this->assertNull($user->fresh()->next_reset_at);
        $this->assertFalse((new TrafficResetService())->refreshSchedule($before));
        $this->assertNull($user->fresh()->next_reset_at);
        $user->plan->update(['reset_traffic_method' => Plan::RESET_TRAFFIC_FIRST_DAY_MONTH]);
        $this->assertGreaterThan(time(), $user->refresh()->next_reset_at);
        $this->assertSame(35, $user->d);
    }

    public function test_small_batches_progress_past_skipped_timers(): void
    {
        $this->due(Plan::RESET_TRAFFIC_MONTHLY);
        $this->due(Plan::RESET_TRAFFIC_NEVER);
        $last = $this->due(Plan::RESET_TRAFFIC_MONTHLY);
        $result = (new TrafficResetService())->batchCheckReset(1);
        $this->assertSame(3, $result['total_batches']);
        $this->assertSame(3, $result['total_processed']);
        $this->assertSame(2, $result['total_reset']);
        $this->assertSame(0, $result['error_count']);
        $this->assertSame($last->id, $result['last_processed_id']);
        $this->assertSame(0, $last->fresh()->d);
    }

    public function test_never_reset_keeps_usage_even_if_a_stale_timer_exists(): void
    {
        $user = $this->due(Plan::RESET_TRAFFIC_NEVER);
        $service = new TrafficResetService();
        $this->assertFalse($service->checkAndReset($user));
        $this->assertNull($user->fresh()->next_reset_at);
        $this->assertSame(35, (int) $user->fresh()->d);
        $this->assertSame(0, TrafficResetLog::where('user_id', $user->id)->count());
        // An explicitly requested manual reset is still supported.
        $this->assertTrue($service->performReset($user->fresh()));
        $this->assertSame(0, (int) $user->fresh()->d);
    }
}
