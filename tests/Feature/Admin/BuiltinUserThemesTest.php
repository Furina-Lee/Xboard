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

    public function test_repeated_theme_resolution_keeps_one_entry_per_view_directory(): void
    {
        for ($i = 0; $i < 20; $i++) {
            new ThemeService();
        }
        $paths = app('view')->getFinder()->getHints()['theme'];
        $this->assertContains(base_path('theme/'), $paths);
        $this->assertSame(array_values(array_unique($paths)), $paths);
    }

    public function test_an_uploaded_theme_with_a_version_in_its_name_renders_the_selected_directory(): void
    {
        $base = base_path();
        $public = public_path();
        $temp = sys_get_temp_dir() . '/xb-theme-version-' . bin2hex(random_bytes(8));
        try {
            File::copyDirectory($base . '/theme', $temp . '/theme');
            File::ensureDirectoryExists($temp . '/storage/tmp');
            app()->setBasePath($temp);
            app()->usePublicPath($temp . '/public');
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($temp . '/theme.zip', \ZipArchive::CREATE));
            $zip->addFromString('package/config.json', '{"name":"Example 1.2","version":"1.2.0","configs":[]}');
            $zip->addFromString('package/dashboard.blade.php', 'Custom {{ $theme }} - {{ $title }}');
            $zip->close();

            $service = new ThemeService();
            $this->assertTrue($service->upload(new UploadedFile($temp . '/theme.zip', 'theme.zip', null, null, true)));
            $this->assertTrue($service->switch('Example 1.2'));
            admin_setting(['app_name' => 'QA']);
            $this->get('/')->assertOk()->assertSeeText('Custom Example 1.2 - QA');
            $this->assertSame('Example 1.2', $service->active());
        } finally {
            app()->setBasePath($base);
            app()->usePublicPath($public);
            File::deleteDirectory($temp);
        }
    }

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
            $available = $this->getJson("$url/config/getThemeTemplate")->assertOk()->json('data');
            $this->assertContains('Xboard', $available);
            $this->assertContains('AchenBuiltin', $available);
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

    public function test_packaged_themes_do_not_require_a_writable_public_theme_directory(): void
    {
        $original = public_path();
        $temp = sys_get_temp_dir() . '/xb-static-theme-' . bin2hex(random_bytes(8));
        try {
            File::ensureDirectoryExists($temp);
            // A file in place of the directory also simulates a failed mkdir under root.
            File::put($temp . '/theme', 'read only');
            app()->usePublicPath($temp);
            foreach (['Xboard' => 'Mira', 'AchenBuiltin' => 'Achen'] as $id => $name) {
                admin_setting(['frontend_theme' => $id]);
                $this->get('/')->assertOk()->assertSee('user_theme: "' . $name . '"', false);
                $this->assertTrue(app(ThemeService::class)->switch($id));
                $this->assertTrue(app(ThemeService::class)->refreshCurrentTheme());
            }
            $this->assertSame('read only', File::get($temp . '/theme'));
        } finally {
            app()->usePublicPath($original);
            File::deleteDirectory($temp);
        }
    }

    public function test_a_broken_custom_view_falls_back_for_one_request_without_changing_the_selection(): void
    {
        $base = base_path();
        $public = public_path();
        $temp = sys_get_temp_dir() . '/xb-theme-render-' . bin2hex(random_bytes(8));
        try {
            File::copyDirectory($base . '/theme', $temp . '/theme');
            $dir = $temp . '/storage/theme/Example';
            File::ensureDirectoryExists($dir);
            File::put($dir . '/config.json', '{"name":"Example","configs":[]}');
            File::put($dir . '/dashboard.blade.php', '@include("missing.example.widget")');
            app()->setBasePath($temp);
            app()->usePublicPath($temp . '/public');
            admin_setting(['frontend_theme' => 'Example', 'current_theme' => 'Xboard']);
            $this->get('/')->assertOk()->assertSee('user_theme: "Mira"', false);
            $this->assertSame('Example', admin_setting('frontend_theme'));
            $this->assertFalse(app(ThemeService::class)->getList()['Example']['can_delete']);
        } finally {
            app()->setBasePath($base);
            app()->usePublicPath($public);
            File::deleteDirectory($temp);
        }
    }

    public function test_partial_theme_upgrades_and_refreshes_keep_the_last_working_files(): void
    {
        $base = base_path();
        $public = public_path();
        $files = File::getFacadeRoot();
        $temp = sys_get_temp_dir() . '/xb-theme-copy-' . bin2hex(random_bytes(8));
        try {
            $path = $temp . '/storage/theme/Example';
            $assets = $temp . '/public/theme/Example';
            File::ensureDirectoryExists($path);
            File::ensureDirectoryExists($assets);
            File::ensureDirectoryExists($temp . '/storage/tmp');
            File::put($assets . '/app.js', 'old js');
            File::put($path . '/dashboard.blade.php', 'old view');
            File::put($path . '/config.json', '{"name":"Example","version":"1.0.0","configs":[]}');
            app()->setBasePath($temp);
            app()->usePublicPath($temp . '/public');
            admin_setting(['frontend_theme' => 'Example', 'current_theme' => 'Example']);
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($temp . '/new.zip', \ZipArchive::CREATE));
            $zip->addFromString('Example/assets/config.json', '{"name":"AssetConfig"}');
            $zip->addFromString('Example/config.json', '{"name":"Example","version":"1.1.0","configs":[]}');
            $zip->addFromString('Example/dashboard.blade.php', 'updated view');
            $zip->addFromString('Example/app.js', 'new js');
            $zip->close();

            $partial = new class extends \Illuminate\Filesystem\Filesystem {
                public bool $allowSource = false;
                public function copyDirectory($directory, $destination, $options = null)
                {
                    if ($this->allowSource && !str_contains(str_replace('\\', '/', $destination), '/public/theme/')) {
                        return parent::copyDirectory($directory, $destination, $options);
                    }
                    $this->ensureDirectoryExists($destination);
                    $this->put($destination . '/app.js', 'partial copy');
                    return false;
                }
            };
            File::swap($partial);
            $themes = new ThemeService();
            $upload = new UploadedFile($temp . '/new.zip', 'new.zip', null, null, true);
            foreach ([false, true] as $allowSource) {
                $partial->allowSource = $allowSource;
                $message = null;
                try {
                    $themes->upload($upload);
                } catch (\RuntimeException $error) {
                    $message = $error->getMessage();
                }
                $this->assertSame('Failed to copy theme files', $message);
                $this->assertSame('old view', File::get($path . '/dashboard.blade.php'));
                $this->assertSame('old js', File::get($assets . '/app.js'));
                $this->assertSame([], glob(dirname($path) . '/.xb-*'));
                $this->assertSame([], glob(dirname($assets) . '/.xb-*'));
            }
            $this->assertFalse($themes->refreshCurrentTheme());
            $this->assertSame('old js', File::get($assets . '/app.js'));
            File::swap($files);
            $this->assertTrue($themes->upload($upload));
            $this->assertSame('updated view', File::get($path . '/dashboard.blade.php'));
            $this->assertSame('new js', File::get($assets . '/app.js'));
            $this->assertSame([], glob(dirname($path) . '/.xb-*'));
            $this->assertSame([], glob(dirname($assets) . '/.xb-*'));
        } finally {
            File::swap($files);
            app()->setBasePath($base);
            app()->usePublicPath($public);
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
