<?php

namespace Tests\Feature\Admin;

use App\Models\Coupon;
use App\Models\Order;
use App\Models\User;
use App\Services\CouponService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CouponManagementTest extends TestCase
{
    use RefreshDatabase;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->url = dirname(route('admin-theme.index', [], false)) . '/coupon';
        $this->actingAs(User::create([
            'email' => 'coupons@example.test', 'password' => 'test', 'uuid' => 'coupons',
            'token' => 'coupons', 'is_admin' => 1,
        ]), 'sanctum');
    }

    private function fields(): array
    {
        return [
            'name' => 'Annual, "New year"', 'type' => 1, 'value' => 29,
            'started_at' => time() - 10, 'ended_at' => time() + 86400,
            'limit_use' => 10, 'limit_plan_ids' => [1, 2], 'limit_period' => ['yearly'],
        ];
    }

    public function test_generated_csv_matches_every_coupon_and_preserves_quoted_names(): void
    {
        $fields = $this->fields();
        $reply = $this->postJson($this->url . '/generate', $fields + ['generate_count' => 2])
            ->assertOk()->assertDownload('coupons.csv');
        $this->assertStringStartsWith('text/csv', $reply->headers->get('Content-Type'));
        $rows = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), explode("\n", trim($reply->streamedContent())));
        $this->assertCount(3, $rows);
        $this->assertCount(9, array_shift($rows));
        $this->assertSame(2, Coupon::count());
        $this->assertCount(2, array_unique(array_column($rows, 7)));
        foreach ($rows as $row) {
            $this->assertCount(9, $row);
            $this->assertSame($fields['name'], $row[0]);
            $this->assertSame('0.29', $row[2]);
            $this->assertSame('1/2', $row[6]);
            $coupon = Coupon::where('code', $row[7])->firstOrFail();
            $this->assertTrue($coupon->show);
            $this->assertSame([1, 2], $coupon->limit_plan_ids);
            $this->assertSame(['yearly'], $coupon->limit_period);
        }
    }

    public function test_single_code_survives_quantity_one_and_renaming_preserves_redemptions(): void
    {
        $this->postJson($this->url . '/generate', $this->fields() + [
            'generate_count' => 1, 'code' => '  001新年  ', 'limit_use_with_user' => 1,
        ])->assertOk()->assertJsonPath('data', true);
        $coupon = Coupon::sole();
        $this->assertSame('001新年', $coupon->code);
        $this->assertFalse($coupon->show);
        $this->postJson($this->url . '/update', ['id' => $coupon->id, 'show' => true])->assertOk();
        $order = new Order([
            'user_id' => auth()->id(), 'coupon_id' => $coupon->id, 'plan_id' => 1, 'period' => 'yearly',
            'type' => 1, 'trade_no' => 'coupon-rename', 'total_amount' => 1200, 'status' => Order::STATUS_COMPLETED,
        ]);
        $this->assertTrue((new CouponService($coupon->code))->use($order));
        $order->save();
        $before = $coupon->fresh()->only(['show', 'limit_use', 'limit_use_with_user', 'limit_plan_ids', 'limit_period', 'value', 'ended_at']);
        $this->assertSame(9, $before['limit_use']);

        $this->postJson($this->url . '/update', [
            'id' => $coupon->id, 'original_code' => $coupon->code, 'code' => '0', 'limit_use' => 10,
        ])->assertOk()->assertJsonPath('data', true);
        $this->assertSame($before, $coupon->fresh()->only(array_keys($before)));
        $this->assertSame($coupon->id, $order->fresh()->coupon_id);
        $this->assertSame('0', $coupon->fresh()->code);
        $this->assertNull((new CouponService('001新年'))->getCoupon());
        $this->postJson('/api/v1/user/coupon/check', ['code' => '0'])->assertStatus(400);
        $this->actingAs(User::create([
            'email' => 'second@example.test', 'password' => 'test', 'uuid' => 'second', 'token' => 'second',
        ]), 'sanctum');
        $this->postJson('/api/v1/user/coupon/check', ['code' => '001新年'])->assertStatus(400);
        $this->postJson('/api/v1/user/coupon/check', ['code' => '0'])->assertOk()->assertJsonPath('data.code', '0');
    }

    public function test_full_editor_preserves_remaining_uses_and_rejects_stale_edits(): void
    {
        $this->postJson($this->url . '/generate', $this->fields() + ['code' => 'START'])->assertOk();
        $coupon = Coupon::sole();
        $coupon->update(['limit_use' => 3, 'show' => true]);
        $edit = $this->fields() + ['id' => $coupon->id, 'original_code' => 'START', 'code' => 'NEXT'];
        unset($edit['limit_use']);
        $this->postJson($this->url . '/generate', $edit)->assertOk();
        foreach (['/generate', '/update'] as $endpoint) {
            $this->postJson($this->url . $endpoint, ['code' => 'STALE'] + $edit)->assertStatus(409);
        }
        $this->postJson($this->url . '/generate', ['original_code' => 'NEXT', 'name' => 'Edited'] + $edit)->assertOk();
        $coupon = Coupon::sole();
        $this->assertSame('Edited', $coupon->name);
        $this->assertSame('NEXT', $coupon->code);
        $this->assertSame(3, $coupon->limit_use);
        $this->assertTrue($coupon->show);
    }

    public function test_duplicate_blank_and_ambiguous_inputs_do_not_replace_or_generate_codes(): void
    {
        foreach (['001', '002'] as $code) {
            $this->postJson($this->url . '/generate', $this->fields() + ['code' => $code])->assertOk();
        }
        $id = Coupon::where('code', '002')->value('id');
        $this->postJson($this->url . '/generate', $this->fields() + ['code' => ' 001 '])
            ->assertUnprocessable()->assertJsonPath('errors.code.0', '券码已存在，请换一个券码');
        foreach (['/generate', '/update'] as $endpoint) {
            foreach (['001', ' ', null, str_repeat('券', 256)] as $invalid) {
                $this->postJson($this->url . $endpoint, $this->fields() + ['id' => $id, 'code' => $invalid])
                    ->assertUnprocessable()->assertJsonValidationErrors('code');
            }
        }
        $this->postJson($this->url . '/generate', $this->fields() + ['id' => $id, 'generate_count' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('generate_count');
        $this->postJson($this->url . '/generate', $this->fields() + ['code' => 'CUSTOM', 'generate_count' => 2])
            ->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertSame(['001', '002'], Coupon::orderBy('id')->pluck('code')->all());
    }

    public function test_random_codes_retry_collisions_with_existing_rows_and_within_a_batch(): void
    {
        $this->postJson($this->url . '/generate', $this->fields() + ['code' => 'EXISTING'])->assertOk();
        $codes = ['EXISTING', 'FIRST001', 'FIRST001', 'SECOND02', 'THIRD003'];
        Str::createRandomStringsUsing(static function ($length) use (&$codes) {
            return $length === 8 ? array_shift($codes) : str_repeat('a', $length);
        });
        try {
            $this->postJson($this->url . '/generate', $this->fields() + ['generate_count' => 3])
                ->assertOk()->assertDownload('coupons.csv');
        } finally {
            Str::createRandomStringsNormally();
        }
        $this->assertSame(['EXISTING', 'FIRST001', 'SECOND02', 'THIRD003'], Coupon::orderBy('id')->pluck('code')->all());
    }

    public function test_rejected_code_change_preserves_the_existing_coupon(): void
    {
        $this->postJson($this->url . '/generate', $this->fields() + ['code' => 'ORIGINAL'])->assertOk();
        $coupon = Coupon::sole();
        Coupon::updating(static fn () => false);
        $this->postJson($this->url . '/update', ['id' => $coupon->id, 'code' => 'NEXT'])
            ->assertStatus(500)->assertJsonPath('status', 'fail');
        $this->assertSame('ORIGINAL', $coupon->fresh()->code);
    }

    public function test_stale_actions_do_not_leave_open_transactions_or_edit_another_coupon(): void
    {
        $this->postJson($this->url . '/generate', $this->fields())->assertOk();
        $coupon = Coupon::firstOrFail();
        $this->postJson($this->url . '/update', ['id' => $coupon->id, 'show' => true])
            ->assertOk()->assertJsonPath('data', true);
        $this->assertTrue($coupon->fresh()->show);
        $depth = DB::transactionLevel();
        $this->postJson($this->url . '/update', ['id' => 9000, 'show' => false])->assertNotFound();
        $this->postJson($this->url . '/generate', $this->fields() + ['id' => 9000])->assertNotFound();
        $this->assertSame($depth, DB::transactionLevel());
        $this->assertSame(1, Coupon::count());
        $this->assertTrue($coupon->fresh()->show);
    }

    public function test_invalid_values_and_reversed_dates_do_not_generate_coupons(): void
    {
        foreach ([
            ['generate_count' => -1], ['generate_count' => 0], ['generate_count' => 501],
            ['ended_at' => time() - 500], ['value' => -10], ['type' => 2, 'value' => 101],
            ['name' => str_repeat('券', 256)], ['value' => 2147483648], ['ended_at' => 2147483648],
            ['limit_use' => 2147483648], ['limit_use_with_user' => 2147483648],
            ['limit_plan_ids' => range(1, 110)], ['limit_period' => [['monthly']]],
        ] as $changes) {
            $this->postJson($this->url . '/generate', $changes + $this->fields())->assertUnprocessable();
        }
        $this->assertSame(0, Coupon::count());
    }
}
