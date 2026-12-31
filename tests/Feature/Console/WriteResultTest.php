<?php

namespace Tests\Feature\Console;

use App\Console\Commands\MigrateFromV2b;
use App\Console\Commands\XboardRollback;
use App\Models\Setting;
use App\Models\User;
use App\Services\UpdateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\TestCase;

class WriteResultTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        Process::preventStrayProcesses();
    }

    public function test_reset_command_never_claims_success_for_a_rejected_user(): void
    {
        $user = User::create(['email' => 'reset@example.test', 'password' => 'test', 'uuid' => 'before', 'token' => 'before']);
        $originalToken = $user->refresh()->token;
        User::updating(static fn () => false);
        $this->artisan('reset:user')->expectsConfirmation('确定要重置所有用户安全信息吗？', 'yes')
            ->doesntExpectOutput("已重置用户{$user->email}的安全信息")->assertFailed();
        $this->assertSame($originalToken, $user->refresh()->token);
    }

    public function test_database_backup_rejects_an_unsupported_driver_and_an_unconfigured_upload(): void
    {
        $driver = config('database.default');
        try {
            config(['database.default' => 'unsupported', 'cloud_storage.google_cloud.key_file' => null]);
            $this->artisan('backup:database')->assertFailed();
            $this->artisan('backup:database', ['upload' => 'yes'])->assertFailed();
        } finally {
            config(['database.default' => $driver]);
        }
    }

    public function test_rollback_propagates_its_child_exit_code(): void
    {
        Artisan::shouldReceive('call')->once()->with('migrate:rollback')->andReturn(1);
        Artisan::shouldReceive('output')->andReturn('Test error');
        $command = new XboardRollback();
        $command->setLaravel(app());
        $this->assertSame(1, (new CommandTester($command))->execute([]));
    }

    public function test_cancelled_setting_import_does_not_report_success_or_leave_half_a_form(): void
    {
        Artisan::shouldReceive('call')->with('config:clear')->once()->andReturn(0);
        Artisan::shouldReceive('call')->with('config:cache')->andReturn(0);
        config(['v2board' => ['first_test_setting' => 'one', 'second_test_setting' => 'two']]);
        Setting::creating(static fn (Setting $setting) => $setting->name !== 'second_test_setting');
        $command = new MigrateFromV2b();
        $command->setLaravel(app());
        $runner = new CommandTester($command);
        $this->assertSame(1, $runner->execute(['version' => 'config']));
        $this->assertStringNotContainsString('迁移成功', $runner->getDisplay());
        $this->assertFalse(Setting::whereIn('name', ['first_test_setting', 'second_test_setting'])->exists());
    }

    public static function processSteps(): iterable
    {
        foreach (['backup', 'fetch', 'checkout', 'dependencies', 'migrate', 'config', 'cache', 'views', 'routes'] as $i => $step) {
            yield $step => [$i + 1];
        }
        yield 'octane stop' => [11];
        yield 'all successful' => [null];
    }

    #[DataProvider('processSteps')]
    public function test_update_commands_are_fake_and_failure_stops_the_sequence(?int $failAt): void
    {
        config(['octane.server' => 'swoole']);
        $calls = 0;
        // No actual commands, update markers, network or modifications to the checkout.
        Process::fake(function () use (&$calls, $failAt) {
            $calls++;
            return Process::result('Octane server is running', '', $calls === $failAt ? 1 : 0);
        });
        $update = new class extends UpdateService {
            public function checkForUpdates(): array
            {
                return [
                    'is_local_newer' => false, 'has_update' => true, 'update_logs' => [],
                    'current_version' => 'a', 'latest_version' => 'b', 'author' => 'test', 'published_at' => null,
                ];
            }

            public function updateVersionCache(): void {}
            protected function createUpdateFlag(): void {}
        };
        $result = $update->executeUpdate();
        $this->assertSame($failAt === null, $result['success']);
        $this->assertSame($failAt ?? 11, $calls);
        $this->assertFalse(Cache::has(UpdateService::CACHE_UPDATE_LOCK));
    }

    public function test_an_incomplete_update_marker_is_not_a_successful_write(): void
    {
        File::shouldReceive('put')->once()->andReturn(1);
        $service = new class extends UpdateService {
            public function writeMarker(): void { $this->createUpdateFlag(); }
        };
        $this->expectException(\Exception::class);
        $service->writeMarker();
    }
}
