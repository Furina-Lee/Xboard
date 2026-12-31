<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\User;
use App\Services\TelegramRemindService;
use App\Services\UserTimelineService;
use App\Support\ModelWrite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class UserOperationsController extends Controller
{
    private const FILTERS = [
        'q' => 'nullable|string|max:128',
        'plan' => 'nullable|integer|min:1',
        'state' => 'nullable|in:active,expired,banned',
        'expires' => 'nullable|date_format:Y-m-d',
    ];

    /** @return Builder<User> */
    private function users(array $filters): Builder
    {
        $query = User::query();
        $term = trim((string) ($filters['q'] ?? ''));
        if ($term !== '') {
            if (ctype_digit($term)) {
                $query->whereKey((int) $term);
            } else {
                $literal = strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']);
                $query->whereRaw("email LIKE ? ESCAPE '!'", ['%' . $literal . '%']);
            }
        }
        if (!empty($filters['plan'])) {
            $query->where('plan_id', $filters['plan']);
        }
        if (!empty($filters['expires'])) {
            $start = strtotime($filters['expires']);
            $query->where('banned', 0)->whereNotNull('plan_id')->where('expired_at', '>=', max(time(), $start))
                ->where('expired_at', '<', strtotime('+1 day', $start));
        }
        return match ($filters['state'] ?? '') {
            'banned' => $query->where('banned', 1),
            'expired' => $query->where('expired_at', '<=', time()),
            'active' => $query->where('banned', 0)->whereNotNull('plan_id')
                ->where(fn ($q) => $q->whereNull('expired_at')->orWhere('expired_at', '>', time())),
            default => $query,
        };
    }

    public function operations(Request $request)
    {
        $data = $request->validate(self::FILTERS + ['page' => 'nullable|integer|min:1']);
        $page = $this->users($data)->with('plan:id,name')->orderByDesc('id')
            ->paginate(30, ['id', 'email', 'plan_id', 'banned', 'expired_at', 'transfer_enable', 'u', 'd', 'is_admin', 'is_staff']);
        return $this->success([
            'items' => $page->items(), 'total' => $page->total(), 'pages' => $page->lastPage(),
            'plans' => Plan::orderBy('sort')->get(['id', 'name']),
            'reminders' => [
                'enabled' => (bool) admin_setting('experimental_remind_enable', 0),
                'days' => (int) admin_setting('experimental_remind_days', 3),
                'available' => admin_setting('telegram_bot_enable', 0) && filled(admin_setting('telegram_bot_token')),
            ],
        ]);
    }

    public function timeline(Request $request, UserTimelineService $service)
    {
        $data = $request->validate(['id' => 'required|integer|min:1']);
        return $this->success($service->build(User::findOrFail($data['id'])));
    }

    public function reminders(Request $request, TelegramRemindService $service)
    {
        $data = $request->validate([
            'enabled' => 'required|boolean', 'days' => 'required|integer|between:0,30', 'preview' => 'required|boolean',
        ]);
        if ($data['preview']) {
            return $this->success($service->run($data['days'], true));
        }
        if ($data['enabled'] && (!admin_setting('telegram_bot_enable', 0) || blank(admin_setting('telegram_bot_token')))) {
            return $this->fail([422, '请先在系统配置中启用并配置 Telegram 机器人。']);
        }
        admin_setting(['experimental_remind_days' => (int) $data['days'], 'experimental_remind_enable' => (int) $data['enabled']]);
        return $this->success(true);
    }

    public function batchUpdate(Request $request)
    {
        $data = $request->validate(self::FILTERS + [
            'action' => 'required|in:extend,add_traffic,set_plan,unban',
            'scope' => 'required|in:selected,filtered,all',
            'user_ids' => 'required_if:scope,selected|array|min:1',
            'user_ids.*' => 'required|integer|distinct|min:1',
            'days' => 'required_if:action,extend|integer|min:1|max:3650',
            'include_expired' => 'sometimes|boolean',
            'traffic_gb' => 'required_if:action,add_traffic|numeric|min:0.01|max:100000',
            'plan_id' => 'required_if:action,set_plan|integer|exists:v2_plan,id',
            'confirmation' => 'sometimes|string|size:64',
        ]);
        $scope = $data['scope'];
        if ($scope === 'filtered' && !filled($data['q'] ?? null) && empty($data['plan']) && empty($data['state']) && empty($data['expires'])) {
            throw ValidationException::withMessages(['scope' => '请选择筛选条件。']);
        }
        $query = $this->users($scope === 'filtered' ? $data : [])
            ->where('is_admin', 0)->where('is_staff', 0);
        if ($scope === 'selected') {
            $query->whereIntegerInRaw('id', $data['user_ids']);
        }
        $now = time();
        $action = $data['action'];
        $plan = $action === 'set_plan' ? Plan::findOrFail($data['plan_id']) : null;
        if ($action === 'extend') {
            $query->whereNotNull('expired_at');
            if (empty($data['include_expired'])) {
                $query->where('expired_at', '>', $now);
            }
        } elseif ($action === 'unban') {
            $query->where('banned', 1);
        } elseif ($plan) {
            $query->where(function ($q) use ($plan) {
                $q->whereNull('plan_id')->orWhere('plan_id', '!=', $plan->id);
                // SQL's inequality operator does not match a missing group.
                if ($plan->group_id === null) {
                    $q->orWhereNotNull('group_id');
                } else {
                    $q->orWhereNull('group_id')->orWhere('group_id', '!=', $plan->group_id);
                }
            });
        }

        // Bind each short-lived confirmation to the operator, exact request and matching IDs.
        $ids = (clone $query)->orderBy('id')->pluck('id')->all();
        $matched = count($ids);
        $confirmation = $data['confirmation'] ?? null;
        unset($data['confirmation']);
        $binding = hash('sha256', json_encode([$request->user()->id, $data, $ids, $plan?->group_id], JSON_THROW_ON_ERROR));
        if ($confirmation === null) {
            $nonce = bin2hex(random_bytes(32));
            if (!Cache::put('ops:preview:' . $nonce, $binding, 300)) {
                return $this->fail([500, '无法保存操作预览，请稍后重试。']);
            }
            return $this->success(['matched' => $matched, 'confirmation' => $nonce]);
        }
        $key = 'ops:preview:' . $confirmation;
        if (!hash_equals($binding, (string) Cache::get($key)) || !Cache::add('ops:claimed:' . $confirmation, 1, 360)) {
            return $this->fail([409, '预览已过期、范围已变或操作已执行，请重新预览。']);
        }
        Cache::forget($key);

        $updated = 0;
        try {
            foreach (array_chunk($ids, 200) as $batch) {
                $updated += DB::transaction(function () use ($query, $batch, $action, $data, $plan, $now) {
                    $count = 0;
                    $users = (clone $query)->whereIntegerInRaw('id', $batch)->orderBy('id')->lockForUpdate()->get();
                    if ($users->count() !== count($batch)) {
                        throw new \RuntimeException('本批用户的匹配条件已变化');
                    }
                    foreach ($users as $user) {
                        switch ($action) {
                            case 'extend':
                                $user->expired_at = max((int) $user->expired_at, $now) + $data['days'] * 86400;
                                break;
                            case 'add_traffic':
                                $user->transfer_enable += (int) round($data['traffic_gb'] * 1073741824);
                                break;
                            case 'set_plan':
                                $user->plan_id = $plan->id;
                                $user->group_id = $plan->group_id;
                                break;
                            case 'unban':
                                $user->banned = 0;
                                break;
                        }
                        if ($user->isDirty()) {
                            ModelWrite::save($user);
                            $count++;
                        }
                    }
                    return $count;
                });
            }
        } catch (\Throwable $error) {
            report($error);
            return $this->fail([500, "处理已中断，已确认更新 {$updated} 人。请核对结果后再操作。"]);
        }
        return $this->success(compact('matched', 'updated'));
    }
}
