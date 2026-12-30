<?php

namespace Tests\Unit\Protocols;

use App\Protocols\SingBox;
use PHPUnit\Framework\TestCase;

class SingBoxRuleSetHttpClientTest extends TestCase
{
    private function config(array $ruleSets, array $route = []): array
    {
        return ['outbounds' => [['type' => 'direct', 'tag' => 'direct']], 'route' => array_merge(['rule_set' => $ruleSets], $route)];
    }

    public function test_download_detour_becomes_shared_http_client(): void
    {
        $out = SingBox::upgradeRuleSetDownloadDetour($this->config([
            ['tag' => 'geosite-cn', 'type' => 'remote', 'url' => 'https://a/1.srs', 'download_detour' => 'proxy'],
            ['tag' => 'geoip-cn', 'type' => 'remote', 'url' => 'https://a/2.srs', 'download_detour' => 'proxy'],
        ]));

        $this->assertSame([['tag' => 'rule-set-download', 'detour' => 'proxy']], $out['http_clients']);
        $this->assertSame('rule-set-download', $out['route']['default_http_client']);
        foreach ($out['route']['rule_set'] as $ruleSet) {
            $this->assertArrayNotHasKey('download_detour', $ruleSet);
            $this->assertSame('rule-set-download', $ruleSet['http_client']);
        }
    }

    public function test_existing_http_client_is_preserved(): void
    {
        $config = $this->config([
            ['tag' => 'a', 'type' => 'remote', 'url' => 'https://a/a.srs', 'download_detour' => 'proxy', 'http_client' => 'mine'],
            ['tag' => 'local', 'type' => 'local', 'path' => 'local.srs'],
        ]);

        $out = SingBox::upgradeRuleSetDownloadDetour($config);

        $this->assertSame('mine', $out['route']['rule_set'][0]['http_client']);
        $this->assertArrayNotHasKey('download_detour', $out['route']['rule_set'][0]);
        $this->assertArrayNotHasKey('http_clients', $out);
        $this->assertSame($config['route']['rule_set'][1], $out['route']['rule_set'][1]);
    }
}
