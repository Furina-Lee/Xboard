<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class MxExpiryPullTest extends TestCase
{
    use RefreshDatabase;

    public static function endpoints(): array
    {
        return [
            'standalone' => ['/api/v1/server/UniProxy/user', false],
            'machine' => ['/api/v2/server/user', true],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_conditional_user_pull_tracks_expiry_and_renewal(string $endpoint, bool $machineMode): void
    {
        $this->freezeSecond();
        admin_setting(['server_token' => 'standalone-fixture', 'server_ws_enable' => 0]);
        $machine = $machineMode ? ServerMachine::create([
            'name' => 'MX', 'token' => 'machine-fixture', 'is_active' => true,
        ]) : null;
        $node = Server::create([
            'machine_id' => $machine?->id, 'type' => Server::TYPE_MX, 'name' => 'MX',
            'host' => 'edge.example.com', 'port' => 443, 'server_port' => 21411,
            'group_ids' => ['1'], 'rate' => 1, 'enabled' => true, 'show' => true,
        ]);
        $auth = ['node_id' => $node->id, 'node_type' => Server::TYPE_MX, 'token' => $machine?->token ?? 'standalone-fixture'];
        if ($machine) {
            $auth['machine_id'] = $machine->id;
        }
        $url = $endpoint . '?' . http_build_query($auth);
        $expires = now()->addMinute();
        $term = $this->createUser('term', $expires->timestamp);
        $permanent = $this->createUser('permanent', null);
        $both = [$term->uuid, $permanent->uuid];

        $first = $this->getJson($url)->assertOk()->assertHeader('ETag');
        $this->assertEqualsCanonicalizing($both, array_column($first->json('users'), 'uuid'));
        $etag = $first->headers->get('ETag');
        $this->travelTo($expires->copy()->subSecond());
        $this->getJson($url, ['If-None-Match' => $etag])->assertNotModified();

        // No user save or scheduled job runs when the clock reaches the expiry boundary.
        $this->travelTo($expires);
        $expired = $this->getJson($url, ['If-None-Match' => $etag])->assertOk()->assertHeader('ETag')
            ->assertJsonCount(1, 'users')->assertJsonPath('users.0.uuid', $permanent->uuid);
        $afterExpiry = $expired->headers->get('ETag');
        $this->assertNotSame($etag, $afterExpiry);
        $this->getJson($url, ['If-None-Match' => $afterExpiry])->assertNotModified();

        $term->update(['expired_at' => now()->addDay()->timestamp]);
        $renewed = $this->getJson($url, ['If-None-Match' => $afterExpiry])->assertOk()->assertHeader('ETag');
        $this->assertNotSame($afterExpiry, $renewed->headers->get('ETag'));
        $this->assertEqualsCanonicalizing($both, array_column($renewed->json('users'), 'uuid'));
    }

    private function createUser(string $name, ?int $expires): User
    {
        return User::create([
            'email' => $name . '@example.com', 'password' => 'test', 'uuid' => 'mx-' . $name,
            'token' => str_repeat($name[0], 32), 'group_id' => 1, 'plan_id' => 1,
            'transfer_enable' => 1000, 'expired_at' => $expires, 'banned' => 0, 'u' => 0, 'd' => 0,
        ]);
    }
}
