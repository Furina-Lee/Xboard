<?php

namespace Tests\Feature\Admin;

use App\Models\GiftCardCode;
use App\Models\GiftCardTemplate;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GiftCodeManagementTest extends TestCase
{
    use RefreshDatabase;

    private string $url;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->url = dirname(route('admin-theme.index', [], false));
        $this->admin = User::create([
            'email' => 'admin@example.test', 'password' => 'test', 'uuid' => 'admin',
            'token' => 'admin', 'is_admin' => 1,
        ]);
        $this->actingAs($this->admin, 'sanctum');
    }

    private function plan(): Plan
    {
        return Plan::create([
            'name' => 'Trial', 'group_id' => 1, 'transfer_enable' => 10, 'prices' => ['monthly' => 5.99],
        ]);
    }

    private function template(array $attributes = []): GiftCardTemplate
    {
        return GiftCardTemplate::create($attributes + [
            'name' => '测试,礼品卡', 'type' => GiftCardTemplate::TYPE_GENERAL, 'status' => true,
            'rewards' => ['balance' => 125], 'admin_id' => $this->admin->id,
        ]);
    }

    public function test_cancelled_gift_template_writes_do_not_return_success(): void
    {
        $template = $this->template();
        GiftCardTemplate::saving(static fn () => false);
        GiftCardTemplate::deleting(static fn () => false);
        foreach ([
            'create-template' => ['name' => 'New', 'type' => GiftCardTemplate::TYPE_GENERAL, 'rewards' => ['balance' => 100]],
            'update-template' => ['id' => $template->id, 'name' => 'Edited'],
            'delete-template' => ['id' => $template->id],
        ] as $action => $payload) {
            $this->postJson("$this->url/gift-card/$action", $payload)->assertStatus(500)->assertJsonPath('status', 'fail');
        }
        $this->assertSame(1, GiftCardTemplate::count());
        $this->assertSame($template->name, $template->fresh()->name);
    }

    public function test_cancelled_gift_code_edit_keeps_original_limits(): void
    {
        $code = GiftCardCode::create([
            'template_id' => $this->template()->id, 'code' => 'ORIGINAL', 'max_usage' => 1,
            'status' => GiftCardCode::STATUS_UNUSED, 'usage_count' => 0,
        ]);
        $this->postJson("$this->url/gift-card/update-template", ['id' => $code->template_id])->assertUnprocessable();
        $this->postJson("$this->url/gift-card/update-code", ['id' => $code->id])->assertUnprocessable();
        GiftCardCode::updating(static fn () => false);
        $this->postJson("$this->url/gift-card/update-code", ['id' => $code->id, 'max_usage' => 9])
            ->assertStatus(500)->assertJsonPath('status', 'fail');
        $this->assertSame(1, $code->refresh()->max_usage);
    }

    public function test_a_trial_plan_cannot_be_removed_until_the_setting_is_changed(): void
    {
        $plan = $this->plan();
        admin_setting(['try_out_plan_id' => 0]);
        $this->assertSame(0, (int) admin_setting('try_out_plan_id'));
        (new \App\Support\Setting())->set('try_out_plan_id', $plan->id);
        $this->postJson("$this->url/plan/drop", ['id' => $plan->id])->assertStatus(400)->assertJsonPath('message', '该套餐正在用于注册试用，请先更改试用设置');
        $this->assertModelExists($plan);
        $this->postJson("$this->url/config/save", ['try_out_plan_id' => 0])->assertOk();
        $this->postJson("$this->url/plan/drop", ['id' => $plan->id])->assertOk()->assertJsonPath('data', true);
        $this->postJson("$this->url/config/save", ['try_out_plan_id' => $plan->id])
            ->assertUnprocessable()->assertJsonValidationErrors('try_out_plan_id');
    }

    public function test_a_plan_with_redeemable_codes_is_preserved_including_partially_used_mystery_codes(): void
    {
        $plan = $this->plan();
        foreach ([GiftCardTemplate::TYPE_PLAN, GiftCardTemplate::TYPE_MYSTERY] as $type) {
            $reward = ['plan_id' => (string) $plan->id, 'weight' => 1];
            $template = $this->template([
                'type' => $type,
                'rewards' => $type === GiftCardTemplate::TYPE_PLAN ? $reward : ['random_rewards' => [$reward]],
            ]);
            $this->postJson("$this->url/gift-card/generate-codes", ['template_id' => $template->id, 'count' => 1, 'max_usage' => 2])
                ->assertOk();
            $code = $template->codes()->firstOrFail();
            $code->update(['usage_count' => 1, 'status' => GiftCardCode::STATUS_USED]);
            $this->postJson("$this->url/plan/drop", ['id' => $plan->id])->assertStatus(400);
            $this->assertModelExists($plan);
            $code->update(['usage_count' => 2]);
        }
        $this->postJson("$this->url/plan/drop", ['id' => $plan->id])->assertOk()->assertJsonPath('data', true);
        foreach (GiftCardTemplate::all() as $template) {
            $this->postJson("$this->url/gift-card/generate-codes", ['template_id' => $template->id, 'count' => 1])
                ->assertStatus(400);
        }
        $this->assertSame(2, GiftCardCode::count());
    }

    public function test_missing_plans_cannot_be_assigned_to_a_new_or_existing_template(): void
    {
        $plan = $this->plan();
        $attributes = ['name' => 'My gift', 'type' => GiftCardTemplate::TYPE_PLAN, 'rewards' => ['plan_id' => $plan->id]];
        $plan->delete();
        $this->postJson("$this->url/gift-card/create-template", $attributes)->assertUnprocessable();
        $template = $this->template();
        $this->postJson("$this->url/gift-card/update-template", $attributes + ['id' => $template->id])->assertUnprocessable();
        $this->assertSame(['balance' => 125], $template->fresh()->rewards);
    }

    public function test_csv_uses_the_requested_prefix_and_null_expiry_is_unlimited(): void
    {
        $template = $this->template();
        $response = $this->postJson("$this->url/gift-card/generate-codes", [
            'template_id' => $template->id, 'count' => 3, 'prefix' => 'ABC', 'expires_hours' => null, 'download_csv' => true,
        ])->assertOk()->assertDownload('gift_codes.csv');
        $lines = explode("\n", trim($response->streamedContent()));
        $this->assertCount(4, $lines);
        $row = str_getcsv($lines[1], ',', '"', '');
        $this->assertStringStartsWith('ABC', $row[0]);
        $this->assertSame('ABC', $row[1]);
        $this->assertSame('长期有效', $row[2]);
        $this->assertSame($template->name, $row[6]);
        $this->assertSame(3, $template->codes()->whereNull('expires_at')->count());
    }

    public function test_template_and_code_lists_include_counts_names_and_stable_pagination(): void
    {
        $template = $this->template();
        $second = $this->template(['name' => 'Second']);
        $this->postJson("$this->url/gift-card/generate-codes", ['template_id' => $template->id, 'count' => 2])->assertOk();
        $this->getJson("$this->url/gift-card/templates")->assertOk()
            ->assertJsonPath('data.0.id', $second->id)->assertJsonPath('data.1.codes_count', 2)
            ->assertJsonPath('data.1.used_count', 0)->assertJsonPath('data.1.type_name', '通用礼品卡');
        $this->getJson("$this->url/gift-card/codes?per_page=1")->assertOk()
            ->assertJsonPath('data.0.id', (int) GiftCardCode::max('id'))
            ->assertJsonPath('data.0.template.name', $template->name)
            ->assertJsonPath('data.0.template_name', $template->name)
            ->assertJsonPath('data.0.status_name', '未使用');
    }

    public function test_maximum_batch_can_be_created_without_one_query_per_code_or_excessive_bindings(): void
    {
        $template = $this->template();
        $queries = 0;
        $largest = 0;
        DB::listen(static function ($query) use (&$queries, &$largest) {
            ++$queries;
            $largest = max($largest, count($query->bindings));
        });
        $response = $this->postJson("$this->url/gift-card/generate-codes", [
            'template_id' => $template->id, 'count' => 10000, 'prefix' => 'A123', 'max_usage' => 5,
        ])->assertOk()->assertJsonPath('data.count', 10000);
        $this->assertLessThan(300, $queries);
        $this->assertLessThanOrEqual(999, $largest);
        $this->assertSame(10000, GiftCardCode::where('batch_id', $response->json('data.batch_id'))
            ->where('max_usage', 5)->where('code', 'like', 'A123%')->distinct()->count('code'));
    }

    public function test_a_failed_second_insert_rolls_back_the_whole_batch(): void
    {
        $template = $this->template();
        $inserts = 0;
        DB::listen(static function ($query) use (&$inserts) {
            if (str_starts_with(strtolower($query->sql), 'insert') && str_contains($query->sql, 'v2_gift_card_code')
                && ++$inserts === 2) {
                throw new \RuntimeException('Simulated write failure');
            }
        });
        $this->postJson("$this->url/gift-card/generate-codes", ['template_id' => $template->id, 'count' => 201])
            ->assertStatus(500);
        $this->assertSame(2, $inserts);
        $this->assertSame(0, GiftCardCode::count());
    }

    public function test_disabling_a_partially_used_card_preserves_uses_and_counts_on_reactivation(): void
    {
        $template = $this->template();
        $code = $template->codes()->create([
            'code' => 'GCMULTI123', 'status' => GiftCardCode::STATUS_USED, 'usage_count' => 1, 'max_usage' => 2,
        ]);
        $toggle = "$this->url/gift-card/toggle-code";
        $this->postJson($toggle, ['id' => $code->id, 'action' => 'disable'])->assertOk();
        $this->assertFalse($code->fresh()->isAvailable());
        $this->getJson("$this->url/gift-card/statistics")->assertOk()->assertJsonPath('data.total_stats.used_codes_count', 1);
        $this->postJson("$this->url/gift-card/delete-code", ['id' => $code->id])->assertStatus(400);
        $this->postJson($toggle, ['id' => $code->id, 'action' => 'enable'])->assertOk();
        $code->refresh();
        $this->assertSame(GiftCardCode::STATUS_USED, $code->status);
        $this->assertSame(1, (int) $code->usage_count);
        $this->assertTrue($code->isAvailable());

        $code->update(['status' => GiftCardCode::STATUS_DISABLED, 'expires_at' => time() - 60]);
        $this->postJson($toggle, ['id' => $code->id, 'action' => 'enable'])->assertStatus(400);
        $this->assertSame(GiftCardCode::STATUS_DISABLED, $code->fresh()->status);
    }
}
