<?php

namespace Tests\Feature\Admin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ExperimentalAdminAssetsTest extends TestCase
{
    use RefreshDatabase;

    public function test_next_admin_is_default_and_legacy_and_disabled_entries_remain_available(): void
    {
        $next = route('admin.next', [], false);
        $entry = route('admin.entry', [], false);
        $legacy = $entry . '?legacy=1';
        $this->assertSame($entry . '/next', $next);
        $this->assertTrue(\App\Support\ExperimentalFeatures::enabled());
        $response = $this->get($entry)->assertOk()->assertViewIs('admin-next')
            ->assertSee('href="' . $legacy . '#/"', false);
        $this->get($next)->assertOk()->assertViewIs('admin-next');
        $this->get($legacy)->assertOk()->assertViewIs('admin')->assertSee('experimental_features: true', false);

        admin_setting(['experimental_features' => 0]);
        $this->get($next)->assertNotFound();
        $this->get($entry)->assertOk()->assertViewIs('admin')->assertSee('experimental_features: false', false);
        $this->get($legacy)->assertOk()->assertViewIs('admin');

        admin_setting(['experimental_features' => 1]);
        $this->get($entry)->assertOk()->assertViewIs('admin-next');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));

        $dir = public_path('assets/admin-next/');
        $this->assertFileDoesNotExist($dir . 'index.html');
        $manifest = json_decode(File::get($dir . 'manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $main = $manifest['src/main.tsx'];
        $response->assertSee('/assets/admin-next/' . $main['file'], false)
            ->assertSee('/assets/admin-next/' . $main['css'][0], false);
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
        admin_setting(['experimental_features' => 0]);
        $this->get($next)->assertNotFound();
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
            $this->assertStringContainsString(File::get(public_path('js/admin-experimental.js')), $bundle);
            $this->assertStringContainsString('window.settings.secure_path+"/next#/"', $bundle);
            $this->assertSame(1, substr_count($bundle, "customElements.define('xboard-operations'"));
            $this->assertStringContainsString(File::get(public_path('css/admin-experimental.css')), $style);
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
                $this->assertStringContainsString('experimental_features: ' . json_encode($enabled), $html);
                $this->assertStringContainsString('src="/assets/admin/' . $entry['file'] . '"', $html);
                $this->assertStringContainsString('href="/assets/admin/' . $entry['css'][0] . '"', $html);
                $this->assertStringNotContainsString('admin-experimental.js', $html);
                $this->assertStringNotContainsString('admin-experimental.css', $html);
            }
        } finally {
            app()->usePublicPath($original);
            File::deleteDirectory($temp);
        }
    }
}
