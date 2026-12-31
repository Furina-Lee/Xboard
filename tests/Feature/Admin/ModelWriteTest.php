<?php

namespace Tests\Feature\Admin;

use App\Jobs\NodeGroupSyncJob;
use App\Models\Coupon;
use App\Models\InviteCode;
use App\Models\Knowledge;
use App\Models\Notice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\ServerGroup;
use App\Models\ServerRoute;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ModelWriteTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        admin_setting(['app_url' => 'https://panel.example.test']);
        $this->actingAs(User::create([
            'email' => 'admin@example.test', 'uuid' => 'write-test', 'token' => 'write-test',
            'password' => 'test', 'is_admin' => true,
        ]), 'sanctum');
        $this->base = dirname(route('admin-theme.index', [], false));
    }

    public static function forms(): iterable
    {
        yield 'coupon' => [Coupon::class, 'coupon/generate', [
            'name' => 'Trial', 'type' => 1, 'value' => 10, 'started_at' => 1000, 'ended_at' => 2000,
        ]];
        yield 'knowledge' => [Knowledge::class, 'knowledge/save', [
            'category' => 'FAQ', 'language' => 'zh-CN', 'title' => 'Article', 'body' => 'Body',
        ]];
        yield 'notice' => [Notice::class, 'notice/save', ['title' => 'News', 'content' => 'Message']];
        yield 'plan' => [Plan::class, 'plan/save', [
            'name' => 'Monthly', 'transfer_enable' => 1, 'prices' => ['monthly' => 1],
        ]];
        yield 'payment' => [Payment::class, 'payment/save', [
            'name' => 'Test', 'payment' => 'EPay',
            'config' => ['url' => 'https://gateway.example.test', 'pid' => '1', 'key' => 'fixture-only'],
        ]];
        yield 'server group' => [ServerGroup::class, 'server/group/save', ['name' => 'Group']];
        yield 'server route' => [ServerRoute::class, 'server/route/save', [
            'remarks' => 'Rule', 'match' => ['example.test'], 'action' => 'direct',
        ]];
    }

    #[DataProvider('forms')]
    public function test_cancelled_creation_is_not_reported_as_success(string $model, string $path, array $payload): void
    {
        $count = $model::count();
        $url = "$this->base/$path";
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('data', true);
        $this->assertSame($count + 1, $model::count());

        $model::creating(static fn () => false);
        $this->postJson($url, $payload)->assertStatus(500)->assertJsonPath('status', 'fail');
        $this->assertSame($count + 1, $model::count());
    }

    public function test_cancelled_plan_update_rolls_back_subscriber_limits_and_sync(): void
    {
        Bus::fake([NodeGroupSyncJob::class]);
        $plan = Plan::create(['name' => 'Original', 'group_id' => 3, 'transfer_enable' => 20, 'prices' => ['monthly' => 10]]);
        $user = User::create([
            'email' => 'member@example.test', 'uuid' => 'member', 'token' => 'member', 'password' => 'test',
            'plan_id' => $plan->id, 'group_id' => 3, 'transfer_enable' => 20 * 1073741824,
        ]);
        Plan::updating(static fn () => false);
        $this->postJson("$this->base/plan/save", [
            'id' => $plan->id, 'name' => 'Changed', 'force_update' => true, 'group_id' => 8,
            'transfer_enable' => 5, 'prices' => ['monthly' => 10],
        ])->assertStatus(500)->assertJsonPath('status', 'fail');

        $this->assertSame('Original', $plan->refresh()->name);
        $this->assertSame(3, $user->refresh()->group_id);
        $this->assertSame(20 * 1073741824, $user->transfer_enable);
        Bus::assertNotDispatched(NodeGroupSyncJob::class);
    }

    private function member(): User
    {
        return User::create([
            'email' => 'member@example.test', 'uuid' => 'member', 'token' => 'member', 'password' => 'test',
            'banned' => false, 'remind_expire' => 0,
        ]);
    }

    public function test_cancelled_ban_keeps_the_device_session_and_account(): void
    {
        $user = $this->member();
        $user->createToken('phone');
        User::updating(static fn () => false);
        $this->postJson("$this->base/user/update", ['id' => $user->id, 'banned' => 1])
            ->assertStatus(500)->assertJsonPath('status', 'fail');
        $this->assertFalse((bool) $user->refresh()->banned);
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_cancelled_account_deletion_rolls_back_orders_invites_and_tickets(): void
    {
        $user = $this->member();
        $invite = new InviteCode();
        $invite->code = 'fixture';
        $user->codes()->save($invite);
        $user->orders()->create([
            'plan_id' => 1, 'period' => Plan::PERIOD_MONTHLY, 'type' => 1, 'trade_no' => 'deletion-test',
            'status' => Order::STATUS_PENDING, 'total_amount' => 100,
        ]);
        $user->tickets()->create(['subject' => 'Active', 'level' => 1]);
        User::deleting(static fn () => false);
        $this->postJson("$this->base/user/destroy", ['id' => $user->id])
            ->assertStatus(500)->assertJsonPath('status', 'fail');
        $this->assertNotNull($user->fresh());
        $this->assertSame(1, $user->orders()->count());
        $this->assertSame(1, $user->codes()->count());
        $this->assertSame(1, $user->tickets()->count());
    }

    public function test_cancelled_inviter_secret_and_reminder_edits_report_failure(): void
    {
        $member = $this->member();
        $originalToken = $member->refresh()->token;
        $admin = auth('sanctum')->id();
        User::updating(static fn () => false);
        $this->postJson("$this->base/user/setInviteUser", ['id' => $member->id, 'invite_user_id' => $admin])
            ->assertStatus(500)->assertJsonPath('status', 'fail');
        $this->postJson("$this->base/user/resetSecret", ['id' => $member->id])
            ->assertStatus(500)->assertJsonPath('status', 'fail');
        $this->actingAs($member, 'sanctum')->postJson('/api/v1/user/update', ['remind_expire' => 1])
            ->assertStatus(400)->assertJsonPath('status', 'fail');
        $this->assertNull($member->refresh()->invite_user_id);
        $this->assertSame($originalToken, $member->token);
        $this->assertFalse((bool) $member->remind_expire);
    }

    public function test_cancelled_invite_and_ticket_close_report_failure(): void
    {
        $member = $this->member();
        $ticket = $member->tickets()->create(['subject' => 'Active', 'level' => 1, 'status' => Ticket::STATUS_OPENING]);
        Ticket::updating(static fn () => false);
        $this->postJson("$this->base/ticket/close", ['id' => $ticket->id])->assertStatus(500)->assertJsonPath('status', 'fail');
        $this->assertSame(Ticket::STATUS_OPENING, $ticket->refresh()->status);

        InviteCode::creating(static fn () => false);
        $this->actingAs($member, 'sanctum')->getJson('/api/v1/user/invite/save')
            ->assertStatus(500)->assertJsonPath('status', 'fail');
        $this->assertSame(0, $member->codes()->count());
    }

    public function test_an_id_alone_or_a_removed_field_is_not_a_valid_user_or_plan_change(): void
    {
        $member = $this->member();
        $plan = Plan::create(['name' => 'Monthly', 'transfer_enable' => 1, 'show' => true, 'prices' => ['monthly' => 1]]);
        $this->postJson("$this->base/user/update", ['id' => $member->id, 'legacy' => 123])->assertUnprocessable();
        $this->postJson("$this->base/plan/update", ['id' => $plan->id])->assertUnprocessable();
        $this->postJson("$this->base/plan/update", ['id' => $plan->id, 'show' => true])->assertOk();
    }

    public function test_cancelled_plan_and_payment_changes_keep_the_original_state(): void
    {
        $plan = Plan::create(['name' => 'Monthly', 'transfer_enable' => 1, 'show' => true, 'prices' => ['monthly' => 1]]);
        $payment = Payment::create(['name' => 'Test', 'uuid' => 'pay-test', 'payment' => 'EPay', 'config' => []]);
        Plan::updating(static fn () => false);
        Plan::deleting(static fn () => false);
        Payment::deleting(static fn () => false);
        foreach ([
            'plan/update' => ['id' => $plan->id, 'show' => false],
            'plan/drop' => ['id' => $plan->id],
            'payment/drop' => ['id' => $payment->id],
        ] as $path => $payload) {
            $this->postJson("$this->base/$path", $payload)->assertStatus(500)->assertJsonPath('status', 'fail');
        }
        $this->assertTrue((bool) $plan->refresh()->show);
        $this->assertNotNull($payment->fresh());
    }
}
