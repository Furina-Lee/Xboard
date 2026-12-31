<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PlanSave;
use App\Jobs\NodeGroupSyncJob;
use App\Models\GiftCardCode;
use App\Models\GiftCardTemplate;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Setting;
use App\Models\User;
use App\Services\AdminSortService;
use App\Support\ModelWrite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PlanController extends Controller
{
    public function fetch(Request $request)
    {
        $plans = Plan::orderBy('sort', 'ASC')
            ->with([
                'group:id,name'
            ])
            ->withCount([
                'users',
                'users as active_users_count' => function ($query) {
                    $query->where(function ($q) {
                        $q->where('expired_at', '>', time())
                          ->orWhereNull('expired_at');
                    });
                }
            ])
            ->get();

        return $this->success($plans);
    }

    public function save(PlanSave $request)
    {
        $params = $request->planAttributes();
        
        if ($request->input('id')) {
            $plan = Plan::find($request->input('id'));
            if (!$plan) {
                return $this->fail([400202, '该订阅不存在']);
            }
            
            DB::beginTransaction();
            try {
                if ($request->boolean('force_update')) {
                    // An omitted limit keeps individual overrides. An explicit null removes it.
                    $changes = array_intersect_key($params, array_flip(['group_id', 'speed_limit', 'device_limit']));
                    $changes['transfer_enable'] = $params['transfer_enable'] * 1073741824;
                    $subscribers = User::where('plan_id', $plan->id);
                    $groups = (clone $subscribers)->distinct()->pluck('group_id');
                    if ($subscribers->update($changes) > 0) {
                        $groups->push($changes['group_id'] ?? null);
                        NodeGroupSyncJob::schedule($groups);
                    }
                }
                if (!$plan->update($params)) {
                    DB::rollBack();
                    return $this->fail([500, '保存失败']);
                }
                DB::commit();
                return $this->success(true);
            } catch (\Exception $e) {
                DB::rollBack();
                Log::error($e);
                return $this->fail([500, '保存失败']);
            }
        }
        if (!(new Plan($params))->save()) {
            return $this->fail([500, '创建失败']);
        }
        return $this->success(true);
    }

    public function drop(Request $request)
    {
        $request->validate(['id' => 'required|integer|min:1']);
        return DB::transaction(function () use ($request) {
            $plan = Plan::lockForUpdate()->find($request->integer('id'));
            if (!$plan) {
                return $this->fail([400202, '该订阅不存在']);
            }
            if (Order::where('plan_id', $plan->id)->exists()) {
                return $this->fail([400201, '该订阅下存在订单无法删除']);
            }
            if (User::where('plan_id', $plan->id)->exists()) {
                return $this->fail([400201, '该订阅下存在用户无法删除']);
            }
            // Another administrator may have changed this setting after our request started.
            $trial = Setting::where('name', 'try_out_plan_id')->value('value') ?? admin_setting('try_out_plan_id', 0);
            if ((int) $trial === (int) $plan->id) {
                return $this->fail([400201, '该套餐正在用于注册试用，请先更改试用设置']);
            }

            // A multi-use code can have status USED and still have remaining uses.
            $templates = GiftCardTemplate::where('status', true)
                ->whereHas('codes', fn ($codes) => $codes
                    ->whereIn('status', [GiftCardCode::STATUS_UNUSED, GiftCardCode::STATUS_USED])
                    ->whereColumn('usage_count', '<', 'max_usage')
                    ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', 0)->orWhere('expires_at', '>=', time())))
                ->select(['id', 'type', 'rewards'])->lazyById(100);
            foreach ($templates as $template) {
                if (in_array((int) $plan->id, $template->rewardPlanIds(), true)) {
                    return $this->fail([400201, '仍有可兑换此套餐的礼品卡，请先处理相关兑换码']);
                }
            }
            ModelWrite::delete($plan);
            return $this->success(true);
        });
    }

    public function update(Request $request)
    {
        $updateData = $request->validate([
            'show' => 'sometimes|boolean',
            'renew' => 'sometimes|boolean',
            'sell' => 'sometimes|boolean',
        ]);
        if (!$updateData) {
            return $this->fail([422, '没有可更新的套餐字段']);
        }

        $plan = Plan::find($request->input('id'));
        if (!$plan) {
            return $this->fail([400202, '该订阅不存在']);
        }

        try {
            ModelWrite::save($plan->fill($updateData));
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '保存失败']);
        }

        return $this->success(true);
    }

    public function sort(Request $request)
    {
        AdminSortService::byIds(Plan::class, $request->input('ids'));
        return $this->success(true);
    }
}
