<?php

namespace Tests\Feature\Admin;

use App\Models\Coupon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
            ['generate_count' => -1], ['ended_at' => time() - 500], ['value' => -10], ['type' => 2, 'value' => 101],
        ] as $changes) {
            $this->postJson($this->url . '/generate', $changes + $this->fields())->assertUnprocessable();
        }
        $this->assertSame(0, Coupon::count());
    }
}
