<?php

namespace Tests\Unit\Services;

use App\Services\UpdateService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

final class VersionResolutionTest extends TestCase
{
    public function test_release_number_and_source_archives_never_run_git_commands(): void
    {
        Http::preventStrayRequests();
        Process::fake();
        config(['app.version' => '716']);
        $service = new UpdateService();
        $service->updateVersionCache();
        $this->assertSame('716', $service->getCurrentVersion());
        $this->assertSame('716', $service->checkForUpdates()['current_version']);

        $original = base_path();
        $this->app->setBasePath(storage_path('framework'));
        try {
            config(['app.version' => '1.0.0']);
            $service->updateVersionCache();
            $this->assertStringEndsWith('-unknown', $service->getCurrentVersion());
            $this->assertFalse($service->checkForUpdates()['is_local_newer']);
            Process::assertNothingRan();
        } finally {
            $this->app->setBasePath($original);
        }
    }

    public function test_version_lookup_only_reads_the_project_checkout_and_reuses_cached_values(): void
    {
        $original = base_path();
        $dir = storage_path('framework/version test ' . bin2hex(random_bytes(6)));
        mkdir($dir);
        mkdir($dir . '/.git');
        $this->app->setBasePath($dir);
        try {
            config(['app.version' => '1.0.0']);
            $hash = str_repeat('a', 40);
            Process::fake(fn ($p) => Process::result($p->command[1] === 'log' ? "20261001:{$hash}" : $hash));
            $service = new UpdateService();
            $service->updateVersionCache();
            $this->assertSame('20261001-aaaaaaa', $service->getCurrentVersion());
            Cache::forget(UpdateService::CACHE_VERSION);
            $this->assertSame('20261001-aaaaaaa', $service->getCurrentVersion());
            $this->assertSame('20261001-aaaaaaa', $service->getCurrentVersion());
            Cache::put(UpdateService::CACHE_UPDATE_INFO, ['has_update' => false, 'current_version' => 'cached']);
            $this->assertSame('cached', $service->getCachedUpdateInfo()['current_version']);
            Process::assertRanTimes(fn ($p) => $p->path === $dir && $p->command === ['git', 'rev-parse', 'HEAD'], 1);
            Process::assertRanTimes(fn ($p) => $p->path === $dir && $p->command[1] === 'log', 1);
            Process::assertRanTimes(fn () => true, 2);
        } finally {
            $this->app->setBasePath($original);
            rmdir($dir . '/.git');
            rmdir($dir);
        }
    }
}
