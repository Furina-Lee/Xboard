<?php

namespace Tests\Feature\Client;

use App\Exceptions\ApiException;
use App\Models\Knowledge;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Ticket;
use App\Models\User;
use App\Services\PlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\TransientToken;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UserThemeFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
    }

    private function member(?Plan $plan = null, ?int $expiry = null): User
    {
        $i = User::count() + 1;
        return User::create([
            'email' => "theme-{$i}@example.test", 'password' => 'test', 'uuid' => "theme-user-{$i}",
            'token' => "test-{$i}", 'plan_id' => $plan?->id, 'balance' => 125, 'banned' => false,
            'transfer_enable' => $plan ? 20 * 1024 ** 3 : 0, 'u' => 0, 'd' => 0, 'expired_at' => $expiry,
        ]);
    }

    private function plan(string $name, array $options = []): Plan
    {
        return Plan::create(array_merge([
            'name' => $name, 'transfer_enable' => 20, 'device_limit' => 3,
            'sort' => Plan::count() + 1, 'show' => true, 'sell' => true, 'renew' => true,
            'prices' => ['monthly' => 10.99, 'yearly' => 98.50, 'reset_traffic' => 0.99, 'onetime' => 8.99],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
        ], $options))->refresh();
    }

    public static function loginContexts(): iterable
    {
        yield 'device' => ['device', ['current']];
        yield 'browser session' => ['session', []];
        yield 'no associated token' => ['none', []];
    }

    #[DataProvider('loginContexts')]
    public function test_password_change_only_retains_a_current_persisted_device(string $context, array $remaining): void
    {
        $user = $this->member();
        $user->update(['password' => password_hash('old-password', PASSWORD_DEFAULT)]);
        $user->createToken('other');
        $device = $user->createToken('current')->accessToken;
        if ($context === 'device') {
            $user->withAccessToken($device);
        } elseif ($context === 'session') {
            $user->withAccessToken(new TransientToken());
        }

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/user/changePassword', [
            'old_password' => 'old-password', 'new_password' => 'new-password',
        ])->assertOk()->assertJsonPath('data', true);
        $this->assertTrue(password_verify('new-password', $user->refresh()->password));
        $this->assertSame($remaining, $user->tokens()->pluck('name')->all());
    }

    public function test_order_details_report_a_removed_plan(): void
    {
        $user = $this->member();
        $plan = $this->plan('Discontinued');
        $order = Order::create([
            'user_id' => $user->id, 'plan_id' => $plan->id, 'period' => Plan::PERIOD_MONTHLY,
            'type' => 1, 'trade_no' => 'removed-plan', 'status' => Order::STATUS_PENDING, 'total_amount' => 100,
        ]);
        $plan->delete();

        $this->actingAs($user, 'sanctum')->getJson("/api/v1/user/order/detail?trade_no=$order->trade_no")
            ->assertStatus(400)->assertJsonPath('message', __('Subscription plan does not exist'));
    }

    public function test_unsaved_plan_cannot_be_purchased(): void
    {
        $plan = new Plan(['name' => 'Draft', 'sell' => true, 'prices' => ['monthly' => 10]]);
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage(__('Subscription plan does not exist'));
        (new PlanService($plan))->validatePurchase($this->member(), Plan::PERIOD_MONTHLY);
    }

    public function test_catalogue_matches_individual_capacity_checks_and_returns_a_json_list(): void
    {
        $zero = $this->plan('Sold out', ['capacity_limit' => 0]);
        $full = $this->plan('Full', ['capacity_limit' => 1]);
        $available = $this->plan('Limited', ['capacity_limit' => 2]);
        $unlimited = $this->plan('Unlimited');
        $this->plan('Not listed', ['show' => false]);
        $this->plan('Not for new users', ['sell' => false]);
        $this->member($full);
        $this->member($available, time() - 60);
        $this->member($available, time() + 86400);
        $this->assertNull($unlimited->capacity_limit);
        $service = new PlanService($available);
        $this->assertFalse($service->hasCapacity($zero));
        $this->assertFalse($service->hasCapacity($full));
        $this->assertTrue($service->hasCapacity($available));
        $this->assertTrue($service->hasCapacity($unlimited));
        $guest = $this->getJson('/api/v1/guest/plan/fetch')->assertOk()->json('data');
        $this->assertTrue(array_is_list($guest));
        $this->assertSame(['Limited', 'Unlimited'], array_column($guest, 'name'));
        $this->actingAs($this->member(), 'sanctum');
        $this->getJson('/api/v1/user/plan/fetch')->assertOk()->assertJsonPath('data', $guest);
    }

    public function test_closing_new_sales_invalidates_an_open_checkout_but_does_not_block_renewal(): void
    {
        $plan = $this->plan('Available for renewal only');
        $user = $this->member();
        $this->actingAs($user, 'sanctum');
        $details = '/api/v1/user/plan/fetch?id=' . $plan->id;
        $request = ['plan_id' => $plan->id, 'period' => 'month_price'];
        $this->getJson($details)->assertOk();
        $this->postJson('/api/v1/user/order/preview', $request)->assertOk();
        $plan->update(['sell' => false]);
        $this->getJson($details)->assertStatus(400);
        $this->postJson('/api/v1/user/order/preview', $request)->assertStatus(400);
        $this->postJson('/api/v1/user/order/save', $request)->assertStatus(400);
        $this->assertSame(125, $user->fresh()->balance);
        $this->assertSame(0, Order::count());
        $this->actingAs($this->member($plan, time() + 86400), 'sanctum');
        $this->getJson($details)->assertOk();
        $this->postJson('/api/v1/user/order/preview', $request)->assertOk();
        $this->postJson('/api/v1/user/order/save', $request)->assertOk();
    }

    public function test_catalogue_subscription_and_preview_agree_on_whole_cents(): void
    {
        $plan = $this->plan('Cent pricing', ['prices' => ['monthly' => '0.29', 'yearly' => 19.99, 'reset_traffic' => 0]]);
        $this->getJson('/api/v1/guest/plan/fetch')->assertOk()
            ->assertJsonPath('data.0.month_price', 29)->assertJsonPath('data.0.year_price', 1999)
            ->assertJsonPath('data.0.reset_price', 0)->assertJsonPath('data.0.quarter_price', null);
        $this->actingAs($this->member($plan, time() + 86400), 'sanctum');
        // The subscription embeds the raw plan (yuan), catalogue and order APIs use cents.
        $subscription = $this->getJson('/api/v1/user/getSubscribe')->assertOk();
        $this->assertSame(0.29, (float) $subscription->json('data.plan.prices.monthly'));
        $this->getJson('/api/v1/user/plan/fetch?id=' . $plan->id)->assertOk()
            ->assertJsonPath('data.month_price', 29);
        $this->postJson('/api/v1/user/order/preview', ['period' => 'month_price', 'plan_id' => $plan->id])
            ->assertOk()->assertJsonPath('data.original_amount', 29);
    }

    public function test_theme_reads_subscription_and_checks_out_a_cent_priced_plan_with_balance(): void
    {
        $plan = $this->plan('Standard');
        $user = $this->member($plan, time() + 86400 * 30);
        $this->actingAs($user, 'sanctum');
        $this->getJson('/api/v1/user/checkLogin')->assertOk()->assertJsonPath('data.is_login', true);
        $this->getJson('/api/v1/user/getSubscribe')->assertOk()
            ->assertJsonPath('data.plan_id', $plan->id)
            ->assertJsonPath('data.transfer_enable', 20 * 1024 ** 3)
            ->assertJsonMissingPath('data.allow_new_period');
        $this->getJson('/api/v1/user/plan/fetch?id=' . $plan->id)->assertOk()
            ->assertJsonPath('data.month_price', 1099)->assertJsonPath('data.reset_price', 99);
        $request = ['period' => 'month_price', 'plan_id' => $plan->id];
        $this->postJson('/api/v1/user/order/preview', $request)->assertOk()
            ->assertJsonPath('data.original_amount', 1099)
            ->assertJsonPath('data.balance_amount', 125)->assertJsonPath('data.payable_amount', 974);
        $this->assertSame(0, Order::count());
        $trade = $this->postJson('/api/v1/user/order/save', $request + ['expected_amount' => 974])->assertOk()->json('data');
        $this->assertNotEmpty($trade);
        $this->getJson('/api/v1/user/order/detail?trade_no=' . $trade)->assertOk()
            ->assertJsonPath('data.plan.name', 'Standard')->assertJsonPath('data.period', 'month_price')
            ->assertJsonPath('data.total_amount', 974);
        $this->assertSame(1, Order::count());
        $this->postJson('/api/v1/user/order/cancel', ['trade_no' => $trade])->assertOk();
        $this->assertSame(125, $user->fresh()->balance);
    }

    public function test_knowledge_uses_current_language_and_accepts_a_numeric_search_term(): void
    {
        $this->actingAs($this->member(), 'sanctum');
        foreach (['Start', 'Step 0', 'Other language'] as $sort => $title) {
            Knowledge::create([
                'language' => $sort === 2 ? 'en-US' : 'zh-CN', 'category' => 'Manual', 'title' => $title,
                'body' => 'Document', 'show' => true, 'sort' => $sort,
            ]);
        }
        $url = '/api/v1/user/knowledge/fetch';
        $this->getJson($url . '?language=zh-CN&keyword=0')->assertOk()->assertJsonCount(1, 'data.Manual')
            ->assertJsonPath('data.Manual.0.title', 'Step 0');
        $this->getJson($url, ['Content-Language' => 'en-US'])->assertOk()->assertJsonCount(1, 'data.Manual')
            ->assertJsonPath('data.Manual.0.title', 'Other language');
        $this->getJson($url . '?language=zh-CN', ['Content-Language' => 'en-US'])
            ->assertOk()->assertJsonCount(2, 'data.Manual');
    }

    public function test_category_list_matches_published_articles_in_the_selected_language(): void
    {
        $this->actingAs($this->member(), 'sanctum');
        foreach (['Other', 'Guide', 'Guide', 'Notice', 'Hidden'] as $sort => $category) {
            Knowledge::create([
                'language' => $sort === 0 ? 'en-US' : 'zh-CN', 'category' => $category, 'title' => "Test $sort",
                'body' => 'Document', 'show' => $category !== 'Hidden', 'sort' => $sort,
            ]);
        }
        $url = '/api/v1/user/knowledge/getCategory';
        $this->getJson($url, ['Content-Language' => 'en-US'])->assertOk()->assertJsonPath('data', ['Other']);
        $this->getJson("$url?language=zh-CN")->assertOk()->assertJsonPath('data', ['Guide', 'Notice']);
        $this->getJson("$url?language=ko-KR")->assertOk()->assertJsonPath('data', []);
    }

    public function test_knowledge_placeholders_and_unpublished_article_response(): void
    {
        admin_setting(['app_name' => 'Test Panel']);
        $article = Knowledge::create([
            'language' => 'zh-CN', 'category' => 'Manual', 'title' => 'Client', 'sort' => 1,
            'body' => "{{siteName}}\n<!--access start-->Install\nClient<!--access end-->\nEnd", 'show' => true,
        ]);
        $url = '/api/v1/user/knowledge/fetch?id=' . $article->id;
        $this->actingAs($this->member(), 'sanctum');
        $response = $this->getJson($url)->assertOk();
        $this->assertStringStartsWith("Test Panel\n", $response->json('data.body'));
        $this->assertStringNotContainsString('Install', $response->json('data.body'));
        $this->assertStringEndsWith("\nEnd", $response->json('data.body'));
        $this->actingAs($this->member($this->plan('Paid'), time() + 60), 'sanctum');
        $this->assertStringContainsString("Install\nClient", $this->getJson($url)->assertOk()->json('data.body'));
        $article->update(['show' => false]);
        $this->getJson($url)->assertNotFound()->assertJsonPath('status', 'fail');
    }

    public function test_ticket_remains_readable_after_reply_and_close_and_handles_a_removed_ticket(): void
    {
        $this->actingAs($this->member(), 'sanctum');
        $this->postJson('/api/v1/user/ticket/save', ['subject' => 'Support', 'level' => 1, 'message' => 'First'])->assertOk();
        $id = Ticket::firstOrFail()->id;
        $url = '/api/v1/user/ticket/fetch?id=' . $id;
        $this->getJson($url)->assertOk()->assertJsonPath('data.message.0.message', 'First')
            ->assertJsonPath('data.message.0.is_me', true);
        $this->postJson('/api/v1/user/ticket/reply', ['id' => $id, 'message' => 'Second'])->assertOk();
        $this->postJson('/api/v1/user/ticket/close', ['id' => $id])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data.message')->assertJsonPath('data.status', 1);
        Ticket::whereKey($id)->delete();
        $this->getJson($url)->assertStatus(400)->assertJsonPath('status', 'fail');
    }
}
