<?php

namespace Tests\Unit\Console;

use App\Models\Server;
use App\Models\User;
use App\Support\Setting;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CheckExpiredCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            // Setting explicitly resolves the named 'redis' store.
            'cache.stores.redis' => ['driver' => 'array'],
        ]);
        Cache::forgetDriver('redis');
        $this->app->forgetInstance(Setting::class);
        Cache::flush();
        admin_setting([
            'expiry_remove_enable' => 1,
            'expiry_grace_seconds' => 60,
        ]);
    }

    public function test_it_removes_expired_users_from_online_nodes_and_deduplicates(): void
    {
        $user = $this->createUser(time() - 3600, 2);
        $server = $this->createServer();

        Cache::put("node_ws_alive:{$server->id}", true);
        Redis::shouldReceive('publish')->once()->with('node:push', $this->removalPayload($server, $user))->andReturn(1);

        $this->artisan('check:expired')
            ->expectsOutputToContain('1 notified')
            ->assertExitCode(0);

        $this->assertTrue(Cache::has($this->notifiedKey($user)));

        $this->artisan('check:expired')
            ->expectsOutputToContain('0 notified, 1 already notified')
            ->assertExitCode(0);
    }

    #[DataProvider('publishFailures')]
    public function test_it_retries_a_batch_after_a_publish_failure(bool $throws): void
    {
        $user = $this->createUser(time() - 3600, 2);
        $first = $this->createServer();
        $second = $this->createServer();

        Cache::put("node_ws_alive:{$first->id}", true);
        Cache::put("node_ws_alive:{$second->id}", true);

        Redis::shouldReceive('publish')->twice()->with('node:push', $this->removalPayload($first, $user))->andReturn(1);
        $failure = Redis::shouldReceive('publish')->once()->with('node:push', $this->removalPayload($second, $user));
        if ($throws) {
            $failure->andThrow(new \RuntimeException('Redis unavailable'));
        } else {
            $failure->andReturn(0);
        }
        Redis::shouldReceive('publish')->once()->with('node:push', $this->removalPayload($second, $user))->andReturn(1);

        $this->artisan('check:expired')->assertExitCode(0);
        $this->assertFalse(Cache::has($this->notifiedKey($user)));

        $this->artisan('check:expired')
            ->expectsOutputToContain('1 notified')
            ->assertExitCode(0);
        $this->assertTrue(Cache::has($this->notifiedKey($user)));

        $this->artisan('check:expired')
            ->expectsOutputToContain('0 notified, 1 already notified')
            ->assertExitCode(0);
    }

    public static function publishFailures(): array
    {
        return ['no subscribers' => [false], 'exception' => [true]];
    }

    public function test_dry_run_neither_publishes_nor_marks_users(): void
    {
        $user = $this->createUser(time() - 3600, 2);
        $server = $this->createServer();
        Cache::put("node_ws_alive:{$server->id}", true);
        Redis::shouldReceive('publish')->never();

        $this->artisan('check:expired', ['--dry-run' => true])
            ->expectsOutputToContain('would remove 1 user(s)')
            ->assertExitCode(0);
        $this->assertFalse(Cache::has($this->notifiedKey($user)));
    }

    public function test_it_ignores_active_users_and_users_without_group(): void
    {
        $active = $this->createUser(time() + 3600, 2);
        $withoutGroup = $this->createUser(time() - 3600, null);

        $this->artisan('check:expired')->assertExitCode(0);

        $this->assertFalse(Cache::has($this->notifiedKey($active)));
        $this->assertFalse(Cache::has($this->notifiedKey($withoutGroup)));
    }

    public function test_settings_can_disable_notifications_and_set_zero_grace(): void
    {
        $admin = $this->createUser(time() + 3600, null);
        $admin->update(['is_admin' => 1]);
        $this->actingAs($admin, 'sanctum');
        $url = dirname(route('admin-theme.index', [], false)) . '/config';
        $this->getJson("$url/fetch?key=server")->assertOk()
            ->assertJsonPath('data.server.expiry_remove_enable', true)
            ->assertJsonPath('data.server.expiry_grace_seconds', 60);
        $this->postJson("$url/save", ['expiry_grace_seconds' => -1])->assertUnprocessable();
        $this->postJson("$url/save", ['expiry_remove_enable' => false, 'expiry_grace_seconds' => 0])->assertOk();
        $this->getJson("$url/fetch?key=server")->assertOk()
            ->assertJsonPath('data.server.expiry_remove_enable', false)
            ->assertJsonPath('data.server.expiry_grace_seconds', 0);

        $this->freezeSecond();
        $server = $this->createServer();
        $user = $this->createUser(now()->timestamp, 2);
        Cache::put("node_ws_alive:{$server->id}", true);
        Redis::shouldReceive('publish')->once()->with('node:push', $this->removalPayload($server, $user))->andReturn(1);
        $this->artisan('check:expired')->expectsOutputToContain('disabled')->assertSuccessful();
        $this->assertFalse(Cache::has($this->notifiedKey($user)));
        $this->postJson("$url/save", ['expiry_remove_enable' => true])->assertOk();
        $this->artisan('check:expired')->expectsOutputToContain('1 notified')->assertSuccessful();
    }

    public function test_offline_group_is_retried_and_renewals_are_respected(): void
    {
        $this->freezeSecond();
        $user = $this->createUser(now()->timestamp - 59, 2);
        $renewed = $this->createUser(now()->timestamp - 600, 2);
        $server = $this->createServer();
        $server->updateQuietly(['type' => 'mx', 'group_ids' => [2, '2']]);
        $disabled = $this->createServer();
        $disabled->updateQuietly(['enabled' => false]);
        Cache::put("node_ws_alive:{$disabled->id}", true);
        $this->artisan('check:expired')->assertSuccessful();
        $this->assertFalse(Cache::has('expiry_checked:2'));
        $renewed->updateQuietly(['expired_at' => now()->addDay()->timestamp]);
        Cache::put("node_ws_alive:{$server->id}", true);
        Redis::shouldReceive('publish')->once()->with('node:push', $this->removalPayload($server, $user))->andReturn(1);
        $this->artisan('check:expired')->expectsOutputToContain('0 notified')->assertSuccessful();
        $this->travel(1)->seconds();
        $this->artisan('check:expired')->expectsOutputToContain('1 notified')->assertSuccessful();
        $this->assertTrue(Cache::has($this->notifiedKey($user)));
        $this->assertFalse(Cache::has($this->notifiedKey($renewed)));
    }

    public function test_only_failed_batches_are_republished_after_partial_success(): void
    {
        $server = $this->createServer();
        $example = $this->createUser(time() - 600, 2);
        $rows = [];
        for ($i = 0; $i < 500; $i++) {
            $rows[] = [
                'email' => "batch{$i}@example.com", 'password' => 'fixture', 'uuid' => Helper::guid(true),
                'token' => Helper::guid(true), 'group_id' => 2, 'expired_at' => $example->expired_at,
                'created_at' => time(), 'updated_at' => time(),
            ];
        }
        foreach (array_chunk($rows, 100) as $part) {
            User::insert($part);
        }
        Cache::put("node_ws_alive:{$server->id}", true);
        $published = [];
        Redis::shouldReceive('publish')->times(3)->andReturnUsing(function ($channel, $payload) use (&$published) {
            $published[] = array_column(json_decode($payload, true)['data']['users'], 'id');
            return count($published) === 2 ? 0 : 1;
        });
        $this->artisan('check:expired')->expectsOutputToContain('500 notified')->assertSuccessful();
        $this->assertFalse(Cache::has('expiry_checked:2'));
        $this->artisan('check:expired')->expectsOutputToContain('1 notified')->assertSuccessful();
        $this->assertTrue(Cache::has('expiry_checked:2'));
        $this->assertSame([500, 1, 1], array_map('count', $published));
        $this->assertSame($published[1], $published[2]);
        $this->assertCount(501, array_unique(array_merge(...$published)));
    }

    private function createUser(int $expiredAt, ?int $groupId): User
    {
        return User::query()->create([
            'email' => 'user' . uniqid() . '@example.com',
            'password' => 'fixture',
            'uuid' => Helper::guid(true),
            'token' => Helper::guid(true),
            'group_id' => $groupId,
            'expired_at' => $expiredAt,
            'transfer_enable' => 1073741824,
            'u' => 0,
            'd' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    private function createServer(): Server
    {
        return Server::query()->create([
            'type' => 'vmess',
            'name' => 'test-node',
            'rate' => 1,
            'host' => '127.0.0.1',
            'port' => '443',
            'server_port' => 443,
            'group_ids' => ['2'],
            'show' => true,
            'enabled' => true,
        ]);
    }

    private function removalPayload(Server $server, User $user): string
    {
        return json_encode([
            'node_id' => $server->id,
            'event' => 'sync.user.delta',
            'data' => ['action' => 'remove', 'users' => [['id' => $user->id]]],
        ], JSON_THROW_ON_ERROR);
    }

    private function notifiedKey(User $user): string
    {
        return 'expiry_removed:' . $user->id . ':' . $user->expired_at;
    }
}
