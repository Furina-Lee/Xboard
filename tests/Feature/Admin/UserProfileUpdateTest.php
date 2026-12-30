<?php

namespace Tests\Feature\Admin;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class UserProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    private string $url;
    private User $user;
    private User $parent;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->url = dirname(route('admin-theme.index', [], false)) . '/user';
        $this->actingAs($this->member('admin', ['is_admin' => 1]), 'sanctum');
        $this->parent = $this->member('parent');
        $this->user = $this->member('buyer', ['invite_user_id' => $this->parent->id]);
    }

    private function member(string $name, array $values = []): User
    {
        return User::create($values + [
            'email' => "$name@example.test", 'uuid' => $name, 'token' => $name, 'password' => 'test',
        ]);
    }

    public function test_editing_one_field_keeps_the_inviter_and_only_explicit_null_detaches(): void
    {
        $id = $this->user->id;
        $this->postJson($this->url . '/update', ['id' => $id, 'device_limit' => 5])->assertOk();
        $this->assertSame($this->parent->id, (int) $this->user->refresh()->invite_user_id);
        $this->assertSame(5, (int) $this->user->device_limit);
        $new = $this->member('other');
        $this->postJson($this->url . '/update', ['id' => $id, 'invite_user_email' => 'OTHER@EXAMPLE.TEST'])->assertOk();
        $this->assertSame($new->id, (int) $this->user->refresh()->invite_user_id);
        $this->postJson($this->url . '/update', ['id' => $id, 'invite_user_email' => null])->assertOk();
        $this->assertNull($this->user->refresh()->invite_user_id);
    }

    public function test_nonexistent_or_circular_inviter_does_not_change_the_profile(): void
    {
        $id = $this->user->id;
        $child = $this->member('child', ['invite_user_id' => $id]);
        $grandchild = $this->member('grandchild', ['invite_user_id' => $child->id]);
        foreach (['missing@example.test', $this->user->email, $grandchild->email] as $email) {
            $this->postJson($this->url . '/update', [
                'id' => $id, 'invite_user_email' => $email, 'balance' => 500,
            ])->assertUnprocessable();
        }
        $this->postJson($this->url . '/setInviteUser', ['id' => $id, 'invite_user_id' => $grandchild->id])->assertUnprocessable();
        $this->assertSame($this->parent->id, (int) $this->user->refresh()->invite_user_id);
        $this->assertSame(0, (int) $this->user->balance);
        $this->getJson($this->url . '/getUserInfoById?id=999999')->assertBadRequest();
    }

    public function test_account_and_commission_balances_are_exact_whole_cents(): void
    {
        $id = $this->user->id;
        $this->postJson($this->url . '/update', ['id' => $id, 'balance' => 0.29, 'commission_balance' => '1.15'])->assertOk();
        foreach (['balance' => '0.005', 'commission_balance' => '21474836.48', 'discount' => 10.5, 'device_limit' => -1, 'u' => -2] as $k => $v) {
            $this->postJson($this->url . '/update', ['id' => $id, $k => $v])->assertUnprocessable();
        }
        $this->assertDatabaseHas('v2_user', ['id' => $id, 'balance' => 29, 'commission_balance' => 115]);
    }

    public function test_detaching_a_plan_removes_its_group_without_changing_unrelated_fields(): void
    {
        $plan = Plan::create([
            'name' => 'Example', 'group_id' => 12, 'transfer_enable' => 20,
            'prices' => [Plan::PERIOD_MONTHLY => 10], 'show' => 1, 'renew' => 1, 'sell' => 1,
        ]);
        $id = $this->user->id;
        $this->postJson($this->url . '/update', ['id' => $id, 'plan_id' => $plan->id])->assertOk();
        $this->assertSame(12, (int) $this->user->refresh()->group_id);
        $this->postJson($this->url . '/update', ['id' => $id, 'plan_id' => null])->assertOk();
        $this->assertNull($this->user->refresh()->plan_id);
        $this->assertNull($this->user->group_id);
        $this->assertSame($this->parent->id, (int) $this->user->invite_user_id);
    }
}
