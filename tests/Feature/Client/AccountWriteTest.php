<?php

namespace Tests\Feature\Client;

use App\Exceptions\ApiException;
use App\Jobs\SendEmailJob;
use App\Models\InviteCode;
use App\Models\User;
use App\Services\AuthService;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

final class AccountWriteTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        admin_setting(['login_with_mail_link_enable' => 1, 'captcha_enable' => 0, 'email_whitelist_enable' => 0]);
        $this->member = User::create([
            'email' => 'member@example.test', 'password' => 'unused', 'token' => Helper::guid(),
            'uuid' => Helper::guid(true), 'transfer_enable' => 1024, 'expired_at' => null,
        ]);
    }

    public function test_missing_session_cannot_be_reported_as_a_successful_deletion(): void
    {
        $session = $this->member->createToken('device')->accessToken;
        $this->actingAs($this->member, 'sanctum');
        $url = '/api/v1/user/removeActiveSession';
        $this->postJson($url, [])->assertUnprocessable();
        $this->postJson($url, ['session_id' => $session->id])->assertOk()->assertJsonPath('data', true);
        $this->assertNull($session->fresh());
        $this->postJson($url, ['session_id' => $session->id])->assertNotFound()->assertJsonPath('status', 'fail');
    }

    public function test_cancelled_token_creation_does_not_return_an_unusable_session(): void
    {
        PersonalAccessToken::creating(static fn () => false);
        $this->expectException(ApiException::class);
        (new AuthService($this->member))->generateAuthData();
    }

    public static function rejectedCacheValues(): array
    {
        return [['all'], ['code']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('rejectedCacheValues')]
    public function test_failed_cache_writes_cannot_send_unusable_codes_or_return_a_login_url(string $mode): void
    {
        $payload = ['email' => $this->member->email];
        $store = new class extends ArrayStore {
            public array $allowed = [];

            public function put($key, $value, $seconds)
            {
                return in_array($key, $this->allowed, true) && parent::put($key, $value, $seconds);
            }
        };
        if ($mode === 'code') {
            $store->allowed = [
                CacheKey::get('LAST_SEND_EMAIL_VERIFY_TIMESTAMP', $this->member->email),
                CacheKey::get('LAST_SEND_LOGIN_WITH_MAIL_LINK_TIMESTAMP', $this->member->email),
            ];
        }
        Cache::extend('reject-writes', fn () => new Repository($store));
        config(['cache.default' => 'reject-writes', 'cache.stores.reject-writes.driver' => 'reject-writes']);
        $this->postJson('/api/v1/passport/comm/sendEmailVerify', $payload)->assertStatus(503)->assertJsonPath('status', 'fail');
        $this->assertNull(Cache::get(CacheKey::get('LAST_SEND_EMAIL_VERIFY_TIMESTAMP', $this->member->email)));
        $this->postJson('/api/v1/passport/auth/loginWithMailLink', $payload)->assertStatus(503)->assertJsonPath('status', 'fail');
        $this->assertNull(Cache::get(CacheKey::get('LAST_SEND_LOGIN_WITH_MAIL_LINK_TIMESTAMP', $this->member->email)));
        Queue::assertNotPushed(SendEmailJob::class);
        $this->actingAs($this->member, 'sanctum');
        $this->postJson('/api/v1/user/getQuickLoginUrl')->assertStatus(503)->assertJsonPath('status', 'fail');
    }

    public function test_reminder_changes_require_at_least_one_supported_field_and_allow_unchanged_values(): void
    {
        $this->actingAs($this->member, 'sanctum');
        $url = '/api/v1/user/update';
        $this->postJson($url, ['unsupported' => 1])->assertUnprocessable();
        $this->postJson($url, ['remind_traffic' => 0])->assertOk()->assertJsonPath('data', true);
        $this->postJson($url, ['remind_traffic' => 0])->assertOk()->assertJsonPath('data', true);
        $this->assertSame(0, (int) $this->member->refresh()->remind_traffic);
    }

    public function test_cancelled_invite_view_update_is_not_acknowledged(): void
    {
        $invite = new InviteCode();
        $invite->user_id = $this->member->id;
        $invite->code = 'TEST001';
        $invite->pv = 0;
        $invite->save();
        InviteCode::updating(static fn () => false);
        $this->postJson('/api/v1/passport/comm/pv', ['invite_code' => 'TEST001'])
            ->assertStatus(500)->assertJsonPath('status', 'fail');
        $this->assertSame(0, (int) $invite->refresh()->pv);
    }
}
