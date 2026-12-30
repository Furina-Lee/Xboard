<?php

namespace Tests\Feature\Subscribe;

use App\Http\Controllers\V1\Client\ClientController;
use App\Models\SubscribeTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class TemplateEditingTest extends TestCase
{
    use RefreshDatabase;

    private function adminUrl(): string
    {
        Queue::fake();
        $this->actingAs(User::create([
            'email' => 'editor@example.test', 'password' => 'test', 'uuid' => 'example-admin',
            'token' => 'sample', 'is_admin' => true, 'banned' => false,
        ]), 'sanctum');
        return dirname(route('admin-theme.index', [], false));
    }

    public static function invalid(): array
    {
        return [
            'invalid JSON' => ['singbox', '{"outbounds":'],
            'wrong JSON shape' => ['singbox', '{"outbounds":"missing"}'],
            'broken selector' => ['singbox', '{"outbounds":[{"type":"selector","outbounds":"all"}]}'],
            'bad YAML' => ['clash', 'proxy-groups: ['],
            'bad rules' => ['clashmeta', 'rules: broken'],
            'invalid proxy list' => ['stash', "proxy-groups:\n  - name: demo\n    proxies: wrong"],
            'empty INI' => ['surfboard', '   '],
            'empty JSON' => ['singbox', ''],
        ];
    }

    #[DataProvider('invalid')]
    public function test_invalid_templates_cannot_replace_saved_settings(string $name, string $content): void
    {
        $base = $this->adminUrl();
        $original = SubscribeTemplate::getContent($name);
        $key = 'subscribe_template_' . $name;
        admin_setting(['app_name' => 'Before']);
        $this->postJson("$base/config/save", ['app_name' => 'After', $key => $content])
            ->assertUnprocessable();
        $this->assertSame($original, SubscribeTemplate::getContent($name));
        $this->assertSame('Before', admin_setting('app_name'));
    }

    public function test_minimal_sing_box_without_custom_routing_can_be_downloaded(): void
    {
        $base = $this->adminUrl();
        $content = '{"outbounds":[{"type":"direct","tag":"local"}]}';
        $this->postJson("$base/config/save", ['subscribe_template_singbox' => $content])->assertOk();
        $reply = $this->render('sing-box/1.14.0');
        $this->assertSame('local', json_decode($reply, true, flags: JSON_THROW_ON_ERROR)['outbounds'][0]['tag']);
    }

    public function test_yaml_templates_accept_omitted_empty_lists_and_preserve_custom_keys(): void
    {
        $base = $this->adminUrl();
        $content = "mixed-port: 7890\nproxy-groups:\n  - name: QA\n    type: select";
        foreach (['clash' => 'Clash/1.0', 'clashmeta' => 'Clash.Meta/1.0', 'stash' => 'Stash/2.4.0'] as $name => $agent) {
            $this->postJson("$base/config/save", ['subscribe_template_' . $name => $content])->assertOk();
            $config = Yaml::parse($this->render($agent));
            $this->assertSame(7890, $config['mixed-port']);
            $this->assertIsArray($config['proxy-groups']);
            $this->assertIsArray($config['proxies']);
        }
    }

    public function test_admin_changes_to_loon_and_user_agent_rules_round_trip_without_overwriting_other_protocols(): void
    {
        $base = $this->adminUrl();
        $old = SubscribeTemplate::getContent('clash');
        $template = "[Proxy]\n{{PROXIES}}\n[Proxy Group]\nMain = select,{{PROXY_NAMES}}\n[Rule]\nFINAL,Main";
        $rules = "example=clash\nexample-plus=singbox";
        $this->postJson("$base/config/save", [
            'loon_full_config_enable' => true, 'default_remind_traffic' => false,
            'subscribe_ua_rules' => $rules, 'subscribe_template_loon' => $template,
        ])->assertOk();
        $this->getJson("$base/config/fetch")->assertOk()
            ->assertJsonPath('data.subscribe.default_remind_traffic', false)
            ->assertJsonPath('data.subscribe.loon_full_config_enable', true)
            ->assertJsonPath('data.subscribe_ua.rules', $rules)
            ->assertJsonPath('data.subscribe_template.subscribe_template_loon', $template);
        $this->assertSame($old, SubscribeTemplate::getContent('clash'));
        $content = $this->render('Loon/3.0');
        $this->assertStringContainsString('Main = select,DIRECT', $content);
        $this->assertStringNotContainsString('{{PROXIES}}', $content);
        $this->assertArrayHasKey('outbounds', json_decode($this->render('example-plus/2'), true, flags: JSON_THROW_ON_ERROR));
        $this->postJson("$base/config/save", ['subscribe_template_loon' => "[Rule]\n{{PROXIES}}"])->assertUnprocessable();
        $this->assertSame($template, SubscribeTemplate::getContent('loon'));
        $this->postJson("$base/config/save", ['subscribe_ua_rules' => ''])->assertOk();
        $this->getJson("$base/config/fetch")->assertJsonPath('data.subscribe_ua.rules', '');
    }

    private function render(string $client): string
    {
        $request = Request::create('https://subscription.example.test/');
        $request->headers->set('User-Agent', $client);
        $user = new User(['uuid' => 'test', 'u' => 0, 'd' => 0, 'transfer_enable' => 1024]);
        return app(ClientController::class)->doSubscribe($request, $user, [])->getContent();
    }
}
