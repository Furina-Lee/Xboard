<?php

namespace Tests\Unit\Services;

use App\Services\Plugin\PluginConfigService;
use App\Services\Plugin\PluginManager;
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
}
