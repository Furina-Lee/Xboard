<?php

namespace Tests\Unit\Services;

use App\Exceptions\ApiException;
use App\Jobs\NodeUserSyncJob;
use App\Models\GiftCardCode;
use App\Models\GiftCardTemplate;
use App\Models\GiftCardUsage;
use App\Models\Plan;
use App\Models\Server;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Services\GiftCardService;
use App\Services\TrafficResetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class GiftCardFulfillmentTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $fields = []): User
    {
        Queue::fake();
        $id = User::count() + 1;
        return User::create(array_merge([
            'email' => "member{$id}@example.test", 'password' => 'test', 'uuid' => "member-{$id}", 'token' => "member-{$id}",
            'expired_at' => time() - 86400, 'balance' => 0, 'banned' => false, 'transfer_enable' => 100, 'u' => 17, 'd' => 23,
        ], $fields));
    }

    private function plan(array $prices = [Plan::PERIOD_MONTHLY => 25]): Plan
    {
        return Plan::create([
            'name' => 'Card plan', 'transfer_enable' => 10, 'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'prices' => $prices, 'show' => 1, 'sell' => 1, 'renew' => 1,
        ]);
    }

    private function gift(int $type, array $rewards, array $extra = []): GiftCardService
    {
        $template = GiftCardTemplate::create(array_merge([
            'name' => 'Gift', 'type' => $type, 'status' => true, 'rewards' => $rewards, 'admin_id' => 1,
        ], $extra));
        $code = GiftCardCode::create([
            'template_id' => $template->id, 'code' => 'TESTCARD' . $template->id,
            'status' => GiftCardCode::STATUS_UNUSED, 'usage_count' => 0, 'max_usage' => 1,
        ]);
        return new GiftCardService($code->code);
    }

    public function test_festival_multiplier_changes_quantities_but_not_plan_ids_or_invite_rate(): void
    {
        $plan = $this->plan();
        $user = $this->user();
        $gift = $this->gift(GiftCardTemplate::TYPE_PLAN, [
            'plan_id' => $plan->id, 'plan_validity_days' => 10, 'invite_reward_rate' => 0.25,
        ], ['special_config' => ['start_time' => time() - 10, 'end_time' => time() + 3600, 'festival_bonus' => 2]]);
        $preview = $gift->setUser($user)->previewRewards();
        $this->assertSame($plan->id, $preview['plan_id']);
        $this->assertSame(0.25, $preview['invite_reward_rate']);
        $this->assertSame(20, $preview['plan_validity_days']);
        $before = time();
        $gift->redeem();
        $user->refresh();
        $this->assertSame($plan->id, $user->plan_id);
        $this->assertGreaterThanOrEqual($before + 20 * 86400, $user->expired_at);
        $this->assertSame(0, (int) $user->u + (int) $user->d);
    }

    public function test_cancelled_usage_record_rolls_back_redemption_and_balance(): void
    {
        $user = $this->user();
        $gift = $this->gift(GiftCardTemplate::TYPE_GENERAL, ['balance' => 125]);
        GiftCardUsage::creating(static fn () => false);
        $this->assertRejectedWithoutUsage($gift->setUser($user));
        $this->assertSame(0, (int) $user->refresh()->balance);
    }

    public function test_cancelled_reset_record_rolls_back_plan_traffic_and_code(): void
    {
        $user = $this->user();
        $gift = $this->gift(GiftCardTemplate::TYPE_PLAN, ['plan_id' => $this->plan()->id, 'plan_validity_days' => 10]);
        TrafficResetLog::creating(static fn () => false);
        $this->assertRejectedWithoutUsage($gift->setUser($user));
        $this->assertNull($user->refresh()->plan_id);
        $this->assertSame(40, (int) $user->u + (int) $user->d);
    }

    public function test_deleted_plan_does_not_consume_the_code(): void
    {
        $gift = $this->gift(GiftCardTemplate::TYPE_PLAN, ['plan_id' => 99999, 'plan_validity_days' => 10]);
        $this->assertRejectedWithoutUsage($gift->setUser($this->user()));
    }

    public function test_plan_card_syncs_departure_and_activation_once_even_when_resetting_usage(): void
    {
        $plan = $this->plan();
        $plan->update(['group_id' => 7]);
        $user = $this->user(['group_id' => 6]);
        $nodes = [];
        foreach ([6, 7] as $group) {
            $node = Server::create([
                'type' => 'mx', 'name' => 'Local', 'group_ids' => [$group], 'show' => true, 'enabled' => true,
                'rate' => 1, 'host' => 'example.test', 'port' => '443', 'server_port' => 10000 + $group,
            ]);
            $nodes[$group] = $node->id;
            Cache::put("node_ws_alive:{$node->id}", true, 60);
        }
        $gift = $this->gift(GiftCardTemplate::TYPE_PLAN, ['plan_id' => $plan->id, 'plan_validity_days' => 5]);
        Queue::fake();
        $events = [];
        Redis::shouldReceive('publish')->andReturnUsing(function ($channel, $payload) use (&$events) {
            $event = json_decode($payload, true);
            $events[] = [$event['node_id'], $event['data']['action'], $event['data']['users'][0]['id']];
            return 1;
        });
        $gift->setUser($user)->redeem();
        Queue::pushed(NodeUserSyncJob::class)->each(fn ($job) => $job->handle());
        $this->assertSame([
            [$nodes[6], 'remove', $user->id],
            [$nodes[7], 'add', $user->id],
        ], $events);
    }

    public function test_plan_card_without_days_previews_and_grants_the_shortest_configured_term(): void
    {
        $plan = $this->plan([
            Plan::PERIOD_YEARLY => 50, Plan::PERIOD_QUARTERLY => 2.50, Plan::PERIOD_MONTHLY => null,
            Plan::PERIOD_ONETIME => 10, Plan::PERIOD_RESET_TRAFFIC => 0.90,
        ]);
        $user = $this->user();
        $gift = $this->gift(GiftCardTemplate::TYPE_PLAN, ['plan_id' => $plan->id])->setUser($user);
        $this->assertSame(90, $gift->previewRewards()['plan_validity_days']);
        $now = time();
        $gift->redeem();
        $this->assertGreaterThanOrEqual($now + 90 * 86400, $user->refresh()->expired_at);
        $this->assertLessThanOrEqual(time() + 90 * 86400, $user->expired_at);
    }

    public function test_only_a_one_time_plan_may_default_to_unlimited_duration(): void
    {
        $plan = $this->plan([Plan::PERIOD_ONETIME => 10, Plan::PERIOD_RESET_TRAFFIC => 0.90]);
        $user = $this->user();
        $gift = $this->gift(GiftCardTemplate::TYPE_PLAN, ['plan_id' => $plan->id, 'plan_validity_days' => 0])->setUser($user);
        $this->assertSame(0, $gift->previewRewards()['plan_validity_days']);
        $gift->redeem();
        $this->assertNull($user->refresh()->expired_at);
        $this->assertTrue($user->isActive());
    }

    public function test_a_reset_pack_alone_does_not_define_a_default_card_duration(): void
    {
        $plan = $this->plan([Plan::PERIOD_RESET_TRAFFIC => 0.90]);
        $gift = $this->gift(GiftCardTemplate::TYPE_PLAN, ['plan_id' => $plan->id]);
        $this->assertRejectedWithoutUsage($gift->setUser($this->user()));
    }

    public function test_template_plan_filters_and_zero_optional_rewards_match_admin_form(): void
    {
        $plan = $this->plan();
        $withPlan = $this->user(['plan_id' => $plan->id]);
        $withoutPlan = $this->user();
        $rewards = ['balance' => 125, 'expire_days' => 0, 'transfer_enable' => 0, 'reset_package' => false];
        $only = $this->gift(GiftCardTemplate::TYPE_GENERAL, $rewards, ['conditions' => ['allowed_plans' => [$plan->id]]]);
        $this->assertRejectedWithoutUsage($only->setUser($withoutPlan));
        $except = $this->gift(GiftCardTemplate::TYPE_GENERAL, $rewards, ['conditions' => ['disallowed_plans' => [$plan->id]]]);
        $this->assertRejectedWithoutUsage($except->setUser($withPlan));
        $except->setUser($withoutPlan)->redeem();
        $this->assertSame(125, $withoutPlan->fresh()->balance);
    }

    public function test_only_an_explicitly_saved_reward_rate_affects_future_redemptions(): void
    {
        $inviter = $this->user();
        $user = $this->user(['invite_user_id' => $inviter->id]);
        $extra = ['limits' => ['invite_reward_rate' => 0.25]];
        $this->gift(GiftCardTemplate::TYPE_GENERAL, ['balance' => 100], $extra)->setUser($user)->redeem();
        $this->assertSame(0, $inviter->fresh()->balance);
        $this->gift(GiftCardTemplate::TYPE_GENERAL, ['balance' => 100, 'invite_reward_rate' => 0.25], $extra)
            ->setUser($user)->redeem();
        $this->assertSame(25, $inviter->fresh()->balance);
        $this->assertSame(200, $user->fresh()->balance);
    }

    public function test_unavailable_reset_rolls_back_both_the_card_and_the_other_rewards(): void
    {
        $user = $this->user(['plan_id' => $this->plan()->id, 'expired_at' => time() + 86400]);
        $gift = $this->gift(GiftCardTemplate::TYPE_GENERAL, ['balance' => 300, 'reset_package' => true]);
        $this->mock(TrafficResetService::class)->shouldReceive('performReset')->once()->andReturnFalse();
        $this->assertRejectedWithoutUsage($gift->setUser($user));
        $this->assertSame(0, (int) $user->fresh()->balance);
    }

    public function test_decimal_gift_multipliers_preserve_whole_cents_and_truncate_only_fractional_units(): void
    {
        $inviter = $this->user();
        $user = $this->user(['invite_user_id' => $inviter->id, 'plan_id' => $this->plan()->id]);
        $this->gift(GiftCardTemplate::TYPE_GENERAL, [
            'balance' => 100, 'transfer_enable' => 101, 'invite_reward_rate' => 0.29,
        ])->setUser($user)->redeem();
        $this->assertSame(29, $inviter->fresh()->balance);
        $this->assertSame(129, $inviter->fresh()->transfer_enable);

        $bonus = $this->gift(GiftCardTemplate::TYPE_GENERAL, ['balance' => 100, 'transfer_enable' => 105], [
            'special_config' => ['start_time' => time() - 60, 'end_time' => time() + 3600, 'festival_bonus' => 1.15],
        ])->setUser($user);
        $this->assertSame(115, $bonus->previewRewards()['balance']);
        $this->assertSame(120, $bonus->redeem()['rewards']['transfer_enable']);
        $this->assertSame(215, $user->fresh()->balance);
    }

    public function test_combined_renewal_and_reset_schedules_the_new_expiry_with_only_one_node_update(): void
    {
        $expires = time() + 3600;
        $user = $this->user(['plan_id' => $this->plan()->id, 'expired_at' => $expires]);
        Queue::fake();
        $this->gift(GiftCardTemplate::TYPE_GENERAL, ['expire_days' => 6, 'reset_package' => true])
            ->setUser($user)->redeem();
        $user->refresh();
        $this->assertSame($expires + 6 * 86400, $user->expired_at);
        $this->assertSame(0, $user->u + $user->d);
        $this->assertSame(1, $user->reset_count);
        $this->assertSame(app(TrafficResetService::class)->calculateNextResetTime($user)->timestamp, $user->next_reset_at);
        Queue::assertPushed(NodeUserSyncJob::class, 1);
    }

    public function test_a_gift_cannot_turn_an_unlimited_benefit_into_a_limited_one(): void
    {
        foreach ([null, 0] as $unlimited) {
            $user = $this->user(['plan_id' => $this->plan()->id, 'expired_at' => null, 'device_limit' => $unlimited]);
            $gift = $this->gift(GiftCardTemplate::TYPE_GENERAL, [
                'balance' => 75, 'expire_days' => 3, 'device_limit' => 2,
            ])->setUser($user);
            $this->assertTrue($gift->checkUserEligibility()['can_redeem']);
            $this->assertSame(['balance' => 75], $gift->previewRewards());
            $this->assertSame(['balance' => 75], $gift->redeem()['rewards']);
            $user->refresh();
            $this->assertNull($user->expired_at);
            $this->assertSame($unlimited, $user->device_limit);
            $this->assertSame(75, $user->balance);
            $unused = $this->gift(GiftCardTemplate::TYPE_GENERAL, ['expire_days' => 5])->setUser($user);
            $this->assertFalse($unused->checkUserEligibility()['can_redeem']);
            $this->assertRejectedWithoutUsage($unused);
        }
    }

    public function test_ordinary_expiry_and_device_top_ups_keep_their_full_value(): void
    {
        $expires = time() + 3600;
        $user = $this->user(['plan_id' => $this->plan()->id, 'expired_at' => $expires, 'device_limit' => 3]);
        $gift = $this->gift(GiftCardTemplate::TYPE_GENERAL, ['expire_days' => 5, 'device_limit' => 2])->setUser($user);
        $gift->redeem();
        $this->assertSame($expires + 5 * 86400, $user->fresh()->expired_at);
        $this->assertSame(5, $user->fresh()->device_limit);
    }

    public function test_an_inapplicable_mystery_reward_is_rejected_before_the_draw(): void
    {
        $gift = $this->gift(GiftCardTemplate::TYPE_MYSTERY, ['random_rewards' => [
            ['weight' => 1, 'balance' => 100], ['weight' => 1, 'expire_days' => 5],
        ]])->setUser($this->user());
        $this->assertFalse($gift->checkUserEligibility()['can_redeem']);
        $this->assertRejectedWithoutUsage($gift);
        $this->assertNull($gift->getCode()->fresh()->actual_rewards);
    }

    public function test_an_empty_mystery_pool_has_a_readable_error_and_keeps_the_code(): void
    {
        $gift = $this->gift(GiftCardTemplate::TYPE_MYSTERY, ['random_rewards' => []]);
        $this->assertRejectedWithoutUsage($gift->setUser($this->user()));
        $empty = $this->gift(GiftCardTemplate::TYPE_MYSTERY, ['random_rewards' => [['weight' => 1, 'balance' => 0]]]);
        $this->assertRejectedWithoutUsage($empty->setUser($this->user()));
        $invalid = $this->gift(GiftCardTemplate::TYPE_GENERAL, ['balance' => 0]);
        $this->assertRejectedWithoutUsage($invalid->setUser($this->user()));
    }

    public function test_preview_does_not_promise_a_mystery_prize_before_the_draw(): void
    {
        $gift = $this->gift(GiftCardTemplate::TYPE_MYSTERY, ['random_rewards' => [['weight' => 1, 'balance' => 123]]]);
        $user = $this->user();
        $preview = $gift->setUser($user)->previewRewards();
        $this->assertArrayNotHasKey('balance', $preview);
        $this->assertCount(1, $preview['random_rewards']);
        $gift->redeem();
        $this->assertSame(123, $user->fresh()->balance);
        $this->assertSame(1, $gift->getCode()->fresh()->usage_count);
    }

    private function assertRejectedWithoutUsage(GiftCardService $gift): void
    {
        try {
            $gift->redeem();
        } catch (ApiException $error) {
            $this->assertNotSame('', $error->getMessage());
            $this->assertSame(0, $gift->getCode()->fresh()->usage_count);
            $this->assertSame(0, $gift->getCode()->usages()->count());
            return;
        }
        $this->fail('Unfulfilled gift card must remain available.');
    }
}
