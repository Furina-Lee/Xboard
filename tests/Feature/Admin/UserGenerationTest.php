<?php

namespace Tests\Feature\Admin;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class UserGenerationTest extends TestCase
{
    use RefreshDatabase;

    private string $url;
    private Plan $plan;
    private array $defaults = ['email_suffix' => 'example.test'];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        $this->url = dirname(route('admin-theme.index', [], false)) . '/user/generate';
        $this->actingAs(User::create([
            'email' => 'admin@example.test', 'password' => 'unused', 'uuid' => 'admin',
            'token' => 'admin', 'is_admin' => 1,
        ]), 'sanctum');
        $this->plan = Plan::create([
            'name' => 'Trial', 'transfer_enable' => 8, 'group_id' => 3, 'speed_limit' => 40, 'device_limit' => 2,
            'prices' => ['monthly' => 8.5],
        ]);
        admin_setting(['try_out_plan_id' => $this->plan->id, 'try_out_hour' => 12]);
    }

    public function test_half_hour_trial_round_trips_through_settings_and_registration(): void
    {
        $url = dirname(route('admin-theme.index', [], false)) . '/config';
        $this->postJson($url . '/save', ['try_out_hour' => -1])->assertUnprocessable();
        $this->postJson($url . '/save', ['try_out_hour' => 0.5])->assertOk();
        $this->getJson($url . '/fetch?key=site')->assertOk()->assertJsonPath('data.site.try_out_hour', 0.5);
        $this->postJson('/api/v1/passport/auth/register', [
            'email' => 'half-hour@example.test', 'password' => 'local-fixture',
        ])->assertOk();
        $this->assertEqualsWithDelta(time() + 1800, User::byEmail('half-hour@example.test')->firstOrFail()->expired_at, 10);
    }

    public function test_explicit_no_plan_is_respected_for_individual_and_batch_users(): void
    {
        $this->postJson($this->url, ['email_prefix' => 'none', 'plan_id' => null] + $this->defaults)->assertOk();
        $this->postJson($this->url, ['email_prefix' => 'batch', 'generate_count' => 2, 'plan_id' => null]
            + $this->defaults)->assertOk()->assertJsonCount(2, 'data');
        $this->postJson($this->url, ['generate_count' => 1, 'plan_id' => null] + $this->defaults)->assertOk();
        $members = User::where('is_admin', false)->get();
        $this->assertCount(4, $members);
        foreach ($members as $member) {
            $this->assertNull($member->plan_id);
            $this->assertNull($member->expired_at);
            $this->assertSame(0, (int) $member->transfer_enable);
        }
    }

    public function test_trial_remains_available_to_registrations_and_legacy_requests_without_plan_field(): void
    {
        $this->postJson($this->url, ['email_prefix' => 'legacy'] + $this->defaults)->assertOk();
        $this->postJson('/api/v1/passport/auth/register', [
            'email' => 'new@example.test', 'password' => 'local-fixture',
        ])->assertOk();
        foreach (['legacy', 'new'] as $prefix) {
            $member = User::byEmail("$prefix@example.test")->firstOrFail();
            $this->assertEquals($this->plan->id, $member->plan_id);
            $this->assertEqualsWithDelta(time() + 12 * 3600, $member->expired_at, 10);
        }
    }

    public function test_zero_email_prefix_is_valid_and_explicit_plan_and_expiry_are_applied(): void
    {
        $expiry = time() + 86400 * 5;
        $this->postJson($this->url, [
            'email_prefix' => '0', 'plan_id' => $this->plan->id, 'expired_at' => $expiry,
        ] + $this->defaults)->assertOk();
        $member = User::byEmail('0@example.test')->firstOrFail();
        $this->assertSame($expiry, $member->expired_at);
        $this->assertSame(8 * 1024 ** 3, (int) $member->transfer_enable);
        $this->assertSame(2, (int) $member->device_limit);
        $this->assertSame(40, (int) $member->speed_limit);
    }

    public function test_invalid_amount_or_deleted_plan_never_succeeds_silently(): void
    {
        foreach ([[], ['generate_count' => -2], ['generate_count' => 0], ['generate_count' => 501],
            ['email_prefix' => 'invalid', 'plan_id' => $this->plan->id + 99]] as $body) {
            $this->postJson($this->url, $body + $this->defaults)->assertStatus(422);
        }
        $this->assertSame(1, User::count());
    }

    public function test_conflicting_batch_prefix_leaves_the_database_unchanged(): void
    {
        $this->postJson($this->url, ['email_prefix' => 'group_2', 'plan_id' => null] + $this->defaults)->assertOk();
        $level = DB::transactionLevel();
        $this->postJson($this->url, ['email_prefix' => 'group', 'generate_count' => 3] + $this->defaults)
            ->assertStatus(400);
        $this->assertSame(2, User::count());
        $this->assertSame($level, DB::transactionLevel());
    }

    public function test_exported_batch_has_one_header_one_row_per_created_account_and_one_duplicate_lookup(): void
    {
        DB::enableQueryLog();
        try {
            $reply = $this->postJson($this->url, [
                'email_prefix' => 'team', 'generate_count' => 3, 'plan_id' => null, 'download_csv' => true,
            ] + $this->defaults)->assertOk()->assertDownload('users.csv');
            $lines = preg_split('/\r?\n/', trim($reply->streamedContent()));
            $this->assertCount(4, $lines);
            foreach (array_slice($lines, 1) as $index => $line) {
                $this->assertSame('team_' . ($index + 1) . '@example.test', str_getcsv($line, ',', '"', '')[0]);
            }
            $queries = collect(DB::getQueryLog())->filter(static fn (array $query) =>
                str_starts_with(strtolower($query['query']), 'select')
                && str_contains($query['query'], 'v2_user') && str_contains($query['query'], 'email'));
            $this->assertCount(1, $queries);
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_invalid_filtered_bulk_requests_never_fall_back_to_the_whole_list(): void
    {
        $base = dirname($this->url);
        $member = User::create([
            'email' => 'member@example.test', 'password' => 'unused', 'uuid' => 'member', 'token' => 'member',
        ]);
        Queue::fake(); // Exclude the normal sync event on creating the fixture member.
        foreach (['ban', 'dumpCSV', 'sendMail'] as $operation) {
            $this->postJson("$base/$operation", [
                'scope' => 'filtered', 'filter' => [], 'subject' => 'fixture', 'content' => 'fixture',
            ])->assertUnprocessable();
        }
        $this->assertFalse((bool) $member->fresh()->banned);
        Queue::assertNothingPushed();
    }

    public function test_user_search_matches_literal_addresses_notes_and_ipv6_prefixes(): void
    {
        $base = dirname($this->url);
        $inviter = User::create([
            'email' => 'team_lead@example.test', 'password' => 'unused', 'uuid' => 'leader', 'token' => 'leader',
        ]);
        $other = User::create([
            'email' => 'teamXlead@example.test', 'password' => 'unused', 'uuid' => 'other', 'token' => 'other',
        ]);
        $member = User::create([
            'email' => 'user_01@example.test', 'password' => 'unused', 'uuid' => 'one', 'token' => 'one',
            'invite_user_id' => $inviter->id, 'remarks' => 'VIP: 5%!', 'register_ip' => '2001:db8:1::1',
        ]);
        User::create([
            'email' => 'userA01@example.test', 'password' => 'unused', 'uuid' => 'two', 'token' => 'two',
            'invite_user_id' => $other->id, 'remarks' => 'VIP: 50!', 'register_ip' => '2001:db8:2::1',
        ]);

        foreach ([
            ['email', 'USER_01'], ['email', 'like:user_01'], ['invite_user.email', 'team_lead'],
            ['remarks', '5%!'], ['remarks', 'VIP: 5%!'], ['register_ip', '2001:db8:1:'],
            ['register_ip', 'eq:2001:db8:1::1'],
        ] as [$field, $value]) {
            $response = $this->postJson("$base/fetch", ['filter' => [['id' => $field, 'value' => $value]]])->assertOk();
            $this->assertSame([$member->id], array_column($response->json('data'), 'id'), "$field $value");
        }

        $response = $this->postJson("$base/dumpCSV", [
            'scope' => 'filtered', 'filter' => [['id' => 'email', 'value' => 'user_01']],
        ])->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('user_01@example.test', $csv);
        $this->assertStringNotContainsString('usera01@example.test', strtolower($csv));
    }

    public function test_bulk_ban_matches_the_normal_user_scope_of_bulk_unban(): void
    {
        $base = dirname($this->url);
        $staff = User::create([
            'email' => 'staff@example.test', 'password' => 'unused', 'uuid' => 'staff', 'token' => 'staff', 'is_staff' => 1,
        ]);
        $member = User::create([
            'email' => 'member@example.test', 'password' => 'unused', 'uuid' => 'member', 'token' => 'member',
        ]);
        $this->postJson("$base/ban", ['scope' => 'all'])->assertOk();
        $this->assertTrue((bool) $member->fresh()->banned);
        $this->assertFalse((bool) $staff->fresh()->banned);
        $this->assertSame(1, User::where('banned', 1)->count());
    }

    public function test_combined_filters_keep_staff_outside_the_bulk_operation(): void
    {
        $base = dirname($this->url);
        $first = User::create([
            'email' => 'first@example.test', 'password' => 'unused', 'uuid' => 'first', 'token' => 'first',
        ]);
        $second = User::create([
            'email' => 'second@example.test', 'password' => 'unused', 'uuid' => 'second', 'token' => 'second',
        ]);
        $this->postJson("$base/ban", ['scope' => 'filtered', 'filter' => [
            ['id' => 'id', 'value' => 'eq:' . $second->id],
            ['id' => 'email', 'logic' => 'or', 'value' => 'like:admin'],
        ]])->assertOk();
        $this->assertSame([$second->id], User::where('banned', 1)->pluck('id')->all());
        $this->assertFalse((bool) $first->fresh()->banned);
    }
}
