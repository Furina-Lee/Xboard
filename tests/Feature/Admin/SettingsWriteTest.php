<?php

namespace Tests\Feature\Admin;

use App\Models\Setting as SettingModel;
use App\Models\SubscribeTemplate;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Support\Setting;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class SettingsWriteTest extends TestCase
{
    use RefreshDatabase;

    private string $save;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::create([
            'email' => 'admin@example.test', 'password' => 'test', 'uuid' => 'admin',
            'token' => 'admin', 'is_admin' => 1,
        ]), 'sanctum');
        $this->save = dirname(route('admin-theme.index', [], false)) . '/config/save';
        admin_setting(['app_name' => 'Before', 'frontend_theme' => 'Xboard']);
    }

    public function test_telegram_webhook_and_command_registration_require_separate_confirmation(): void
    {
        admin_setting(['telegram_bot_token' => 'local-only', 'app_url' => 'https://panel.example.test']);
        Http::preventStrayRequests();
        HookManager::registerFilter('telegram.bot.commands', static fn () => [['command' => 'start', 'description' => 'Test']]);
        try {
            $url = dirname($this->save) . '/setTelegramWebhook';
            $good = ['ok' => true, 'result' => true];
            $me = ['ok' => true, 'result' => ['id' => 1]];
            Http::fakeSequence()
                ->push($me)->push(['ok' => true, 'result' => false])
                ->push($me)->push($good)->push(['ok' => false])
                ->push($me)->push($good)->push($good);
            $this->postJson($url)->assertStatus(502)->assertJsonPath('status', 'fail');
            $this->postJson($url)->assertStatus(502)->assertJsonPath('status', 'fail')
                ->assertJsonPath('message', 'Webhook 已设置，但机器人命令注册失败，请检查配置后重试。');
            $this->postJson($url)->assertOk()->assertJsonPath('data.success', true);
            Http::assertSentCount(8);
        } finally {
            HookManager::remove('telegram.bot.commands');
        }
    }

    public function test_a_missing_theme_does_not_partially_save_the_site_form(): void
    {
        $this->postJson($this->save, ['app_name' => 'After', 'frontend_theme' => 'Removed 1.2'])
            ->assertUnprocessable()->assertJsonValidationErrors('frontend_theme');
        $this->assertSame('Before', admin_setting('app_name'));
        $this->assertSame('Xboard', admin_setting('frontend_theme'));
    }

    public function test_unrecognized_and_empty_forms_do_not_claim_a_successful_write(): void
    {
        foreach ([[], ['retired_field' => 'value']] as $patch) {
            $this->postJson($this->save, $patch)->assertUnprocessable();
        }
        $this->assertSame('Before', admin_setting('app_name'));
        $this->assertNull(admin_setting('retired_field'));

        $url = dirname(dirname($this->save)) . '/theme/saveThemeConfig';
        $this->postJson($url, ['name' => 'Xboard', 'config' => ['theme_color' => 'green']])
            ->assertOk()->assertJsonPath('data.theme_color', 'green');
        foreach (['invalid', ['retired_color' => 'red']] as $config) {
            $this->postJson($url, ['name' => 'Xboard', 'config' => $config])->assertUnprocessable();
        }
        $this->assertSame('green', admin_setting('theme_xboard')['theme_color']);
    }

    public function test_cancelled_setting_creation_and_update_are_not_cached_as_success(): void
    {
        SettingModel::saving(static fn (SettingModel $row) => $row->name !== 'app_description');
        $this->postJson($this->save, ['app_name' => 'After', 'app_description' => 'Cancelled'])
            ->assertStatus(500)->assertJsonPath('status', 'fail');
        $this->assertSame('Before', (new Setting())->get('app_name'));
        $this->assertDatabaseMissing('v2_settings', ['name' => 'app_description']);

        SettingModel::updating(static fn () => false);
        $this->postJson($this->save, ['app_name' => 'Cancelled'])
            ->assertStatus(500)->assertJsonPath('status', 'fail');
        $this->assertDatabaseHas('v2_settings', ['name' => 'app_name', 'value' => 'Before']);
    }

    public function test_cancelled_template_reverts_all_settings_and_keeps_unchanged_submissions_valid(): void
    {
        SubscribeTemplate::setContent('surge', 'Original');
        $this->postJson($this->save, ['app_name' => 'Before', 'subscribe_template_surge' => 'Original'])->assertOk();
        SubscribeTemplate::updating(static fn () => false);
        $this->postJson($this->save, ['app_name' => 'After', 'subscribe_template_surge' => 'Changed'])
            ->assertStatus(500)->assertJsonPath('status', 'fail');
        $this->assertSame('Before', admin_setting('app_name'));
        $this->assertSame('Original', SubscribeTemplate::getContent('surge'));
    }

    public function test_template_write_failure_rolls_back_site_and_templates(): void
    {
        SubscribeTemplate::setContent('surge', 'Original');
        SubscribeTemplate::saving(static function (SubscribeTemplate $template): void {
            if ($template->name === 'surfboard') {
                throw new \RuntimeException('Simulated template write error');
            }
        });
        $this->postJson($this->save, [
            'app_name' => 'After', 'frontend_theme' => 'AchenBuiltin',
            'subscribe_template_surge' => 'Changed', 'subscribe_template_surfboard' => 'Late failure',
        ])->assertServerError();
        $this->assertDatabaseHas('v2_settings', ['name' => 'app_name', 'value' => 'Before']);
        $this->assertSame('Before', admin_setting('app_name'));
        $this->assertSame('Xboard', admin_setting('frontend_theme'));
        $this->assertSame('Original', SubscribeTemplate::getContent('surge'));
    }

    public function test_a_rolled_back_setting_never_becomes_a_shared_or_request_cached_value(): void
    {
        $this->assertSame('Before', admin_setting('app_name'));
        DB::beginTransaction();
        try {
            admin_setting(['app_name' => 'Pending']);
            $this->assertSame('Pending', admin_setting('app_name'));
            $this->assertSame('Before', Cache::store('redis')->get(Setting::CACHE_KEY)['app_name'] ?? null);
        } finally {
            DB::rollBack();
        }
        $this->assertSame('Before', admin_setting('app_name'));
        $this->assertSame('Before', (new Setting())->get('app_name'));
    }

    public function test_an_unavailable_settings_cache_reads_the_saved_site_from_the_database(): void
    {
        $store = Mockery::mock(Repository::class);
        $store->shouldReceive('rememberForever')->once()->andThrow(new \RuntimeException('Temporary cache failure'));
        Cache::shouldReceive('store')->with('redis')->andReturn($store);
        $settings = new Setting();
        $this->assertSame('Before', $settings->get('app_name'));
        $this->assertSame('Xboard', $settings->get('frontend_theme'));
    }

    public function test_json_like_text_cannot_break_homepage_rendering_even_with_an_old_settings_cache(): void
    {
        $this->postJson($this->save, ['app_name' => '[2027]', 'app_description' => '{"region":"East"}'])->assertOk();
        $this->get('/')->assertOk()->assertSee('[2027]')->assertSee('{"region":"East"}');
        Cache::store('redis')->forever(Setting::CACHE_KEY, ['app_name' => [2027], 'app_description' => ['region' => 'East']]);
        app()->forgetInstance(Setting::class);
        $this->get('/')->assertOk()->assertSee('[2027]')->assertSee('{"region":"East"}');
        Cache::store('redis')->forever(Setting::CACHE_KEY, 'invalid-format');
        $this->assertSame('[2027]', (new Setting())->get('app_name'));
    }

    public function test_batch_reads_map_defaults_to_setting_names_and_keep_text_as_text(): void
    {
        $this->postJson($this->save, ['app_name' => '2027', 'app_description' => '[2026]', 'try_out_hour' => 0.5])->assertOk();
        $this->assertSame('2027', admin_setting('app_name'));
        $this->assertSame('[2026]', admin_setting('app_description'));
        $this->assertSame([
            'app_name' => '2027', 'try_out_hour' => 0.5, 'missing_option' => ['a', 'b'],
        ], admin_settings_batch(['app_name', 'try_out_hour' => 1, 'missing_option' => ['a', 'b']]));
        $this->get('/')->assertOk()->assertSee('2027')->assertSee('[2026]');
    }
}
