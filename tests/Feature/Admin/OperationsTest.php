<?php

namespace Tests\Feature\Admin;

use App\Http\Controllers\V2\Admin\PaymentController;
use App\Jobs\OrderHandleJob;
use App\Jobs\SendTelegramJob;
use App\Models\AdminAuditLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerOnlineLog;
use App\Models\User;
use App\Services\ServerMonitor;
use App\Services\ServerService;
use App\Services\ServerTrendService;
use App\Support\AuditLogRedactor;
use App\Support\SecretFields;
use App\Utils\CacheKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Tests\TestCase;

class OperationsTest extends TestCase
{
    use RefreshDatabase;

    private function adminUrl(): string
    {
        return dirname(route('admin-theme.index', [], false));
    }

    private function admin(): User
    {
        return User::create([
            'email' => 'admin@example.com', 'password' => 'test', 'uuid' => 'test-admin',
            'token' => str_repeat('a', 32), 'is_admin' => 1, 'telegram_id' => 10001,
        ]);
    }

    private function node(array $fields = []): Server
    {
        return Server::create($fields + [
            'name' => 'Node', 'type' => Server::TYPE_MX, 'host' => '127.0.0.1',
            'port' => 443, 'server_port' => 443, 'rate' => '1', 'group_ids' => [1], 'enabled' => true,
        ])->fresh();
    }

    public function test_operations_are_admin_only_and_ignore_a_retired_site_setting(): void
    {
        admin_setting(['experimental_features' => 0]);
        $url = $this->adminUrl();
        $this->getJson("$url/vps/fetch")->assertForbidden();
        $this->actingAs($this->admin(), 'sanctum');
        $this->getJson("$url/config/fetch?key=site")->assertOk()->assertJsonMissingPath('data.site.experimental_features');
        $this->postJson("$url/config/save", ['experimental_features' => 1, 'app_name' => 'Stable'])->assertOk();
        $this->assertSame(0, (int) admin_setting('experimental_features'));
        $this->getJson("$url/config/fetch?key=site")->assertJsonPath('data.site.app_name', 'Stable')
            ->assertJsonMissingPath('data.site.experimental_features');
        $this->postJson("$url/vps/save", ['name' => 'Tokyo', 'region' => 'JP', 'provider' => 'Demo'])->assertOk();
        $this->getJson("$url/vps/fetch")->assertOk()->assertJsonPath('data.items.0.name', 'Tokyo');
        $this->getJson("$url/server/trend/overview")->assertOk()->assertJsonPath('data.nodes', []);
        $this->getJson("$url/alert/fetch")->assertOk();
        $this->assertDatabaseCount('v2_vps_asset', 1);
    }

    public function test_queue_masters_endpoint_uses_admin_auth_without_horizon_view_gate(): void
    {
        $this->actingAs($this->admin(), 'sanctum');
        $this->mock(MasterSupervisorRepository::class, function ($mock) {
            $mock->shouldReceive('all')->once()->andReturn([]);
        });
        $this->mock(SupervisorRepository::class, function ($mock) {
            $mock->shouldReceive('all')->once()->andReturn([]);
        });

        $this->getJson($this->adminUrl() . '/system/getQueueMasters')
            ->assertOk()
            ->assertJsonPath('data', []);
    }

    public function test_heartbeat_survives_cache_expiry_without_outage_or_recovery_alerts(): void
    {
        admin_setting(['experimental_features' => 0, 'telegram_bot_enable' => 1, 'telegram_bot_token' => 'test']);
        Bus::fake();
        $this->actingAs($this->admin(), 'sanctum');
        $node = $this->node(['transfer_enable' => 1000, 'u' => 950]);
        $this->node(['parent_id' => $node->id]);
        $this->node(['enabled' => false]);
        $this->node();
        $key = CacheKey::get('SERVER_MX_LAST_CHECK_AT', $node->id);
        $last = time() - 1200;
        Cache::put($key, $last);
        $this->assertArrayNotHasKey('check:server', Artisan::all());
        $this->artisan('server:sample-online')->assertSuccessful();
        Cache::forget($key);
        $this->assertDatabaseCount('v2_server_monitor', 1);
        $this->assertDatabaseHas('v2_server_monitor', ['server_id' => $node->id, 'last_check_at' => $last]);
        $this->assertSame(2, ServerOnlineLog::count());
        $trend = (new ServerTrendService())->overview();
        $this->assertCount(3, $trend['nodes']);
        $this->assertEquals(5, $trend['nodes'][0]['offline_minutes_7d']);
        $this->assertCount(14, $trend['nodes'][0]['traffic_14d']);
        $this->assertCount(14, $trend['day_labels']);
        $this->assertSame(date('Y-m-d', $trend['day_start']), $trend['day_labels'][0]);
        $this->assertSame(date('Y-m-d'), $trend['day_labels'][13]);
        $this->assertCount(24, $trend['nodes'][0]['online_24h']);

        Cache::put('ADMIN_ALERTS:' . intdiv(time(), 60), [['key' => 'server_offline']], 60);
        $alerts = $this->getJson($this->adminUrl() . '/alert/fetch')->assertOk()->json('data');
        $this->assertNotContains('server_offline', array_column($alerts, 'key'));
        $this->assertContains('server_traffic', array_column($alerts, 'key'));
        $this->assertFalse(ServerMonitor::snapshot()->get($node->id)['online']);
        ServerService::touchNode($node);
        $this->artisan('server:sample-online')->assertSuccessful();
        $this->assertTrue(ServerMonitor::snapshot()->get($node->id)['online']);
        Bus::assertNotDispatched(SendTelegramJob::class);
    }

    public function test_only_expired_and_processing_orders_are_queued(): void
    {
        admin_setting(['experimental_features' => 0]);
        Bus::fake();
        foreach ([['new', Order::STATUS_PENDING, 60], ['due', Order::STATUS_PENDING, 7200],
                  ['processing', Order::STATUS_PROCESSING, 0], ['complete', Order::STATUS_COMPLETED, 9000]] as [$id, $state, $age]) {
            Order::create([
                'user_id' => 1, 'plan_id' => 1, 'period' => Plan::PERIOD_MONTHLY, 'type' => 1,
                'trade_no' => $id, 'status' => $state, 'total_amount' => 100, 'created_at' => time() - $age,
            ]);
        }
        $this->artisan('check:order')->assertSuccessful();
        Bus::assertDispatchedTimes(OrderHandleJob::class, 2);
        Bus::assertDispatched(OrderHandleJob::class, fn ($job) => (fn () => $this->tradeNo)->call($job) === 'processing');
        Bus::assertDispatched(OrderHandleJob::class, fn ($job) => (fn () => $this->tradeNo)->call($job) === 'due');
    }

    public function test_site_and_nested_configuration_masking_does_not_replace_saved_credentials(): void
    {
        admin_setting(['experimental_features' => 0]);
        $this->actingAs($this->admin(), 'sanctum');
        $url = $this->adminUrl();
        admin_setting(['server_token' => 'test-secret-value-123']);
        $this->getJson("$url/config/fetch?key=server")->assertJsonPath('data.server.server_token', SecretFields::MASK);
        $this->postJson("$url/config/save", ['server_token' => SecretFields::MASK, 'email_password' => 'not-in-log'])->assertOk();
        $this->assertSame('test-secret-value-123', admin_setting('server_token'));
        $data = ['group' => ['apiKey' => 'token-value', 'public_key' => 'public']];
        $masked = SecretFields::mask($data);
        $this->assertSame(SecretFields::MASK, $masked['group']['apiKey']);
        $this->assertSame('public', $masked['group']['public_key']);
        $this->assertSame($data, SecretFields::restore($masked, $data, true));
        $this->assertSame($masked, AuditLogRedactor::redact($data));
        $log = AdminAuditLog::latest('id')->firstOrFail();
        $this->assertStringNotContainsString('not-in-log', $log->request_data);
    }

    public function test_history_is_masked_on_read_and_only_rewritten_by_explicit_command(): void
    {
        admin_setting(['experimental_features' => 0]);
        $admin = $this->admin();
        $this->actingAs($admin, 'sanctum');
        $original = json_encode(['nested' => ['serverUuid' => 'hidden-uuid', 'apiKey' => 'hidden-key', 'limit' => 42]]);
        $log = AdminAuditLog::create([
            'admin_id' => $admin->id, 'action' => 'plugin.config', 'method' => 'POST',
            'uri' => '/config?token=hidden-query', 'request_data' => $original, 'ip' => '127.0.0.1',
        ]);
        $result = $this->getJson($this->adminUrl() . '/system/getAuditLog')->assertOk();
        $this->assertStringNotContainsString('hidden-', $result->getContent());
        $this->assertNull(AuditLogRedactor::forDisplay('malformed'));
        $this->artisan('audit-log:redact', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame($original, $log->fresh()->request_data);
        $this->artisan('audit-log:redact')->assertSuccessful();
        $this->assertSame(['serverUuid' => SecretFields::MASK, 'apiKey' => SecretFields::MASK, 'limit' => 42],
            json_decode($log->fresh()->request_data, true)['nested']);
        $this->assertNull(AuditLogRedactor::redactJson($log->fresh()->request_data));
    }

    public function test_plugin_secrets_are_masked_and_stale_forms_cannot_overwrite_them(): void
    {
        $schema = ['field' => ['type' => 'password', 'default' => 'plugin-secret'], 'site_key' => ['default' => 'public']];
        $this->assertSame(['field' => SecretFields::MASK, 'site_key' => 'public'], SecretFields::formValues([], $schema));
        $saved = ['field' => 'saved'];
        $this->assertSame($saved, SecretFields::restore(['field' => ''], $saved, true, $schema));
        $this->assertSame($saved, SecretFields::restore(['field' => SecretFields::MASK], $saved, false, $schema));
        $this->assertSame(['field' => 'changed'], SecretFields::restore(['field' => 'changed'], $saved, true, $schema));
    }

    public function test_epay_mask_preserves_v1_only_for_same_gateway_and_merchant(): void
    {
        admin_setting(['app_url' => 'https://shop.invalid']);
        $payment = Payment::create([
            'payment' => 'EPay', 'uuid' => 'test', 'name' => 'demo',
            'config' => ['key' => 'test-key', 'pid' => '101', 'url' => 'https://gateway.invalid'],
        ]);
        $controller = app(PaymentController::class);
        $config = $controller->fetch()->getData(true)['data'][0]['config'];
        $this->assertSame(SecretFields::MASK, $config['key']);
        $data = ['id' => $payment->id, 'name' => 'changed', 'payment' => 'EPay', 'config' => $config];
        $controller->save(Request::create('/', 'POST', $data));
        $this->assertSame('test-key', $payment->fresh()->config['key']);
        $data['config']['pid'] = '102';
        $this->expectException(\App\Exceptions\ApiException::class);
        $controller->save(Request::create('/', 'POST', $data));
    }
}
