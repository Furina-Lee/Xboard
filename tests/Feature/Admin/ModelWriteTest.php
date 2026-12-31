<?php

namespace Tests\Feature\Admin;

use App\Jobs\NodeGroupSyncJob;
use App\Models\Coupon;
use App\Models\Knowledge;
use App\Models\Notice;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ModelWriteTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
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
}
