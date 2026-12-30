<?php

namespace Tests\Feature\Admin;

use App\Models\SubscribeTemplate;
use App\Models\User;
use App\Support\Setting;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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

    public function test_a_missing_theme_does_not_partially_save_the_site_form(): void
    {
        $this->postJson($this->save, ['app_name' => 'After', 'frontend_theme' => 'Removed 1.2'])
            ->assertUnprocessable()->assertJsonValidationErrors('frontend_theme');
        $this->assertSame('Before', admin_setting('app_name'));
        $this->assertSame('Xboard', admin_setting('frontend_theme'));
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
