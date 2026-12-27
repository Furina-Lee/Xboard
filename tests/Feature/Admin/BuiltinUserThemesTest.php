<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Services\ThemeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class BuiltinUserThemesTest extends TestCase
{
    use RefreshDatabase;

    public function test_selection_and_settings_survive_switching_and_refreshing(): void
    {
        $url = dirname(route('admin-theme.index', [], false));
        $this->actingAs(User::create([
            'email' => 'themes@example.com', 'password' => 'test', 'uuid' => 'theme-admin',
            'token' => str_repeat('t', 32), 'is_admin' => 1,
        ]), 'sanctum');
        $original = public_path();
        $temp = sys_get_temp_dir() . '/xb-user-theme-' . bin2hex(random_bytes(8));
        config(['app.version' => '700']);
        try {
            // switch() publishes and removes directories: never point it at a real site's files.
            app()->usePublicPath($temp);
            $this->getJson("$url/theme/getThemes")->assertOk()
                ->assertJsonPath('data.active', 'Xboard')
                ->assertJsonPath('data.themes.Xboard.name', 'Mira')
                ->assertJsonPath('data.themes.AchenBuiltin.name', 'Achen')
                ->assertJsonPath('data.themes.AchenBuiltin.is_system', true)
                ->assertJsonPath('data.themes.AchenBuiltin.can_delete', false);
            $this->get('/')->assertOk()->assertSee('user_theme: "Mira"', false)
                ->assertDontSee('experimental_features', false)->assertSee('id="theme-startup"', false);

            admin_setting(['frontend_theme' => 'Xboard', 'theme_xboard' => ['theme_color' => 'purple']]);
            $this->postJson("$url/config/save", ['frontend_theme' => 'AchenBuiltin'])->assertOk();
            $this->postJson("$url/theme/saveThemeConfig", [
                'name' => 'AchenBuiltin', 'config' => ['theme_color' => 'green'],
            ])->assertOk();
            $this->assertTrue(app(ThemeService::class)->refreshCurrentTheme());
            $this->assertSame('AchenBuiltin', admin_setting('current_theme'));
            $this->getJson("$url/theme/getThemes")->assertJsonPath('data.active', 'AchenBuiltin');
            $this->get('/')->assertOk()->assertSee('user_theme: "Achen"', false)
                ->assertDontSee('experimental_features', false)->assertSee('color: "green"', false);

            $this->postJson("$url/config/save", ['frontend_theme' => 'Xboard'])->assertOk();
            $this->assertSame('Xboard', admin_setting('current_theme'));
            $this->get('/')->assertOk()->assertSee('user_theme: "Mira"', false)
                ->assertDontSee('experimental_features', false)->assertSee('color: "purple"', false);
            admin_setting(['experimental_features' => 0]);
            $this->get('/')->assertOk()->assertSee('user_theme: "Mira"', false)->assertDontSee('experimental_features', false);

            admin_setting(['frontend_theme' => 'TemporarilyUnavailable']);
            $this->get('/')->assertOk()->assertSee('user_theme: "Mira"', false);
            $this->assertSame('TemporarilyUnavailable', admin_setting('frontend_theme'));
        } finally {
            app()->usePublicPath($original);
            File::deleteDirectory($temp);
        }
    }

    public function test_existing_custom_theme_can_upgrade_without_overwriting_builtin_settings(): void
    {
        $base = base_path();
        $temp = sys_get_temp_dir() . '/xb-legacy-theme-' . bin2hex(random_bytes(8));
        $config = ['name' => 'Achen', 'version' => '1.0.0', 'configs' => []];

        try {
            File::ensureDirectoryExists($temp . '/storage/theme/Achen');
            File::ensureDirectoryExists($temp . '/storage/tmp');
            app()->setBasePath($temp);
            $path = $temp . '/storage/theme/Achen/';
            File::put($path . 'dashboard.blade.php', 'Custom theme');
            File::put($path . 'config.json', json_encode($config));
            admin_setting([
                'frontend_theme' => 'Achen',
                'theme_achen' => ['theme_color' => 'purple'],
                'theme_achenbuiltin' => ['theme_color' => 'green'],
            ]);
            $themes = new ThemeService();
            $this->assertSame('Achen（自定义）', $themes->getList()['Achen']['name']);

            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($temp . '/custom.zip', \ZipArchive::CREATE));
            $config['version'] = '1.0.1';
            $zip->addFromString('config.json', json_encode($config));
            $zip->addFromString('dashboard.blade.php', 'Updated custom theme');
            $zip->close();

            $this->assertTrue($themes->upload(new UploadedFile($temp . '/custom.zip', 'custom.zip', null, null, true)));
            $this->assertSame('Updated custom theme', File::get($path . 'dashboard.blade.php'));
            $this->assertSame('Achen', admin_setting('frontend_theme'));
            $this->assertSame('purple', $themes->getConfig('Achen')['theme_color']);
            $this->assertSame('green', $themes->getConfig('AchenBuiltin')['theme_color']);
        } finally {
            app()->setBasePath($base);
            File::deleteDirectory($temp);
        }
    }

    public function test_classic_theme_is_protected_even_when_inactive(): void
    {
        $this->expectExceptionMessage('System theme cannot be deleted');
        app(ThemeService::class)->delete('AchenBuiltin');
    }
}
