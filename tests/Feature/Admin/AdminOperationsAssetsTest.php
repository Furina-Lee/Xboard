<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Services\AdminThemeService;
use App\Support\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AdminOperationsAssetsTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_palette_upload_select_and_render(): void
    {
        Queue::fake();
        $this->actingAs(User::create([
            'email' => 'palette@example.test', 'password' => 'test', 'uuid' => 'palette',
            'token' => 'palette', 'is_admin' => 1,
        ]), 'sanctum');
        $url = route('admin-theme.index', [], false);
        $file = static fn () => UploadedFile::fake()->createWithContent('palette.json', json_encode([
            'id' => 'palette-test', 'light' => ['primary' => '191 50% 39%'], 'dark' => ['primary' => '191 70% 72%'],
        ], JSON_THROW_ON_ERROR));
        $this->withHeader('Accept', 'application/json')
            ->post($url . '/upload', ['theme' => $file()])->assertOk()->assertJsonFragment(['palette-test']);
        $this->postJson($url . '/select', ['id' => 'palette-test'])->assertOk()->assertJsonPath('selected', 'palette-test');
        $this->getJson($url)->assertOk()->assertJsonPath('selected', 'palette-test');
        $this->get(route('admin.entry', [], false) . '?legacy=1')->assertOk()
            ->assertSee('--primary:191 50% 39%', false)->assertSee('--primary:191 70% 72%', false);
        $this->post($url . '/upload', ['theme' => $file()])->assertUnprocessable();
    }

    public function test_an_upload_does_not_replace_a_palette_added_since_the_request_started(): void
    {
        $themes = app(AdminThemeService::class);
        $this->assertSame([], $themes->uploaded());
        $colors = ['light' => ['primary' => '0 0% 10%'], 'dark' => ['primary' => '0 0% 90%']];
        // Another request completed while this one was waiting for the upload lock.
        (new Setting())->set('admin_theme_uploads', ['other-editor' => $colors]);
        $themes->upload(json_encode(['id' => 'this-editor'] + $colors, JSON_THROW_ON_ERROR));
        $this->assertSame(['other-editor', 'this-editor'], array_keys($themes->uploaded()));
    }

    public function test_built_in_panels_load_local_assets_on_the_visiting_origin_even_behind_a_proxy(): void
    {
        // Reproduce a multi-domain installation with a stale HTTP asset host.
        config(['app.url' => 'http://old.example.test']);
        app('url')->useAssetOrigin('http://old.example.test');
        app(\App\Services\ThemeService::class);
        admin_setting(['admin_theme_selected' => ['id' => 'minimal']]);
        $params = ['title' => 'Example', 'description' => '', 'version' => 'test', 'logo' => '', 'theme_config' => []];
        $views = [
            'admin' => ['js/admin-theme-picker.js', 'js/admin-loon-translations.js', 'css/admin-node-installer.css',
                'css/admin-theme-picker.css', 'assets/admin/themes/base.css', 'assets/admin/themes/minimal/theme.css'],
            'admin-next' => ['assets/admin-next/assets/'],
            'theme::Xboard.dashboard' => ['assets/user/xboard/achen-1.4.4/app.js', 'assets/user/xboard/achen-1.4.4/app.css'],
            'theme::AchenBuiltin.dashboard' => ['assets/user/xboard/achen-1.4.4/app.js', 'assets/user/xboard/achen-1.4.4/app.css'],
        ];
        foreach ($views as $name => $expected) {
            $html = view($name, $params + ['secure_path' => 'demo'])->render();
            $this->assertStringNotContainsString('old.example.test', $html, $name);
            foreach ($expected as $path) {
                $this->assertStringContainsString('="/' . $path, $html, $name);
            }
            preg_match_all('/(?:src|href)="(\/[^"?]+\.(?:css|js))(?:\?[^"]*)?"/', $html, $matches);
            $this->assertNotEmpty($matches[1], $name);
            foreach ($matches[1] as $path) {
                $this->assertFileExists(public_path(ltrim($path, '/')), $name);
            }
        }
    }

    public function test_next_admin_is_default_and_legacy_is_available_for_all_sites(): void
    {
        $next = route('admin.next', [], false);
        $entry = route('admin.entry', [], false);
        $legacy = $entry . '?legacy=1';
        $this->assertSame($entry . '/next', $next);
        $response = $this->get($entry)->assertOk()->assertViewIs('admin-next')
            ->assertSee('href="' . $legacy . '#/"', false);
        $this->assertStringContainsString('interactive-widget=resizes-content', $response->getContent());
        foreach ([0, 1] as $oldSetting) {
            admin_setting(['experimental_features' => $oldSetting]);
            $this->get($entry)->assertOk()->assertViewIs('admin-next');
            $this->get($next)->assertOk()->assertViewIs('admin-next');
            $this->get($legacy)->assertOk()->assertViewIs('admin')->assertDontSee('experimental_features', false);
        }
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));

        $dir = public_path('assets/admin-next/');
        $this->assertFileDoesNotExist($dir . 'index.html');
        $manifest = json_decode(File::get($dir . 'manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $main = $manifest['src/main.tsx'];
        $response->assertSee('/assets/admin-next/' . $main['file'], false)
            ->assertSee('/assets/admin-next/' . $main['css'][0], false);
        $this->assertStringContainsString('src="/assets/admin-next/' . $main['file'] . '"', $response->getContent());
        $this->assertStringNotContainsString('src="/assets/admin-next/' . $main['file'] . '?v=', $response->getContent());
        foreach ($manifest as $chunk) {
            foreach ([$chunk['file'], ...($chunk['css'] ?? [])] as $asset) {
                $this->assertFileExists($dir . $asset);
            }
            foreach (['imports', 'dynamicImports'] as $field) {
                foreach ($chunk[$field] ?? [] as $target) {
                    $this->assertArrayHasKey($target, $manifest);
                }
            }
        }
    }

    public function test_pages_and_navigation_ship_in_the_same_versioned_admin_assets(): void
    {
        $original = public_path();
        $temp = sys_get_temp_dir() . '/xboard-admin-' . bin2hex(random_bytes(8));
        $root = $temp . '/assets/admin';
        File::ensureDirectoryExists($root . '/assets');
        try {
            // Start with only the legacy assets. No separate /js or /css route is available.
            $js = 'assets/index-023810aa2cb7.js';
            $css = 'assets/index-DiYa-_z_.css';
            foreach ([$js, $css] as $asset) {
                $this->assertFileExists(public_path('assets/admin/' . $asset), 'Initialize the pinned admin submodule first.');
                File::copy(public_path('assets/admin/' . $asset), $root . '/' . $asset);
            }
            $manifest = $root . '/manifest.json';
            File::put($manifest, json_encode([
                'index.html' => ['file' => $js, 'isEntry' => true, 'css' => [$css]],
            ], JSON_THROW_ON_ERROR));

            $patch = fn () => (new Process([PHP_BINARY, base_path('scripts/patch-admin-mc1.php'), $root]))->mustRun();
            $patch();
            $first = File::get($manifest);
            $entry = json_decode($first, true, 512, JSON_THROW_ON_ERROR)['index.html'];
            $bundle = File::get($root . '/' . $entry['file']);
            $style = File::get($root . '/' . $entry['css'][0]);
            $this->assertSame('assets/index-mc1-' . substr(hash('sha256', $bundle), 0, 12) . '.js', $entry['file']);
            $this->assertSame('assets/index-mc1-' . substr(hash('sha256', $style), 0, 12) . '.css', $entry['css'][0]);
            $this->assertStringContainsString(File::get(public_path('js/admin-operations.js')), $bundle);
            $this->assertStringContainsString('window.settings.secure_path+"/next#/"', $bundle);
            $this->assertStringContainsString('.max(99.99,xboardPaymentFeeText("percent")).multipleOf(0.01,', $bundle);
            $this->assertStringContainsString('.max(2147483647,xboardPaymentFeeText("fixed")).int(', $bundle);
            $this->assertStringNotContainsString('experimental_features', $bundle);
            $this->assertStringNotContainsString('实验性功能', $bundle);
            $this->assertStringNotContainsString('server_offline', $bundle);
            $this->assertSame(1, substr_count($bundle, "customElements.define('xboard-operations'"));
            $this->assertStringContainsString(File::get(public_path('css/admin-operations.css')), $style);
            foreach (['server/trend', 'server/vps', 'server/alerts', 'user/operations', 'user/analytics', 'user/risk'] as $page) {
                $this->assertStringContainsString('href:"/' . $page . '"', $bundle);
            }

            // Rebuilding a pre-patched installation must not double-register the component.
            $patch();
            $this->assertSame($first, File::get($manifest));

            app()->usePublicPath($temp);
            foreach ([false, true] as $enabled) {
                admin_setting(['experimental_features' => (int) $enabled]);
                $html = view('admin', ['title' => 'Test', 'version' => 'test', 'logo' => '', 'secure_path' => 'demo'])->render();
                $this->assertStringNotContainsString('experimental_features', $html);
                $this->assertStringContainsString('src="/assets/admin/' . $entry['file'] . '"', $html);
                $this->assertStringContainsString('href="/assets/admin/' . $entry['css'][0] . '"', $html);
                $this->assertStringNotContainsString('admin-operations.js', $html);
                $this->assertStringNotContainsString('admin-operations.css', $html);
            }
        } finally {
            app()->usePublicPath($original);
            File::deleteDirectory($temp);
        }
    }
}
