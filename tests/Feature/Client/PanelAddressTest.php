<?php

namespace Tests\Feature\Client;

use App\Jobs\SendEmailJob;
use App\Models\User;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class PanelAddressTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
    }

    private function member(): User
    {
        return User::create([
            'email' => 'local@example.test', 'password' => 'unused', 'token' => Helper::guid(),
            'uuid' => Helper::guid(true), 'transfer_enable' => 1024, 'expired_at' => null,
        ]);
    }

    public function test_clearing_site_settings_does_not_leave_the_previous_origin_or_scheme_in_memory(): void
    {
        $user = $this->member();
        $this->actingAs($user, 'sanctum');
        admin_setting(['app_url' => 'https://previous.example.test/', 'force_https' => 1, 'subscribe_url' => '']);
        $this->getJson('http://internal.example.test/api/v1/user/getSubscribe')
            ->assertOk()->assertJsonPath('data.subscribe_url', fn ($url) => str_starts_with($url, 'https://previous.example.test/'));

        admin_setting(['app_url' => '', 'force_https' => 0]);
        foreach (['http://another.example.test:8080', 'https://panel.example.test'] as $origin) {
            $this->getJson("$origin/api/v1/guest/comm/config")->assertOk()->assertJsonPath('data.app_url', $origin);
            $this->getJson("$origin/api/v1/user/getSubscribe")->assertOk()
                ->assertJsonPath('data.subscribe_url', fn ($url) => str_starts_with($url, "$origin/"))
                ->assertJsonPath('data.loon_config_url', fn ($url) => str_starts_with($url, "$origin/"));
        }
        admin_setting(['force_https' => 1]);
        $this->getJson('http://proxy.example.test/api/v1/guest/comm/config')
            ->assertOk()->assertJsonPath('data.app_url', 'https://proxy.example.test');
    }

    public static function mailDomains(): iterable
    {
        yield 'request domain' => ['', 'https://panel.example.test:9443'];
        yield 'custom site path' => ['https://custom.example.test/app/', 'https://custom.example.test/app'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mailDomains')]
    public function test_interactive_emails_and_quick_login_use_the_same_normalized_site(string $site, string $expected): void
    {
        $user = $this->member();
        admin_setting([
            'app_url' => $site, 'login_with_mail_link_enable' => 1, 'captcha_enable' => 0,
            'email_whitelist_enable' => 0,
        ]);
        $origin = 'https://panel.example.test:9443/api/v1';
        $this->postJson("$origin/passport/comm/sendEmailVerify", ['email' => $user->email])->assertOk();
        $this->postJson("$origin/passport/auth/loginWithMailLink", ['email' => $user->email])->assertOk();
        $this->actingAs($user, 'sanctum');
        $quick = $this->postJson("$origin/user/getQuickLoginUrl")->assertOk()->json('data');
        $this->assertTrue(str_starts_with($quick, "$expected/#/login?verify="));

        // Process the mail only after switching hosts, like a background worker would.
        $this->getJson('https://another.example.test/api/v1/guest/comm/config')->assertOk();
        $messages = [];
        Mail::shouldReceive('send')->twice()->andReturnUsing(function ($view, $values) use (&$messages) {
            $messages[$view] = $values;
            return \Mockery::mock(\Illuminate\Mail\SentMessage::class);
        });
        Queue::assertPushed(SendEmailJob::class, 2);
        Queue::pushed(SendEmailJob::class)->each(fn ($job) => $job->handle());
        $this->assertSame($expected, $messages['mail.default.verify']['url']);
        $this->assertSame($expected, $messages['mail.default.mailLogin']['url']);
        $this->assertTrue(str_starts_with($messages['mail.default.mailLogin']['link'], "$expected/#/login?verify="));
    }

    public function test_subscription_host_lists_skip_blank_entries_and_preserve_explicit_hosts_and_templates(): void
    {
        $user = $this->member();
        $this->actingAs($user, 'sanctum');
        admin_setting(['app_url' => '', 'subscribe_url' => " , \n , , "]);
        $this->getJson('https://local.example.test/api/v1/user/getSubscribe')
            ->assertOk()->assertJsonPath('data.subscribe_url', fn ($url) => str_starts_with($url, 'https://local.example.test/'));
        foreach ([" , https://s[2-2].example.test/prefix/ , \n,", ['', ' https://s2.example.test/prefix/ ']] as $list) {
            admin_setting(['subscribe_url' => $list]);
            $this->assertStringStartsWith('https://s2.example.test/prefix/', Helper::getSubscribeUrl($user->token));
        }
        $this->assertStringStartsWith('https://other.example.test/', Helper::getSubscribeUrl($user->token, 'https://other.example.test/'));
    }

    public function test_mobile_app_configuration_uses_panel_settings_and_no_example_service_addresses(): void
    {
        $user = $this->member();
        $path = 'https://mobile.example.test/api/v2/client/app/getConfig?token=' . $user->token;
        $first = $this->getJson($path)->assertOk()
            ->assertJsonPath('data.app_info.app_url', 'https://mobile.example.test')
            ->assertJsonPath('data.security_config.is_captcha', 0)
            ->assertJsonPath('data.security_config.is_email_verify', 0)
            ->assertJsonPath('data.server_config.fallback_servers', [])
            ->assertJsonPath('data.features.enable_register', true);
        $this->assertStringNotContainsString('example.com/', $first->getContent());
        $hash = $first->json('data.config_hash');
        $this->travel(3)->seconds();
        $this->getJson($path)->assertOk()->assertJsonPath('data.config_hash', $hash);
        admin_setting([
            'app_url' => 'https://custom.example.test', 'stop_register' => 1,
            'email_whitelist_enable' => true, 'email_whitelist_suffix' => ['example.test'],
            'captcha_enable' => 1, 'email_verify' => 1, 'tos_url' => 'https://custom.example.test/terms',
        ]);
        $this->getJson('/api/v1/guest/comm/config')->assertOk()
            ->assertJsonPath('data.stop_register', 1)
            ->assertJsonPath('data.tos_url', 'https://custom.example.test/terms')
            ->assertJsonPath('data.app_url', 'https://custom.example.test');
        $this->getJson($path)->assertOk()
            ->assertJsonPath('data.app_info.app_url', 'https://custom.example.test')
            ->assertJsonPath('data.security_config.tos_url', 'https://custom.example.test/terms')
            ->assertJsonPath('data.features.enable_register', false)
            ->assertJsonPath('data.security_config.email_whitelist_suffix', 1)
            ->assertJsonPath('data.security_config.is_captcha', 1)
            ->assertJsonPath('data.security_config.is_email_verify', 1)
            ->assertJsonPath('data.config_hash', fn ($value) => $value !== $hash);
    }

    public function test_exact_unit_boundaries_in_subscription_names_and_user_exports(): void
    {
        foreach ([-1 => '0 B', 0 => '0 B', 1023 => '1023 B', 1024 => '1 KB',
            1024 ** 2 => '1 MB', 1024 ** 3 => '1 GB'] as $bytes => $expected) {
            $this->assertSame($expected, Helper::trafficConvert($bytes));
        }
    }

    public static function subscriptionFormats(): iterable
    {
        foreach (['clash', 'mihomo', 'stash', 'surge', 'surfboard'] as $client) {
            yield $client => [$client];
        }
    }

    public function test_surfboard_direct_rule_uses_the_configured_update_domain_even_on_another_panel_host(): void
    {
        $user = $this->member();
        $user->update(['group_id' => 1]);
        admin_setting(['subscribe_url' => 'https://updates.example.test:9443/a/']);
        $path = route('client.subscribe', ['token' => $user->token, 'flag' => 'surfboard'], false);
        $text = $this->get('https://portal.example.test' . $path)->assertOk()->getContent();
        $this->assertTrue(str_starts_with($text, '#!MANAGED-CONFIG https://updates.example.test:9443/a/'));
        $this->assertTrue(str_contains($text, 'DOMAIN,updates.example.test,DIRECT'));
        $this->assertFalse(str_contains($text, 'DOMAIN,portal.example.test,DIRECT'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('subscriptionFormats')]
    public function test_subscription_domain_rules_exclude_ports_but_links_keep_them(string $client): void
    {
        $user = $this->member();
        $user->update(['group_id' => 1]);
        admin_setting(['app_url' => '', 'subscribe_url' => '']);
        $origin = 'https://plans.example.test:8443';
        $path = route('client.subscribe', ['token' => $user->token, 'flag' => $client], false);
        $response = $this->get($origin . $path)->assertOk();
        $text = $response->getContent();
        $this->assertTrue(str_contains($text, 'DOMAIN,plans.example.test,DIRECT'), "Bad domain rule for $client");
        $this->assertFalse(str_contains($text, 'DOMAIN,plans.example.test:8443,'));
        if (in_array($client, ['surge', 'surfboard'], true)) {
            $this->assertTrue(str_contains($text, "#!MANAGED-CONFIG $origin/"));
        } elseif ($client === 'clash') {
            $response->assertHeader('profile-web-page-url', $origin);
        }
    }
}
