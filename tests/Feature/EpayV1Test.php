<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Http\Controllers\V1\Guest\PaymentController;
use App\Http\Controllers\V2\Admin\PaymentController as AdminPaymentController;
use App\Jobs\OrderHandleJob;
use App\Jobs\RecheckEpayPayment;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Services\PaymentService;
use App\Services\Plugin\HookManager;
use App\Services\Plugin\PluginManager;
use App\Support\SecretFields;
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

    private function checkout(string $method = 'EPay'): array
    {
        return (new PaymentService($method, $this->payment->id))->pay([
            'trade_no' => $this->order->trade_no,
            'total_amount' => 1005,
            'user_id' => 1,
            'stripe_token' => null,
        ]);
    }

    public function test_default_form_and_submit_still_work_without_type(): void
    {
        $service = new PaymentService('EPay', $this->payment->id);
        $this->assertSame('submit', $service->form()['interface']['value']);
        $result = $this->checkout();
        $this->assertSame(1, $result['type']);
        $this->assertStringStartsWith('https://gateway.invalid/shop/submit.php?', $result['data']);
        $this->assertEmpty($this->history);
    }

    public function test_legacy_json_config_survives_a_masked_admin_edit(): void
    {
        admin_setting(['app_url' => 'https://panel.test']);
        $original = $this->payment->config;
        $this->payment->update(['config' => json_encode($original, JSON_THROW_ON_ERROR)]);
        $this->assertSame($original, $this->payment->refresh()->configuration());
        $this->assertSame(1, $this->checkout()['type']);
        $admin = app(AdminPaymentController::class);
        $config = $admin->fetch()->getData(true)['data'][0]['config'];
        $this->assertSame(SecretFields::MASK, $config['key']);
        $edit = [
            'id' => $this->payment->id, 'name' => 'Updated', 'payment' => 'EPay', 'config' => $config,
        ];
        $this->assertSame(200, $admin->save(Request::create('/', 'POST', $edit))->getStatusCode());
        $this->assertSame($original['key'], $this->payment->refresh()->config['key']);

        Payment::updating(static fn () => false);
        $edit['name'] = 'Cancelled';
        $this->assertSame(500, $admin->save(Request::create('/', 'POST', $edit))->getStatusCode());
        $this->assertSame('Updated', $this->payment->refresh()->name);
        $this->assertEmpty($this->history);
    }

    public function test_invalid_stored_config_does_not_break_the_admin_list_or_start_checkout(): void
    {
        $this->payment->update(['config' => 'malformed']);
        $this->assertNull($this->payment->refresh()->configuration());
        $this->assertSame([], app(AdminPaymentController::class)->fetch()->getData(true)['data'][0]['config']);
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('invalid payment config');
        $this->checkout();
    }

    public function test_fee_inputs_match_storage_precision_and_checkout_rounds_once(): void
    {
        admin_setting(['app_url' => 'https://panel.test']);
        $buyer = User::create([
            'email' => 'fee@example.test', 'password' => 'test', 'uuid' => str_repeat('b', 36),
            'token' => str_repeat('a', 32), 'is_admin' => true,
        ]);
        $this->actingAs($buyer, 'sanctum');
        $url = dirname(route('admin-theme.index', [], false)) . '/payment/save';
        $base = ['id' => $this->payment->id, 'name' => 'Fee test', 'payment' => 'EPay', 'config' => $this->payment->config];
        foreach ([
            ['handling_fee_fixed' => -1], ['handling_fee_fixed' => 2147483648],
            ['handling_fee_percent' => 1.005], ['handling_fee_percent' => 100.01],
        ] as $invalid) {
            $this->postJson($url, $base + $invalid)->assertUnprocessable();
        }
        $this->assertNull($this->payment->refresh()->handling_fee_fixed);
        $this->postJson($url, $base + ['handling_fee_fixed' => 29, 'handling_fee_percent' => '1.50'])->assertOk();
        $this->order->update(['user_id' => $buyer->id, 'total_amount' => 2900]);
        $result = $this->postJson('/api/v1/user/order/checkout', [
            'trade_no' => $this->order->trade_no, 'method' => $this->payment->id,
        ])->assertOk()->assertJsonPath('type', 1);
        parse_str(parse_url($result->json('data'), PHP_URL_QUERY), $fields);
        $this->assertSame(73, (int) $this->order->refresh()->handling_amount);
        $this->assertSame('29.73', $fields['money']);
        $this->assertEmpty($this->history);
    }

    public function test_admin_and_checkout_use_the_same_notification_path_with_a_trailing_slash(): void
    {
        $path = '/api/v1/guest/payment/notify/EPay/' . $this->payment->uuid;
        foreach (['https://notify.invalid:8043/', 'https://notify.invalid/hooks///', null] as $address) {
            $this->payment->update(['notify_domain' => $address]);
            $expected = $address ? rtrim($address, '/') . $path : url($path);
            parse_str(parse_url($this->checkout()['data'], PHP_URL_QUERY), $fields);
            $this->assertSame($expected, $fields['notify_url']);
            $list = app(AdminPaymentController::class)->fetch()->getData(true)['data'];
            $this->assertSame($expected, $list[0]['notify_url']);
        }
        $this->assertEmpty($this->history);
    }

    public function test_mapi_checkout_uses_server_request_and_requires_independent_confirmation(): void
    {
        $this->payment->update(['config' => [
            'interface' => 'mapi', 'type' => 'wxpay', 'url' => 'https://gateway.invalid/shop/mapi.php',
        ] + $this->payment->config]);
        request()->server->set('REMOTE_ADDR', '192.0.2.11');
        request()->headers->set('User-Agent', 'Mobile Safari');
        $this->respond(['qrcode' => 'weixin://wxpay/test']);
        $this->assertSame(['type' => 0, 'data' => 'weixin://wxpay/test'], $this->checkout());
        $this->assertSame(Order::STATUS_PENDING, $this->order->refresh()->status);
        $request = $this->history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://gateway.invalid/shop/mapi.php', (string) $request->getUri());
        parse_str((string) $request->getBody(), $fields);
        $this->assertSame('192.0.2.11', $fields['clientip']);
        $this->assertSame('mobile', $fields['device']);
        $this->assertSame('wxpay', $fields['type']);
        $this->assertSame('10.05', $fields['money']);
        $this->assertSame('local-order', $fields['out_trade_no']);
        $this->assertStringEndsWith('/notify/EPay/' . $this->payment->uuid, $fields['notify_url']);
        $this->assertArrayNotHasKey('key', $fields);
        $sign = $fields['sign'];
        unset($fields['sign'], $fields['sign_type']);
        ksort($fields);
        $this->assertSame(md5(urldecode(http_build_query($fields)) . 'fixture-only'), $sign);
        $this->respond(['status' => 0]);
        $this->assertNotSame('success', $this->notify());
        $this->assertSame('/shop/api.php', $this->history[1]['request']->getUri()->getPath());
        $this->assertSame(Order::STATUS_PENDING, $this->order->refresh()->status);
    }

    public static function mapiResponses(): array
    {
        return [
            [['code' => '1', 'payurl' => 'https://gateway.invalid/pay'], 'https://gateway.invalid/pay'],
            [['code' => 1, 'urlscheme' => 'weixin://dl/test'], 'weixin://dl/test'],
            [['code' => 0, 'qrcode' => 'unused'], null],
            [['code' => 1, 'qrcode' => ''], null],
            [['code' => 1, 'payurl' => 'http://gateway.invalid/pay'], null],
            [['code' => 1, 'urlscheme' => 'unknown://invalid'], null],
        ];
    }

    #[DataProvider('mapiResponses')]
    public function test_mapi_response_handling(array $data, ?string $expected): void
    {
        request()->server->set('REMOTE_ADDR', '192.0.2.50');
        $this->payment->update(['config' => ['interface' => 'mapi', 'type' => 'alipay'] + $this->payment->config]);
        $this->respond($data);
        if ($expected === null) {
            $this->expectException(ApiException::class);
        }
        $this->assertSame(['type' => 1, 'data' => $expected], $this->checkout());
    }

    public function test_mapi_requires_channel_before_checkout(): void
    {
        $this->payment->update(['config' => ['interface' => 'mapi'] + $this->payment->config]);
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('mapi 支付需要配置支付类型。');
        $this->checkout();
    }

    public function test_saved_epays_mapi_config_still_shows_qr_with_only_core_enabled(): void
    {
        request()->server->set('REMOTE_ADDR', '192.0.2.50');
        $this->payment->update([
            'payment' => 'EPays',
            'config' => ['interface' => 'mapi', 'type' => 'alipay'] + $this->payment->config,
        ]);
        $form = (new PaymentService('EPays', $this->payment->id))->form();
        $this->assertSame('mapi', $form['interface']['value']);
        $this->assertSame('alipay', $form['type']['value']);
        $this->respond(['qrcode' => 'https://gateway.invalid/qr']);
        $this->assertSame(['type' => 0, 'data' => 'https://gateway.invalid/qr'], $this->checkout('EPays'));
        parse_str((string) $this->history[0]['request']->getBody(), $fields);
        $this->assertSame('pc', $fields['device']);
        $this->assertStringEndsWith('/notify/EPays/' . $this->payment->uuid, $fields['notify_url']);
        $this->assertSame(Order::STATUS_PENDING, $this->order->refresh()->status);
    }

    public static function enabledRegistrations(): array
    {
        return [[['epay']], [['epays']], [['epay', 'epays']]];
    }

    #[DataProvider('enabledRegistrations')]
    public function test_legacy_channel_uses_merged_plugin_and_keeps_its_callback_and_retries(array $codes): void
    {
        Bus::fake([OrderHandleJob::class, RecheckEpayPayment::class]);
        config(['queue.default' => 'redis']);
        $this->payment->update(['payment' => 'EPays']);
        $this->app->instance('hook.filters', []);
        $manager = new PluginManager();
        $this->app->instance(PluginManager::class, $manager);
        \App\Models\Plugin::query()->update(['is_enabled' => false]);
        foreach ($codes as $code) {
            \App\Models\Plugin::updateOrCreate(['code' => $code], [
                'version' => '1.0.0', 'name' => $code, 'type' => 'payment', 'is_enabled' => true,
            ]);
        }
        $this->assertContains('EPays', PaymentService::getAllPaymentMethodNames());
        $checkout = $this->checkout('EPays');
        parse_str(parse_url($checkout['data'], PHP_URL_QUERY), $fields);
        $this->assertStringEndsWith('/notify/EPays/' . $this->payment->uuid, $fields['notify_url']);
        $this->respond(['status' => 0]);
        $reply = (new PaymentController())->notify('EPays', $this->payment->uuid,
            Request::create('/', 'POST', $this->notification()));
        $this->assertNotSame('success', $reply);
        $this->assertSame(Order::STATUS_PENDING, $this->order->refresh()->status);
        // The retry runs in a different worker with no request-scoped registrations.
        HookManager::reset();
        $this->app->instance(PluginManager::class, new PluginManager());
        $this->respond();
        Bus::dispatched(RecheckEpayPayment::class)->sole()->handle();
        $this->assertSame(Order::STATUS_PROCESSING, $this->order->refresh()->status);
        Bus::assertDispatchedSync(OrderHandleJob::class, 1);
        $this->assertCount(2, $this->history);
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

    public function test_queued_v1_recheck_without_a_version_field_still_uses_the_v1_gateway(): void
    {
        Bus::fake([OrderHandleJob::class, RecheckEpayPayment::class]);
        config(['queue.default' => 'redis']);
        $this->respond(['status' => 0]);
        $this->assertFalse($this->plugin->notify($this->notification()));
        $job = Bus::dispatched(RecheckEpayPayment::class)->sole();
        $check = (new \ReflectionProperty($job, 'check'))->getValue($job);

        // Recreate a queued payload written before EpayVerification had a version property.
        $type = new \ReflectionClass($check);
        $legacy = $type->newInstanceWithoutConstructor();
        foreach ($type->getProperties() as $field) {
            if (!$field->isStatic() && $field->name !== 'v2') {
                $field->setValue($legacy, $field->getValue($check));
            }
        }
        $this->assertFalse($type->getProperty('v2')->isInitialized($legacy));
        $queued = unserialize(serialize(new RecheckEpayPayment($legacy, 1)));
        $this->respond();
        $queued->handle();
        $this->assertCount(2, $this->history);
        $this->assertSame('/shop/api.php', $this->history[1]['request']->getUri()->getPath());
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
