<?php

namespace Tests\Feature;

use App\Console\Commands\XboardInstall;
use App\Console\Commands\XboardUpdate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\TestCase;

final class PanelMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    private function runUpdate(int $status): CommandTester
    {
        config(['app.version' => '999', 'queue.default' => 'sync']);
        Http::preventStrayRequests();
        $kernel = Artisan::getFacadeRoot();
        $update = new XboardUpdate();
        $update->setLaravel($this->app);
        $runner = new CommandTester($update);
        try {
            Artisan::shouldReceive('call')->once()->with('migrate', ['--force' => true])->andReturn($status);
            Artisan::shouldReceive('output')->once()->andReturn('migration result');
            $runner->execute([], ['interactive' => false]);
            return $runner;
        } finally {
            Artisan::swap($kernel);
        }
    }

    public function test_failed_migration_stops_before_plugin_installation(): void
    {
        $update = $this->runUpdate(1);
        $this->assertSame(1, $update->getStatusCode());
        $this->assertStringNotContainsString('安装默认插件', $update->getDisplay());
        $this->assertStringNotContainsString('更新完毕', $update->getDisplay());
    }

    public function test_update_reports_missing_theme_and_does_not_claim_to_restart_a_sync_queue(): void
    {
        admin_setting(['frontend_theme' => 'NotInstalled']);
        $update = $this->runUpdate(0);
        $this->assertSame(0, $update->getStatusCode());
        $this->assertStringContainsString('主题资源刷新失败', $update->getDisplay());
        $this->assertStringNotContainsString('队列服务已重启', $update->getDisplay());
        $this->assertSame('NotInstalled', admin_setting('frontend_theme'));
    }

    public function test_install_configuration_updates_only_the_selected_keys_in_a_temporary_file(): void
    {
        $file = tempnam(storage_path('framework'), 'panel-config-');
        $this->assertNotFalse($file);
        $path = $this->app->environmentPath();
        $name = $this->app->environmentFile();
        try {
            file_put_contents($file, "DB_CONNECTION=mysql\nOLD_DB_CONNECTION=mysql\nINSTALLED=false\n");
            $this->app->useEnvironmentPath(dirname($file))->loadEnvironmentFrom(basename($file));
            $save = new \ReflectionMethod(XboardInstall::class, 'saveToEnv');
            $save->invoke(new XboardInstall(), [
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => '.docker/.data/database.sqlite',
                'INSTALLED' => true,
            ]);
            $values = \Dotenv\Dotenv::parse(file_get_contents($file));
            $this->assertSame('mysql', $values['OLD_DB_CONNECTION']);
            $this->assertSame('sqlite', $values['DB_CONNECTION']);
            $this->assertSame('.docker/.data/database.sqlite', $values['DB_DATABASE']);
            $this->assertSame('1', $values['INSTALLED']);
        } finally {
            $this->app->useEnvironmentPath($path)->loadEnvironmentFrom($name);
            unlink($file);
        }
    }
}
