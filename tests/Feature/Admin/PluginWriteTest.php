<?php

namespace Tests\Feature\Admin;

use App\Exceptions\ApiException;
use App\Models\Plugin;
use App\Models\User;
use App\Services\Plugin\AbstractPlugin;
use App\Services\Plugin\PluginManager;
use App\Support\SecretFields;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

class PluginWriteTest extends TestCase
{
    use RefreshDatabase;

    private const CODE = 'write_fixture';
    private string $root;
    private string $url;
    private PluginManager $manager;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->root = sys_get_temp_dir() . '/xboard-write-' . bin2hex(random_bytes(8));
        $this->manager = new class($this->root) extends PluginManager {
            public function __construct(string $root)
            {
                $this->corePluginPath = $root . '/core';
                $this->pluginPath = $root . '/plugins';
            }

            protected function loadPlugin(string $pluginCode): ?AbstractPlugin
            {
                return new class($pluginCode) extends AbstractPlugin {};
            }
        };
        $this->app->instance(PluginManager::class, $this->manager);
        $dir = $this->manager->getUserPluginPath(self::CODE);
        File::makeDirectory($dir, 0755, true);
        File::put($dir . '/config.json', $this->config('1.0.0'));
        File::put($dir . '/Plugin.php', '<?php // original');
        $this->actingAs(User::create([
            'email' => 'admin@example.test', 'uuid' => 'plugin', 'token' => 'plugin',
            'password' => 'test', 'is_admin' => true,
        ]), 'sanctum');
        $this->url = dirname(route('admin-theme.index', [], false)) . '/plugin';
    }

    protected function tearDown(): void
    {
        if (isset($this->root) && File::isDirectory($this->root)) {
            File::deleteDirectory($this->root);
        }
        parent::tearDown();
    }

    private function config(string $version): string
    {
        return json_encode([
            'code' => self::CODE, 'name' => 'Write fixture', 'version' => $version,
            'author' => 'Panel', 'description' => 'Test plugin', 'type' => 'feature',
            'config' => [
                'title' => ['type' => 'string', 'default' => 'Original'],
                'api_key' => ['type' => 'password', 'default' => 'fixture-only'],
                'manage' => ['type' => 'button', 'label' => 'Manage'],
            ],
        ], JSON_THROW_ON_ERROR);
    }

    public static function missingRows(): iterable
    {
        yield ['config', ['config' => ['title' => 'Updated']]];
        yield ['enable', []];
        yield ['disable', []];
    }

    #[DataProvider('missingRows')]
    public function test_plugin_actions_without_an_installation_are_rejected(string $path, array $payload): void
    {
        $this->postJson("$this->url/$path", ['code' => self::CODE] + $payload)->assertStatus(400);
        $this->assertFalse(Plugin::where('code', self::CODE)->exists());
    }

    public function test_a_false_return_from_a_plugin_service_is_not_a_successful_response(): void
    {
        $manager = \Mockery::mock(PluginManager::class)->makePartial();
        $manager->shouldReceive('install')->once()->with(self::CODE)->andReturn(false);
        $this->app->instance(PluginManager::class, $manager);
        $this->postJson("$this->url/install", ['code' => self::CODE])->assertStatus(500)->assertJsonPath('status', 'fail');
    }

    public function test_cancelling_plugin_install_does_not_publish_a_success_message(): void
    {
        Plugin::creating(static fn () => false);
        $this->postJson("$this->url/install", ['code' => self::CODE])->assertStatus(400);
        $this->assertFalse(Plugin::where('code', self::CODE)->exists());
    }

    public function test_config_edit_handles_an_unchanged_submission_and_a_veto_without_losing_secrets(): void
    {
        $this->manager->install(self::CODE);
        $input = ['code' => self::CODE, 'config' => ['title' => 'Updated', 'api_key' => SecretFields::MASK]];
        $cache = 'plugin_config_' . self::CODE;
        Cache::put($cache, ['title' => 'Old'], 300);
        $this->postJson("$this->url/config", $input)->assertOk();
        $this->assertFalse(Cache::has($cache));
        $this->postJson("$this->url/config", $input)->assertOk();
        $this->postJson("$this->url/config", ['code' => self::CODE, 'config' => ['stale_field' => 1]])->assertStatus(400);
        Plugin::updating(static fn () => false);
        $input['config']['title'] = 'Cancelled';
        $this->postJson("$this->url/config", $input)->assertStatus(400);
        $saved = json_decode(Plugin::where('code', self::CODE)->value('config'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['title' => 'Updated', 'api_key' => 'fixture-only'], $saved);
    }

    public function test_rejected_plugin_state_changes_keep_the_registration(): void
    {
        $this->manager->install(self::CODE);
        $input = ['code' => self::CODE];
        Plugin::updating(static fn () => false);
        Plugin::deleting(static fn () => false);
        $this->postJson("$this->url/enable", $input)->assertStatus(400);
        $this->assertFalse(Plugin::where('code', self::CODE)->firstOrFail()->is_enabled);
        $this->postJson("$this->url/uninstall", $input)->assertStatus(400);
        $this->assertTrue(Plugin::where('code', self::CODE)->exists());
    }

    private function upgradePackage(): UploadedFile
    {
        $zip = new ZipArchive();
        $archive = $this->root . '/package.zip';
        $this->assertTrue($zip->open($archive, ZipArchive::CREATE));
        $zip->addFromString('WriteFixture/config.json', $this->config('1.1.0'));
        $zip->addFromString('WriteFixture/Plugin.php', '<?php // updated');
        $this->assertTrue($zip->close());
        return new UploadedFile($archive, 'package.zip', 'application/zip', null, true);
    }

    public static function enabledStates(): array
    {
        return [[true], [false]];
    }

    #[DataProvider('enabledStates')]
    public function test_successful_upgrade_keeps_the_previous_enabled_state(bool $enabled): void
    {
        $this->manager->install(self::CODE);
        if ($enabled) {
            $this->manager->enable(self::CODE);
        }
        $this->assertTrue($this->manager->upload($this->upgradePackage()));
        $row = Plugin::where('code', self::CODE)->firstOrFail();
        $this->assertSame('1.1.0', $row->version);
        $this->assertSame($enabled, $row->is_enabled);
        $this->assertSame('<?php // updated', File::get($this->manager->getUserPluginPath(self::CODE) . '/Plugin.php'));
        $this->assertSame([], glob($this->root . '/plugins/.xb-*'));
        $this->assertTrue($this->manager->delete(self::CODE));
        $this->assertDirectoryDoesNotExist($this->manager->getUserPluginPath(self::CODE));
        $this->assertFalse(Plugin::where('code', self::CODE)->exists());
    }

    public function test_rejected_upgrade_restores_package_files_version_and_enabled_flag(): void
    {
        $this->manager->install(self::CODE);
        $this->manager->enable(self::CODE);
        Plugin::updating(static fn (Plugin $plugin) => !$plugin->isDirty('version'));
        $exception = null;
        try {
            $this->manager->upload($this->upgradePackage());
        } catch (ApiException $error) {
            $exception = $error;
        }
        $this->assertSame('保存插件版本失败', $exception?->getMessage());
        $row = Plugin::where('code', self::CODE)->firstOrFail();
        $this->assertSame('1.0.0', $row->version);
        $this->assertTrue($row->is_enabled);
        $this->assertSame('<?php // original', File::get($this->manager->getUserPluginPath(self::CODE) . '/Plugin.php'));
        $this->assertSame([], glob($this->root . '/plugins/.xb-*'));
    }
}
