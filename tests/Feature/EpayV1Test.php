<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Http\Controllers\V1\Guest\PaymentController;
use App\Jobs\OrderHandleJob;
use App\Jobs\RecheckEpayPayment;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Services\PaymentService;
use App\Services\Plugin\HookManager;
use App\Services\Plugin\PluginManager;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\DataProvider;
use Plugin\Epay\Plugin;
use Tests\TestCase;

class EpayV1Test extends TestCase
{
    use RefreshDatabase;

    private Order $order;
    private Payment $payment;
    private Plugin $plugin;
    private MockHandler $gateway;
    private array $history = [];
    private array $paid = [
        'code' => 1, 'status' => '1', 'pid' => 1001,
        'out_trade_no' => 'local-order', 'trade_no' => 'gateway-order', 'money' => '10.05',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        require_once base_path('plugins-core/Epay/Plugin.php');
        $this->payment = Payment::create([
            'name' => 'Test', 'uuid' => str_repeat('a', 32), 'payment' => 'EPay', 'enable' => true,
            'config' => ['url' => 'https://gateway.invalid/shop/', 'pid' => '1001', 'key' => 'fixture-only'],
        ]);
        $this->order = Order::create([
            'user_id' => 1, 'plan_id' => 1, 'period' => Plan::PERIOD_MONTHLY, 'type' => 1,
            'trade_no' => 'local-order', 'payment_id' => $this->payment->id, 'status' => Order::STATUS_PENDING,
            'total_amount' => 1000, 'handling_amount' => 5, 'balance_amount' => 400,
        ]);
        $this->plugin = new Plugin('epay');
        $this->plugin->setConfig($this->payment->config + ['id' => $this->payment->id]);
        $this->plugin->boot();
        $manager = $this->createMock(PluginManager::class);
        $manager->method('getEnabledPaymentPlugins')->willReturn([$this->plugin]);
        $this->app->instance(PluginManager::class, $manager);
        $this->gateway = new MockHandler();
        $stack = HandlerStack::create($this->gateway);
        $stack->push(Middleware::history($this->history));
        $this->app->instance(Client::class, new Client(['handler' => $stack]));
    }

    private function notification(array $fields = []): array
    {
        $fields += [
            'money' => '10.05', 'out_trade_no' => 'local-order', 'pid' => '1001',
            'trade_no' => 'gateway-order', 'trade_status' => 'TRADE_SUCCESS',
        ];
        ksort($fields);
        $fields['sign'] = md5(urldecode(http_build_query($fields)) . 'fixture-only');
        return $fields;
    }

    private function notify(): mixed
    {
        return (new PaymentController())->notify('EPay', $this->payment->uuid,
            Request::create('/', 'POST', $this->notification()));
    }

    private function respond(array $fields = []): void
    {
        $this->gateway->append(new Response(200, [], json_encode($fields + $this->paid)));
    }

    public function test_submit_confirmation_with_fee_and_duplicate_notification(): void
    {
        Bus::fake([OrderHandleJob::class, RecheckEpayPayment::class]);
        $checkout = $this->plugin->pay([
            'notify_url' => 'https://panel.invalid/notify', 'return_url' => 'https://panel.invalid/order',
            'trade_no' => 'local-order', 'total_amount' => 1005,
        ]);
        $this->assertStringStartsWith('https://gateway.invalid/shop/submit.php?', $checkout['data']);
        $this->assertStringNotContainsString('fixture-only', $checkout['data']);
        $success = 0;
        HookManager::register('payment.notify.success', function () use (&$success) { ++$success; });
        $this->respond();
        $this->assertSame('success', $this->notify());
        $this->assertSame('success', $this->notify());
        $this->assertSame(1, $success);
        $this->assertSame(Order::STATUS_PROCESSING, $this->order->refresh()->status);
        $this->assertSame('gateway-order', $this->order->callback_no);
        Bus::assertDispatchedSync(OrderHandleJob::class, 1);
        $this->assertCount(1, $this->history);
        $uri = $this->history[0]['request']->getUri();
        $this->assertSame('/shop/api.php', $uri->getPath());
        parse_str($uri->getQuery(), $args);
        $this->assertSame(['act' => 'order', 'pid' => '1001', 'key' => 'fixture-only', 'out_trade_no' => 'local-order'], $args);
    }

    public static function invalidResults(): array
    {
        return [
            ['code', 0], ['status', 0], ['status', true], ['money', '10'], ['money', '10.051'],
            ['money', null], ['pid', 1002], ['trade_no', 'different'], ['out_trade_no', 'different'],
        ];
    }

    #[DataProvider('invalidResults')]
    public function test_only_confirmed_matching_orders_are_accepted(string $field, mixed $value): void
    {
        Bus::fake([OrderHandleJob::class, RecheckEpayPayment::class]);
        $this->respond([$field => $value]);
        $this->assertFalse($this->plugin->notify($this->notification()));
        $this->assertSame(Order::STATUS_PENDING, $this->order->refresh()->status);
        $this->assertCount(1, $this->history);
        Bus::assertNotDispatched(OrderHandleJob::class);
    }

    public function test_reject_before_network_and_recheck_after_gateway_io(): void
    {
        Bus::fake([OrderHandleJob::class, RecheckEpayPayment::class]);
        $this->assertFalse($this->plugin->notify(['sign' => 'invalid'] + $this->notification()));
        $this->assertFalse($this->plugin->notify($this->notification(['money' => '9.00'])));
        $this->assertFalse($this->plugin->notify($this->notification(['trade_status' => 'TRADE_FAILED'])));
        $this->assertEmpty($this->history);
        $this->respond();
        $verified = $this->plugin->notify($this->notification());
        $this->assertIsArray($verified);
        $this->order->update(['payment_id' => 77]);
        $this->assertFalse(PaymentService::completeNotification($verified));
        $this->assertSame(Order::STATUS_PENDING, $this->order->refresh()->status);
        Bus::assertNotDispatched(OrderHandleJob::class);
    }

    public function test_redirects_and_malformed_replies_do_not_settle(): void
    {
        $this->gateway->append(new Response(302, ['Location' => 'https://other.invalid/']), new Response(200, [], 'not-json'));
        $this->assertFalse($this->plugin->notify($this->notification()));
        $this->assertCount(1, $this->history);
        $this->assertFalse($this->plugin->notify($this->notification()));
        $this->assertCount(2, $this->history);
        $this->assertSame(Order::STATUS_PENDING, $this->order->refresh()->status);
    }

    public function test_retry_uses_new_query_without_persisting_credentials(): void
    {
        Bus::fake([OrderHandleJob::class, RecheckEpayPayment::class]);
        config(['queue.default' => 'redis']);
        $this->gateway->append(new \RuntimeException('simulated timeout'));
        $this->assertFalse($this->plugin->notify($this->notification()));
        $this->assertSame(Order::STATUS_PENDING, $this->order->refresh()->status);
        $job = Bus::dispatched(RecheckEpayPayment::class)->sole();
        $this->assertStringNotContainsString('fixture-only', serialize($job));
        $this->assertSame(15, $job->delay);
        $this->respond(['code' => '1', 'status' => 1, 'money' => 10.05]);
        $job->handle();
        $job->handle();
        $this->assertCount(2, $this->history);
        $this->assertSame(Order::STATUS_PROCESSING, $this->order->refresh()->status);
        Bus::assertDispatchedSync(OrderHandleJob::class, 1);
    }

    public function test_real_order_job_opens_subscription_once_and_only_after_remote_confirmation(): void
    {
        $user = User::create([
            'email' => 'epay-test@example.invalid', 'password' => 'test', 'uuid' => str_repeat('b', 36),
            'token' => str_repeat('a', 32), 'expired_at' => 0, 'transfer_enable' => 0,
        ]);
        $plan = Plan::create([
            'name' => 'Test', 'transfer_enable' => 100, 'prices' => [Plan::PERIOD_MONTHLY => 14],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY, 'show' => 1, 'renew' => 1,
        ]);
        $this->order->update(['user_id' => $user->id, 'plan_id' => $plan->id]);
        $this->respond(['status' => '0']);
        $this->assertNotSame('success', $this->notify());
        $this->assertNull($user->refresh()->plan_id);
        $this->respond();
        $this->assertSame('success', $this->notify());
        $this->assertSame(Order::STATUS_COMPLETED, $this->order->refresh()->status);
        $this->assertSame($plan->id, $user->refresh()->plan_id);
        $expiry = $user->expired_at;
        $this->assertGreaterThan(time(), $expiry);
        $this->assertSame('success', $this->notify());
        $this->assertSame($expiry, $user->refresh()->expired_at);
        $this->assertCount(2, $this->history);
    }

    public function test_retries_are_bounded_and_do_not_override_cancellation(): void
    {
        Bus::fake();
        config(['queue.default' => 'redis']);
        $this->respond(['status' => 0]);
        $this->assertFalse($this->plugin->notify($this->notification()));
        foreach ([15, 60, 180] as $index => $delay) {
            $job = Bus::dispatched(RecheckEpayPayment::class)->values()->get($index);
            $this->assertSame($delay, $job->delay);
            $this->respond(['status' => 0]);
            $job->handle();
        }
        Bus::assertDispatchedTimes(RecheckEpayPayment::class, 3);
        $this->order->update(['status' => Order::STATUS_CANCELLED]);
        $job->handle();
        $this->assertCount(4, $this->history);
        $this->assertSame(Order::STATUS_CANCELLED, $this->order->refresh()->status);
    }

    public function test_http_gateway_is_rejected_before_sending_credentials(): void
    {
        $this->plugin->setConfig(['url' => 'http://gateway.invalid', 'id' => $this->payment->id] + $this->payment->config);
        $this->expectException(ApiException::class);
        $this->plugin->notify($this->notification());
    }
}
