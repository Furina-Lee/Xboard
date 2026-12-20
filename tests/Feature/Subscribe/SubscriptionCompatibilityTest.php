<?php

namespace Tests\Feature\Subscribe;

use App\Http\Controllers\V1\Client\ClientController;
use App\Models\SubscribeTemplate;
use App\Models\User;
use App\Protocols\Surge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class SubscriptionCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_surge_only_includes_the_password_for_enabled_salamander_on_hysteria_2(): void
    {
        $render = static fn (array $obfs, int $version = 2) => Surge::buildHysteria('user-uuid', [
            'name' => 'hy2', 'host' => 'node.example.test', 'port' => 443,
            'protocol_settings' => [
                'version' => $version,
                'tls' => ['server_name' => 'node.example.test'],
                'obfs' => $obfs,
            ],
        ]);

        $enabled = ['open' => true, 'password' => 'obfs-secret'];
        $base = $render([]);
        $this->assertStringContainsString('password=user-uuid', $base);
        $this->assertStringNotContainsString('salamander-password', $base);
        $this->assertStringContainsString(',salamander-password=obfs-secret', $render($enabled));
        $this->assertSame($render($enabled), $render(['type' => 'salamander'] + $enabled));
        $this->assertSame($base, $render(['open' => false] + $enabled));
        $this->assertSame($base, $render(['type' => 'gecko'] + $enabled));
        $this->assertSame($base, $render(['open' => true, 'password' => '']));
        $this->assertSame('', $render($enabled, 1));
    }

    public function test_sing_box_uses_the_reported_core_version_for_remote_rule_sets(): void
    {
        $old = $this->ruleSets('sing-box/1.13.21');
        $this->assertNotEmpty($old);
        $this->assertArrayHasKey('download_detour', $old[0]);
        $this->assertSame($old, $this->ruleSets('sing-box'));
        $this->assertSame($old, $this->ruleSets('Hiddify/3.0.0'));
        $this->assertSame($old, $this->ruleSets('SFM/2.0 (sing-box 1.13.21; language en)'));

        $expected = array_map(static function (array $rule): array {
            $rule['http_client'] = ['detour' => $rule['download_detour']];
            unset($rule['download_detour']);
            return $rule;
        }, $old);
        $this->assertSame($expected, $this->ruleSets('sing-box/1.14.0'));
        $this->assertSame($expected, $this->ruleSets('SFI (sing-box 1.14.3; language zh_CN)'));
        $this->assertSame($expected, $this->ruleSets('Hiddify/3.0.0 (sing-box/1.15.0)'));
        $this->assertSame($old, $this->ruleSets('sing-box/1.13.21'));
    }

    public function test_sing_box_flag_uses_the_user_agent_only_when_the_flag_has_no_version(): void
    {
        $old = $this->ruleSets('sing-box/1.13.21');
        $new = $this->ruleSets('sing-box/1.14.0');
        $this->assertSame($new, $this->ruleSets('SFI (sing-box 1.14.3; language en)', 'sing-box'));
        $this->assertSame($old, $this->ruleSets('UnknownClient/4.0', 'sing-box'));
        $this->assertSame($old, $this->ruleSets('sing-box/1.14.3', 'sing-box/1.13.21'));
        $this->assertSame($new, $this->ruleSets('sing-box/1.13.21', 'sing-box/1.14.0'));
    }

    public function test_sing_box_keeps_custom_http_clients_and_local_rules(): void
    {
        $rules = [
            ['type' => 'remote', 'tag' => 'remote-a', 'http_client' => 'custom-client'],
            ['type' => 'remote', 'tag' => 'remote-b', 'http_client' => ['detour' => 'other']],
            ['type' => 'local', 'tag' => 'local', 'path' => 'local.srs'],
        ];
        $template = $rules;
        $template[0]['download_detour'] = $template[1]['download_detour'] = 'old';
        SubscribeTemplate::setContent('singbox', json_encode([
            'outbounds' => [], 'route' => ['rules' => [], 'rule_set' => $template],
        ], JSON_THROW_ON_ERROR));

        $this->assertSame($rules, $this->ruleSets('sing-box/1.14.0'));
    }

    private function ruleSets(string $agent, ?string $flag = null): array
    {
        $request = Request::create('https://subscription.example.test/', 'GET', $flag === null ? [] : ['flag' => $flag]);
        $request->headers->set('User-Agent', $agent);
        $user = new User(['uuid' => 'test', 'u' => 0, 'd' => 0, 'transfer_enable' => 1024]);
        $response = app(ClientController::class)->doSubscribe($request, $user, []);
        return $response->getData(true)['route']['rule_set'];
    }
}
