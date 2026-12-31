<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Http\Controllers\V1\Guest\PaymentController;
use App\Http\Controllers\V2\Admin\PaymentController as AdminPaymentController;
use App\Http\Middleware\RequestLog;
use App\Jobs\OrderHandleJob;
use App\Jobs\RecheckEpayPayment;
use App\Models\AdminAuditLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Services\EpayProtocol;
use App\Services\PaymentService;
use App\Services\Plugin\PluginManager;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\DataProvider;
use Plugin\Epay\Plugin;
use Tests\TestCase;

class EpayV2Test extends TestCase
{
    use RefreshDatabase;

    private static OpenSSLAsymmetricKey $merchant;
    private static OpenSSLAsymmetricKey $platform;
    private Payment $payment;
    private Order $order;
    private MockHandler $gateway;
    private array $history = [];
    private array $receipt = [
        'pid' => '1001', 'money' => '10.05', 'trade_no' => 'gateway-order', 'out_trade_no' => 'local-order',
    ];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$merchant = openssl_pkey_new(['private_key_bits' => 2048]);
        self::$platform = openssl_pkey_new(['private_key_bits' => 2048]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        require_once base_path('plugins-core/Epay/Plugin.php');
        openssl_pkey_export(self::$merchant, $pem);
        $this->payment = Payment::create([
            'name' => 'Test', 'uuid' => str_repeat('c', 32), 'payment' => 'EPay', 'enable' => true,
            'config' => [
                'url' => 'https://gateway.invalid/shop/api/pay/submit', 'pid' => '1001',
                'api_version' => 'v2', 'merchant_private_key' => $pem,
                'platform_public_key' => openssl_pkey_get_details(self::$platform)['key'],
            ],
        ]);
        $this->order = Order::create([
            'user_id' => 1, 'plan_id' => 1, 'period' => Plan::PERIOD_MONTHLY, 'type' => 1,
            'trade_no' => 'local-order', 'payment_id' => $this->payment->id, 'status' => Order::STATUS_PENDING,
            'total_amount' => 1000, 'handling_amount' => 5, 'balance_amount' => 400,
        ]);
        $plugin = new Plugin('epay');
        $plugin->boot();
        $manager = $this->createMock(PluginManager::class);
        $manager->method('getEnabledPaymentPlugins')->willReturn([$plugin]);
        $this->app->instance(PluginManager::class, $manager);
        $this->gateway = new MockHandler();
        $stack = HandlerStack::create($this->gateway);
        $stack->push(Middleware::history($this->history));
        $this->app->instance(Client::class, new Client(['handler' => $stack]));
        Bus::fake([OrderHandleJob::class, RecheckEpayPayment::class]);
    }

    private static function canonical(array $fields): string
    {
        unset($fields['sign'], $fields['sign_type']);
        $fields = array_filter($fields, static fn ($value) => $value !== null && $value !== '');
        ksort($fields);
        return urldecode(http_build_query($fields, '', '&', PHP_QUERY_RFC3986));
    }

    private function signed(array $fields): array
    {
        $fields += ['timestamp' => (string) time(), 'sign_type' => 'RSA'];
        openssl_sign(self::canonical($fields), $signature, self::$platform, OPENSSL_ALGO_SHA256);
        $fields['sign'] = base64_encode($signature);
        return $fields;
    }

    private function assertMerchantRequest(array $fields): void
    {
        $this->assertSame('RSA', $fields['sign_type']);
        $this->assertEqualsWithDelta(time(), (int) $fields['timestamp'], 10);
        $this->assertSame(1, openssl_verify(self::canonical($fields), base64_decode($fields['sign']),
            openssl_pkey_get_details(self::$merchant)['key'], OPENSSL_ALGO_SHA256));
        $this->assertArrayNotHasKey('key', $fields);
        $this->assertStringNotContainsString('PRIVATE KEY', json_encode($fields));
    }

    private function checkout(): array
    {
        return (new PaymentService($this->payment->payment, $this->payment->id))->pay([
            'trade_no' => 'local-order', 'total_amount' => 1005, 'user_id' => 1, 'stripe_token' => null,
        ]);
    }

    private function notice(array $overrides = []): array
    {
        return $this->signed($overrides + $this->receipt + [
            'trade_status' => 'TRADE_SUCCESS', 'buyer' => '商户测试+/=', 'param' => null, 'extension' => '0',
        ]);
    }

    private function notify(?array $notice = null): mixed
    {
        return (new PaymentController())->notify($this->payment->payment, $this->payment->uuid,
            Request::create('/', 'GET', $notice ?? $this->notice()));
    }

    private function respond(array $fields): void
    {
        $this->gateway->append(new Response(200, [], json_encode($fields)));
    }

    private function queryReply(array $overrides = []): array
    {
        return $this->signed($overrides + $this->receipt + ['code' => 0, 'status' => 1, 'refundmoney' => '']);
    }

    public function test_v2_checkout_query_and_duplicate_receipt_with_legacy_channel_name(): void
    {
        $this->payment->update(['payment' => 'EPays']);
        $checkout = $this->checkout();
        $this->assertSame(1, $checkout['type']);
        $this->assertStringStartsWith('https://gateway.invalid/shop/api/pay/submit?', $checkout['data']);
        parse_str(parse_url($checkout['data'], PHP_URL_QUERY), $fields);
        $this->assertMerchantRequest($fields);
        $this->assertSame('10.05', $fields['money']);
        $this->assertArrayNotHasKey('type', $fields);
        $this->assertStringEndsWith('/notify/EPays/' . $this->payment->uuid, $fields['notify_url']);
        $this->assertEmpty($this->history);
        $this->respond($this->queryReply());
        $this->assertSame('success', $this->notify());
        $this->assertSame('success', $this->notify());
        $this->assertCount(1, $this->history);
        $request = $this->history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://gateway.invalid/shop/api/pay/query', (string) $request->getUri());
        parse_str((string) $request->getBody(), $query);
        $this->assertMerchantRequest($query);
        $this->assertSame('local-order', $query['out_trade_no']);
        $this->assertSame('1001', $query['pid']);
        $this->assertSame(Order::STATUS_PROCESSING, $this->order->refresh()->status);
        Bus::assertDispatchedSync(OrderHandleJob::class, 1);
    }

    public function test_v2_checkout_and_signed_receipt_use_the_gross_with_a_fixed_fee(): void
    {
        $buyer = User::create([
            'email' => 'checkout@example.test', 'password' => 'test', 'uuid' => str_repeat('b', 36),
            'token' => str_repeat('a', 32),
        ]);
        $this->actingAs($buyer, 'sanctum');
        $this->order->update(['user_id' => $buyer->id, 'total_amount' => 2000]);
        $this->payment->update(['handling_fee_percent' => '5.00', 'handling_fee_fixed' => 30]);
        $result = $this->postJson('/api/v1/user/order/checkout', [
            'trade_no' => 'local-order', 'method' => $this->payment->id, 'expected_total' => 2137,
        ])->assertOk()->assertJsonPath('type', 1);
        parse_str(parse_url($result->json('data'), PHP_URL_QUERY), $fields);
        $this->assertMerchantRequest($fields);
        $this->assertSame('21.37', $fields['money']);
        $this->assertSame(137, $this->order->refresh()->handling_amount);
        $this->assertSame(2000, (int) $this->order->total_amount);
        $this->assertEmpty($this->history);
        $this->receipt['money'] = '21.37';
        $this->respond($this->queryReply());
        $this->assertSame('success', $this->notify());
        $this->assertSame(Order::STATUS_PROCESSING, $this->order->refresh()->status);
        Bus::assertDispatchedSync(OrderHandleJob::class, 1);
    }

    public static function createReplies(): array
    {
        return [
            ['qrcode', 'weixin://wxpay/test?a=1&b=2', 0],
            ['jump', 'https://gateway.invalid/go', 1],
            ['urlscheme', 'alipays://platformapi/startapp', 1],
            ['jump', 'http://gateway.invalid/go', null],
            ['html', '<p>unused</p>', null],
            ['qrcode', 'changed', null],
        ];
    }

    #[DataProvider('createReplies')]
    public function test_signed_web_checkout(string $type, string $info, ?int $expected): void
    {
        request()->server->set('REMOTE_ADDR', '192.0.2.3');
        $config = $this->payment->config;
        foreach (['merchant_private_key', 'platform_public_key'] as $field) {
            $config[$field] = preg_replace('/-----[^-]+-----|\s+/', '', $config[$field]);
        }
        $this->payment->update(['config' => $config + ['interface' => 'mapi', 'type' => 'wxpay']]);
        $data = $this->signed(['code' => 0, 'pay_type' => $type, 'pay_info' => $info, 'trade_no' => 'gw']);
        if ($info === 'changed') {
            $data['pay_info'] = 'invalid';
        }
        $this->respond($data);
        if ($expected === null) {
            $this->expectException(ApiException::class);
        }
        $this->assertSame(['type' => $expected, 'data' => $info], $this->checkout());
        $request = $this->history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://gateway.invalid/shop/api/pay/create', (string) $request->getUri());
        parse_str((string) $request->getBody(), $fields);
        $this->assertMerchantRequest($fields);
        $this->assertSame('web', $fields['method']);
        $this->assertSame('192.0.2.3', $fields['clientip']);
        $this->assertSame('wxpay', $fields['type']);
        $this->assertSame(Order::STATUS_PENDING, $this->order->refresh()->status);
    }

    public function test_invalid_or_expired_notification_ends_before_inquiry(): void
    {
        $valid = $this->notice();
        foreach ([
            ['sign_type' => 'MD5'] + $valid, ['sign' => 'invalid'] + $valid,
            ['extension' => '1'] + $valid, ['param' => ['unexpected']] + $valid,
            $this->notice(['pid' => '1002']), $this->notice(['money' => '10.00']),
            $this->notice(['timestamp' => time() - 360]), $this->notice(['timestamp' => time() + 360]),
            $this->notice(['trade_status' => 'TRADE_FAILED']),
        ] as $notice) {
            $this->assertNotSame('success', $this->notify($notice));
        }
        $this->assertEmpty($this->history);
        Bus::assertNotDispatched(RecheckEpayPayment::class);
        $this->assertSame(Order::STATUS_PENDING, $this->order->refresh()->status);
    }

    public function test_only_verified_fully_paid_matching_v2_query_can_settle(): void
    {
        $valid = $this->queryReply();
        foreach ([
            $this->receipt + ['code' => 0, 'status' => 1],
            ['sign' => 'invalid'] + $valid, ['sign_type' => 'MD5'] + $valid,
            $this->queryReply(['code' => 1]), $this->queryReply(['timestamp' => time() - 360]),
            $this->queryReply(['status' => 0]), $this->queryReply(['status' => 2]), $this->queryReply(['refundmoney' => '0.01']),
            $this->queryReply(['money' => '9.99']), $this->queryReply(['trade_no' => 'wrong']),
            $this->queryReply(['out_trade_no' => 'wrong']), $this->queryReply(['pid' => '1002']),
        ] as $reply) {
            $this->respond($reply);
            $this->assertNotSame('success', $this->notify());
            $this->assertSame(Order::STATUS_PENDING, $this->order->refresh()->status);
        }
        $this->assertCount(12, $this->history);
        Bus::assertNotDispatched(OrderHandleJob::class);
    }

    public function test_retry_reloads_keys_and_never_switches_protocol(): void
    {
        config(['queue.default' => 'redis']);
        $this->gateway->append(new \RuntimeException('mock timeout'));
        $this->assertNotSame('success', $this->notify());
        $job = Bus::dispatched(RecheckEpayPayment::class)->sole();
        $this->assertStringNotContainsString('PRIVATE KEY', serialize($job));
        $this->assertStringNotContainsString('PUBLIC KEY', serialize($job));
        $config = $this->payment->config;
        $this->payment->update(['config' => ['api_version' => 'v1', 'key' => 'unused'] + $config]);
        $job->handle();
        $this->assertCount(1, $this->history);
        $this->payment->update(['config' => $config]);
        $this->respond($this->queryReply());
        unserialize(serialize($job))->handle();
        $this->assertCount(2, $this->history);
        $this->assertSame(Order::STATUS_PROCESSING, $this->order->refresh()->status);
        Bus::assertDispatchedSync(OrderHandleJob::class, 1);
    }

    public static function experimentalSettings(): array
    {
        return ['legacy' => [0], 'experimental' => [1]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('experimentalSettings')]
    public function test_admin_saves_encrypted_private_key_without_returning_or_logging_it(int $enabled): void
    {
        admin_setting(['experimental_features' => $enabled]);
        config(['v2board.app_url' => 'https://panel.invalid']);
        $controller = new AdminPaymentController();
        $fields = ['id' => $this->payment->id, 'name' => 'Test', 'payment' => 'EPay',
            'config' => $this->payment->config + ['key' => 'unused']];
        $request = Request::create('/api/v2/test/payment/save', 'POST', $fields);
        $request->setUserResolver(fn () => (object) ['id' => 1, 'is_admin' => true]);
        $response = (new RequestLog())->handle($request, fn ($request) => $controller->save($request));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertArrayNotHasKey('config', json_decode(AdminAuditLog::query()->sole()->request_data, true));
        $saved = $this->payment->refresh()->config;
        $this->assertStringStartsWith('encrypted:', $saved['merchant_private_key']);
        $this->assertArrayNotHasKey('key', $saved);
        $this->assertStringNotContainsString('merchant_private_key', $controller->fetch()->getContent());
        $form = (new PaymentService('EPay', $this->payment->id))->form();
        $this->assertSame('', $form['merchant_private_key']['value']);
        $this->assertSame('v2', $form['api_version']['value']);
        $fields['config'] = array_map(fn ($field) => $field['value'], $form);
        $response = $controller->save(Request::create('/', 'POST', $fields));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($saved['merchant_private_key'], $this->payment->refresh()->config['merchant_private_key']);
        parse_str(parse_url($this->checkout()['data'], PHP_URL_QUERY), $signed);
        $this->assertMerchantRequest($signed);

        $fields['config']['pid'] = '1002';
        $this->expectException(ApiException::class);
        $controller->save(Request::create('/', 'POST', $fields));
    }

    public function test_incomplete_v2_key_pair_cannot_use_an_existing_v1_key(): void
    {
        $this->expectException(ApiException::class);
        new EpayProtocol(['key' => 'legacy', 'platform_public_key' => ''] + $this->payment->config);
    }
}
