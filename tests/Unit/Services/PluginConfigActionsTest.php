<?php

namespace Tests\Unit\Services;

use App\Services\Plugin\PluginConfigService;
use App\Services\Plugin\PluginManager;
use App\Support\Setting;
use Illuminate\Support\Facades\File;
use Mockery;
use Tests\TestCase;

final class PluginConfigActionsTest extends TestCase
{
    public function test_plugin_actions_are_normalized_with_relative_targets(): void
    {
        $directory = sys_get_temp_dir() . '/xboard-plugin-actions-' . bin2hex(random_bytes(6));
        File::makeDirectory($directory, 0755, true);

        try {
            File::put($directory . '/config.json', json_encode([
                'config' => [
                    'secret' => ['type' => 'string', 'label' => '密钥', 'default' => ''],
                    'test_button' => ['type' => 'button', 'label' => '测试连接', 'endpoint' => '/plugin/demo/test'],
                ],
                'custom_buttons' => [
                    ['id' => 'sync', 'label' => '同步', 'endpoint' => '/plugin/demo/sync', 'method' => 'POST', 'confirm' => '确认同步？'],
                    ['id' => 'docs', 'label' => '文档', 'href' => '/admin/plugin/demo/docs'],
                ],
            ], JSON_THROW_ON_ERROR));

            $manager = Mockery::mock(PluginManager::class);
            $manager->shouldReceive('getPluginPath')->with('demo')->andReturn($directory);
            $this->app->instance(PluginManager::class, $manager);
            $service = $this->app->make(PluginConfigService::class);

            $actions = $service->getActions('demo');

            $this->assertCount(3, $actions);
            $this->assertSame('sync', $actions[0]['id']);
            $this->assertSame('/plugin/demo/sync', $actions[0]['target']);
            $this->assertSame('POST', $actions[0]['method']);
            $this->assertSame('link', $actions[1]['kind']);
            $this->assertSame('/admin/plugin/demo/docs', $actions[1]['target']);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_conventional_admin_assets_are_discovered_with_the_plugin_script_id(): void
    {
        $directory = sys_get_temp_dir() . '/xboard-plugin-assets-' . bin2hex(random_bytes(6));
        File::makeDirectory($directory . '/resources/assets', 0755, true);

        try {
            File::put($directory . '/resources/assets/admin.js', "const script = document.getElementById('demo-admin-script');");
            File::put($directory . '/resources/assets/admin.css', '.demo { color: inherit; }');

            $manager = Mockery::mock(PluginManager::class);
            $manager->shouldReceive('getPluginPath')->with('demo')->andReturn($directory);
            $this->app->instance(PluginManager::class, $manager);
            $settings = Mockery::mock(Setting::class);
            $settings->shouldReceive('get')->with('frontend_admin_path')->andReturn(null);
            $settings->shouldReceive('get')->with('secure_path')->andReturn('admin');
            $this->app->instance(Setting::class, $settings);

            $assets = $this->app->make(PluginConfigService::class)->getAdminAssets('demo');

            $this->assertSame('/admin/plugin-assets/demo/admin.js', $assets['script']);
            $this->assertSame('/admin/plugin-assets/demo/admin.css', $assets['style']);
            $this->assertSame('demo-admin-script', $assets['script_id']);
            $this->assertSame('/api/v2/admin/plugin/demo', $assets['api_base']);
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
