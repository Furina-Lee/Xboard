<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UserGenerate;
use App\Http\Requests\Admin\UserSendMail;
use App\Http\Requests\Admin\UserUpdate;
use App\Jobs\NodeGroupSyncJob;
use App\Jobs\SendEmailJob;
use App\Models\Plan;
use App\Models\User;
use App\Services\AuthService;
use App\Services\Plugin\HookManager;
use App\Services\UserService;
use App\Support\ModelWrite;
use App\Traits\QueryOperators;
use App\Utils\Helper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class UserController extends Controller
{
    use QueryOperators;

    public function resetSecret(Request $request)
    {
        $user = User::find($request->input('id'));
        if (!$user)
            return $this->fail([400202, '用户不存在']);
        $user->token = Helper::guid();
        $user->uuid = Helper::guid(true);
        ModelWrite::save($user, '重置失败');
        HookManager::call('admin.user.secret.reset', [
            'user' => $user,
            'request' => $request,
        ]);

        return $this->success(true);
    }

    // Apply filters and sorts to the query builder.
    private function applyFiltersAndSorts(Request $request, Builder|QueryBuilder $builder): void
    {
        $this->applyFilters($request, $builder);
        $this->applySorting($request, $builder);
    }

    // Apply filters to the query builder.
    private function applyFilters(Request $request, Builder|QueryBuilder $builder): void
    {
        if (!$request->has('filter')) {
            return;
        }

        collect($request->input('filter'))->each(function ($filter) use ($builder) {
            $field = $filter['id'];
            $value = $filter['value'];
            $logic = strtolower($filter['logic'] ?? 'and');

            if ($logic === 'or') {
                $builder->orWhere(function ($query) use ($field, $value) {
                    $this->buildFilterQuery($query, $field, $value);
                });
            } else {
                $builder->where(function ($query) use ($field, $value) {
                    $this->buildFilterQuery($query, $field, $value);
                });
            }
        });
    }

    // Build one filter query condition.
    private function buildFilterQuery(Builder|QueryBuilder $query, string $field, mixed $value): void
    {
        if (str_contains($field, '.')) {
            if (!$query instanceof Builder) {
                throw ValidationException::withMessages(['filter' => '当前列表不支持关联筛选。']);
            }
            [$relation, $relatedField] = explode('.', $field, 2);
            $query->whereHas($relation, function (Builder $related) use ($relatedField, $value) {
                $this->buildFilterQuery($related, $relatedField, $value);
            });
            return;
        }

        if (is_array($value)) {
            $values = $field === 'email'
                ? array_map(static fn ($v) => User::normalizeEmail((string) $v), $value)
                : $value;
            $query->whereIn($field === 'group_ids' ? 'group_id' : $field, $values);
            return;
        }

        // A colon in an IPv6 prefix or note is part of the search text.
        $operator = 'like';
        if (is_string($value) && preg_match('/\A(eq|gt|gte|lt|lte|like|notlike|null|notnull):(.*)\z/is', $value, $parts)) {
            $operator = strtolower($parts[1]);
            $value = $parts[2];
        }
        if ($field === 'email') {
            $value = User::normalizeEmail((string) $value);
        }
        if ($operator === 'like' || $operator === 'notlike') {
            // The admin filter says “contains”. Match underscore and percent
            // literally, including in the CSV and bulk actions using this filter.
            $grammar = ($query instanceof Builder ? $query->getQuery() : $query)->getGrammar();
            $column = $grammar->wrap($field);
            $comparison = $operator === 'like' ? 'LIKE' : 'NOT LIKE';
            $text = strtr((string) $value, ['!' => '!!', '%' => '!%', '_' => '!_']);
            $query->whereRaw("$column $comparison ? ESCAPE '!'", ['%' . $text . '%']);
            return;
        }

        if (is_numeric($value) && !in_array($field, ['email', 'register_ip', 'uuid', 'token', 'remarks'], true)) {
            $value = str_contains((string) $value, '.') ? (float) $value : (int) $value;
        }
        $column = $field === 'total_used' ? DB::raw('(u + d)') : $field;
        $this->applyQueryCondition($query, $column, $operator, $value);
    }

    // Apply sorting rules to the query builder.
    private function applySorting(Request $request, Builder|QueryBuilder $builder): void
    {
        if (!$request->has('sort')) {
            return;
        }

        collect($request->input('sort'))->each(function ($sort) use ($builder) {
            $field = $sort['id'];
            $direction = $sort['desc'] ? 'DESC' : 'ASC';
            $builder->orderBy($field, $direction);
        });
    }

    // Resolve bulk operation scope and normalize user_ids.
    private function resolveScope(Request $request): array
    {
        $scope = $request->input('scope');
        $userIds = $request->input('user_ids');

        $hasSelection = is_array($userIds) && count(array_filter($userIds, static fn($v) => is_numeric($v))) > 0;
        $hasFilter = $request->has('filter') && !empty($request->input('filter'));

        if ($scope !== null && !in_array($scope, ['selected', 'filtered', 'all'], true)) {
            throw ValidationException::withMessages(['scope' => '请选择有效的操作范围。']);
        }
        if ($scope === 'filtered') {
            $request->validate([
                'filter' => 'required|array|min:1',
                'filter.*.id' => 'required|string',
                'filter.*.value' => 'required',
            ], ['filter.required' => '筛选条件为空，请重新选择操作范围。']);
        }

        if (!in_array($scope, ['selected', 'filtered', 'all'], true)) {
            if ($hasSelection) {
                $scope = 'selected';
            } elseif ($hasFilter) {
                $scope = 'filtered';
            } else {
                $scope = 'all';
            }
        }

        $normalizedIds = [];
        if ($scope === 'selected') {
            $normalizedIds = is_array($userIds) ? $userIds : [];
            $normalizedIds = array_values(array_unique(array_map(static function ($v) {
                return is_numeric($v) ? (int) $v : null;
            }, $normalizedIds)));
            $normalizedIds = array_values(array_filter($normalizedIds, static fn($v) => is_int($v)));
        }

        return [
            'scope' => $scope,
            'user_ids' => $normalizedIds,
        ];
    }

    // Fetch paginated user list (filters + sorting).
    public function fetch(Request $request)
    {
        $current = $request->input('current', 1);
        $pageSize = $request->input('pageSize', 10);

        $userModel = User::query()
            ->with(['plan:id,name', 'invite_user:id,email', 'group:id,name'])
            ->select((new User())->getTable() . '.*')
            ->selectRaw('(u + d) as total_used');

        $userModel = HookManager::filter('admin.user.fetch.query', $userModel, $request);

        $this->applyFiltersAndSorts($request, $userModel);

        $users = $userModel->orderBy('id', 'desc')
            ->paginate($pageSize, ['*'], 'page', $current);

        $users->getCollection()->transform(function ($user): array {
            return self::transformUserData($user);
        });

        return $this->paginate($users);
    }

    // Transform user fields for API response.
    public static function transformUserData(User $user): array
    {
        $model = $user;
        $user = $user->toArray();
        $user['balance'] = $user['balance'] / 100;
        $user['commission_balance'] = $user['commission_balance'] / 100;
        $user['subscribe_url'] = Helper::getSubscribeUrl($user['token']);
        return HookManager::filter('admin.user.transform', $user, $model);
    }

    public function getUserInfoById(Request $request)
    {
        $request->validate([
            'id' => 'required|numeric'
        ], [
            'id.required' => '用户ID不能为空'
        ]);
        $user = User::with('invite_user')->find($request->input('id'));
        if (!$user) {
            return $this->fail([400202, '用户不存在']);
        }
        $user = HookManager::filter('admin.user.detail', $user, $request);
        return $this->success($user);
    }

    public function setInviteUser(Request $request)
    {
        $data = $request->validate([
            'id' => 'required|integer|exists:App\\Models\\User,id',
            'invite_user_id' => 'nullable|integer|different:id|exists:App\\Models\\User,id',
        ]);
        $parent = $data['invite_user_id'] ?? null;
        if ($this->hasInviteLoop((int) $data['id'], $parent)) {
            return $this->fail([422, '邀请关系不能形成循环']);
        }
        $user = User::findOrFail($data['id']);
        $user->invite_user_id = $parent;
        ModelWrite::save($user);
        return $this->success(true);
    }

    private function hasInviteLoop(int $userId, ?int $parent): bool
    {
        $visited = [$userId => true];
        for ($cursor = $parent; $cursor; $cursor = User::whereKey($cursor)->value('invite_user_id')) {
            if (isset($visited[$cursor])) {
                return true;
            }
            $visited[$cursor] = true;
        }
        return false;
    }

    public function update(UserUpdate $request)
    {
        $params = $request->validated();

        $user = User::find($request->input('id'));
        if (!$user) {
            return $this->fail([400202, '用户不存在']);
        }
        if (isset($params['email'])) {
            $existingUser = User::byEmail($params['email'])->first();
            if ($existingUser && $existingUser->id !== $user->id) {
                return $this->fail([400201, '邮箱已被使用']);
            }
        }
        // 处理密码
        if (isset($params['password'])) {
            $params['password'] = password_hash($params['password'], PASSWORD_DEFAULT);
            $params['password_algo'] = NULL;
        } else {
            unset($params['password']);
        }
        // 处理订阅计划
        if (isset($params['plan_id'])) {
            $plan = Plan::find($params['plan_id']);
            if (!$plan) {
                return $this->fail([400202, '订阅计划不存在']);
            }
            $params['group_id'] = $plan->group_id;
        } elseif (array_key_exists('plan_id', $params) && $user->plan_id !== null) {
            $params['group_id'] = null;
        }
        // 局部更新时，只有明确提交空值才解除邀请关系。
        if (array_key_exists('invite_user_email', $params)) {
            $email = $params['invite_user_email'];
            unset($params['invite_user_email']);
            $parent = $email ? User::byEmail($email)->value('id') : null;
            if ($email && !$parent) {
                return $this->fail([422, '邀请人邮箱不存在']);
            }
            if ($this->hasInviteLoop($user->id, $parent)) {
                return $this->fail([422, '邀请关系不能形成循环']);
            }
            $params['invite_user_id'] = $parent;
        }

        if (isset($params['balance'])) {
            $params['balance'] = (int) round($params['balance'] * 100);
        }
        if (isset($params['commission_balance'])) {
            $params['commission_balance'] = (int) round($params['commission_balance'] * 100);
        }

        $params = HookManager::filter('admin.user.update.params', $params, $request, $user);
        if (!array_diff_key($params, ['id' => true])) {
            return $this->fail([422, '没有可更新的用户字段']);
        }

        HookManager::call('admin.user.update.before', [
            'user' => $user,
            'params' => $params,
            'request' => $request,
        ]);

        try {
            DB::transaction(static function () use ($user, $params) {
                ModelWrite::save($user->fill($params));
                if ((int) ($params['banned'] ?? 0) === 1) {
                    (new AuthService($user))->removeAllSessions();
                }
            });
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '保存失败']);
        }

        HookManager::call('admin.user.update.after', [
            'user' => $user->refresh(),
            'params' => $params,
            'request' => $request,
        ]);

        return $this->success(true);
    }

    // Export users to CSV.
    public function dumpCSV(Request $request)
    {
        $scopeInfo = $this->resolveScope($request);
        $scope = $scopeInfo['scope'];
        $userIds = $scopeInfo['user_ids'];

        if ($scope === 'selected') {
            if (empty($userIds)) {
                return $this->fail([422, 'user_ids不能为空']);
            }
        }

        // 优化查询：使用with预加载plan关系，避免N+1问题
        $query = User::query()
            ->with('plan:id,name')
            ->orderBy('id', 'asc')
            ->select([
                'email',
                'balance',
                'commission_balance',
                'transfer_enable',
                'u',
                'd',
                'expired_at',
                'token',
                'plan_id'
            ]);

        if ($scope === 'selected') {
            $query->whereIn('id', $userIds);
        } elseif ($scope === 'filtered') {
            $this->applyFiltersAndSorts($request, $query);
        } // all: ignore filter/sort

        $filename = 'users_' . date('Y-m-d_His') . '.csv';

        return response()->streamDownload(function () use ($query) {
            // 打开输出流
            $output = fopen('php://output', 'w');

            // 添加BOM标记，确保Excel正确显示中文
            fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));

            // 写入CSV头部
            fputcsv($output, [
                '邮箱',
                '余额',
                '推广佣金',
                '总流量',
                '剩余流量',
                '套餐到期时间',
                '订阅计划',
                '订阅地址'
            ]);

            // 分批处理数据以减少内存使用
            $query->chunk(500, function ($users) use ($output) {
                foreach ($users as $user) {
                    try {
                        $row = [
                            $user->email,
                            number_format($user->balance / 100, 2),
                            number_format($user->commission_balance / 100, 2),
                            Helper::trafficConvert($user->transfer_enable),
                            Helper::trafficConvert($user->transfer_enable - ($user->u + $user->d)),
                            $user->expired_at ? date('Y-m-d H:i:s', $user->expired_at) : '长期有效',
                            $user->plan ? $user->plan->name : '无订阅',
                            Helper::getSubscribeUrl($user->token)
                        ];
                        fputcsv($output, $row);
                    } catch (\Exception $e) {
                        Log::error('CSV导出错误: ' . $e->getMessage(), [
                            'user_id' => $user->id,
                            'email' => $user->email
                        ]);
                        continue; // 继续处理下一条记录
                    }
                }

                // 清理内存
                gc_collect_cycles();
            });

            fclose($output);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"'
        ]);
    }

    public function generate(UserGenerate $request)
    {
        $count = (int) $request->input('generate_count', 0);
        $prefix = $request->input('email_prefix');
        $emails = [];
        for ($i = 1; $i <= max(1, $count); ++$i) {
            $local = $request->filled('email_prefix')
                ? $prefix . ($count ? '_' . $i : '')
                : Helper::randomChar(6);
            $emails[] = User::normalizeEmail($local . '@' . $request->input('email_suffix'));
        }

        $existing = User::whereIn('email', $emails)->value('email');
        if ($existing !== null) {
            return $this->fail([400201, $count ? '邮箱 ' . $existing . ' 已存在于系统中' : '邮箱已存在于系统中']);
        }

        $userService = app(UserService::class);
        // Omitted on older forms. Explicit null in the admin form means no subscription.
        $allowTrial = !$request->has('plan_id');
        try {
            $users = DB::transaction(function () use ($emails, $request, $userService, $allowTrial) {
                $users = [];
                foreach ($emails as $email) {
                    $user = $userService->createUser([
                        'email' => $email,
                        'password' => $request->input('password') ?? $email,
                        'plan_id' => $request->input('plan_id'),
                        'expired_at' => $request->input('expired_at'),
                    ], $allowTrial);
                    if (!$user->save()) {
                        throw new \RuntimeException('生成失败');
                    }
                    $users[] = $user;
                }
                return $users;
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            return $this->fail([400201, '邮箱已存在于系统中']);
        } catch (\Exception $e) {
            return $this->fail([500, '生成失败']);
        }

        if (!$count) {
            return $this->success(true);
        }

        // 判断是否导出 CSV
        if ($request->boolean('download_csv')) {
            $headers = [
                'Content-Type' => 'text/csv',
                'Content-Disposition' => 'attachment; filename="users.csv"',
            ];
            $callback = function () use ($users, $request) {
                $handle = fopen('php://output', 'w');
                fputcsv($handle, ['账号', '密码', '过期时间', 'UUID', '创建时间', '订阅地址']);
                foreach ($users as $user) {
                    $expireDate = $user['expired_at'] === NULL ? '长期有效' : date('Y-m-d H:i:s', $user['expired_at']);
                    $createDate = date('Y-m-d H:i:s', $user['created_at']);
                    $password = $request->input('password') ?? $user['email'];
                    $subscribeUrl = Helper::getSubscribeUrl($user['token']);
                    fputcsv($handle, [$user['email'], $password, $expireDate, $user['uuid'], $createDate, $subscribeUrl]);
                }
                fclose($handle);
            };
            return response()->streamDownload($callback, 'users.csv', $headers);
        }

        // 默认返回 JSON
        $data = collect($users)->map(function ($user) use ($request) {
            return [
                'email' => $user['email'],
                'password' => $request->input('password') ?? $user['email'],
                'expired_at' => $user['expired_at'] === NULL ? '长期有效' : date('Y-m-d H:i:s', $user['expired_at']),
                'uuid' => $user['uuid'],
                'created_at' => date('Y-m-d H:i:s', $user['created_at']),
                'subscribe_url' => Helper::getSubscribeUrl($user['token']),
            ];
        });
        return response()->json([
            'code' => 0,
            'message' => '批量生成成功',
            'data' => $data,
        ]);
    }

    public function sendMail(UserSendMail $request)
    {
        ini_set('memory_limit', '-1');
        $scopeInfo = $this->resolveScope($request);
        $scope = $scopeInfo['scope'];
        $userIds = $scopeInfo['user_ids'];

        if ($scope === 'selected') {
            if (empty($userIds)) {
                return $this->fail([422, 'user_ids不能为空']);
            }
        }

        $builder = User::query()
            ->with('plan:id,name')
            ->orderBy('id', 'desc');

        if ($scope === 'filtered') {
            $this->applyFilters($request, $builder);
        } elseif ($scope === 'selected') {
            $builder->whereIn('id', $userIds);
        } // all: ignore filter/sort

        $subject = $request->input('subject');
        $content = $request->input('content');
        if ($scope === 'selected' && (clone $builder)->count() !== count($userIds)) {
            return $this->fail([409, '部分收件人已不存在，邮件未发送，请刷新用户列表后重试。']);
        }
        $appName = admin_setting('app_name', 'XBoard');
        $appUrl = url('/');

        $chunkSize = 1000;

        $queued = 0;
        $completed = $builder->chunkByIdDesc($chunkSize, function ($users) use ($subject, $content, $appName, $appUrl, &$queued) {
            foreach ($users as $user) {
                $vars = [
                    'app.name' => $appName,
                    'app.url' => $appUrl,
                    'now' => now()->format('Y-m-d H:i:s'),
                    'user.id' => $user->id,
                    'user.email' => $user->email,
                    'user.uuid' => $user->uuid,
                    'user.plan_name' => $user->plan->name ?? '',
                    'user.expired_at' => $user->expired_at ? date('Y-m-d H:i:s', $user->expired_at) : '',
                    'user.transfer_enable' => (int) ($user->transfer_enable ?? 0),
                    'user.transfer_used' => $user->getTotalUsedTraffic(),
                    'user.transfer_left' => $user->getRemainingTraffic(),
                ];

                $templateValue = [
                    'name' => $appName,
                    'url' => $appUrl,
                    'content' => $content,
                    'vars' => $vars,
                    'content_mode' => 'text',
                ];

                $job = new SendEmailJob([
                    'email' => $user->email,
                    'subject' => $subject,
                    'template_name' => 'notify',
                    'template_value' => $templateValue
                ], 'send_email_mass');
                try {
                    if (\Illuminate\Support\Facades\Bus::dispatch($job) === false) {
                        return false;
                    }
                    $queued++;
                } catch (\Throwable $error) {
                    report($error);
                    return false;
                }
            }
            return true;
        });

        if (!$completed || ($scope === 'selected' && $queued !== count($userIds))) {
            return $this->fail([500, "发送已中断，已确认提交 {$queued} 封，请核对邮件记录后再操作。"]);
        }
        if (!$queued) {
            return $this->fail([422, '没有符合条件的收件人，邮件未发送。']);
        }
        return $this->success(true);
    }

    public function ban(Request $request)
    {
        $scopeInfo = $this->resolveScope($request);
        $scope = $scopeInfo['scope'];
        $userIds = $scopeInfo['user_ids'];

        if ($scope === 'selected') {
            if (empty($userIds)) {
                return $this->fail([422, 'user_ids不能为空']);
            }
        }

        // Keep the same population as batch unban. The staff and administrator
        // exclusions apply to the entire filter, including its OR conditions.
        $builder = User::query()->where('is_admin', 0)->where('is_staff', 0);

        if ($scope === 'filtered') {
            $builder->where(function ($query) use ($request) {
                $this->applyFilters($request, $query);
            });
        } elseif ($scope === 'selected') {
            $builder->whereIn('id', $userIds);
        } // all: ignore filter/sort

        try {
            DB::transaction(function () use ($builder): void {
                $members = $builder->orderBy('id')->lockForUpdate()->pluck('group_id', 'id');
                if ($members->isEmpty()) {
                    throw ValidationException::withMessages(['scope' => '所选范围内没有可封禁的普通用户。']);
                }
                foreach ($members->keys()->chunk(500) as $chunk) {
                    User::whereKey($chunk->all())->update(['banned' => 1]);
                    \Laravel\Sanctum\PersonalAccessToken::where('tokenable_type', (new User())->getMorphClass())
                        ->whereIn('tokenable_id', $chunk)->delete();
                }
                NodeGroupSyncJob::schedule($members);
            });
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '处理失败']);
        }
        return $this->success(true);
    }

    // Delete user and related data.
    public function destroy(Request $request)
    {
        $request->validate([
            'id' => 'required|exists:App\Models\User,id'
        ], [
            'id.required' => '用户ID不能为空',
            'id.exists' => '用户不存在'
        ]);
        $user = User::findOrFail($request->input('id'));
        HookManager::call('admin.user.destroy.before', [
            'user' => $user,
            'request' => $request,
        ]);

        try {
            DB::transaction(static function () use ($user) {
                $user->orders()->delete();
                $user->codes()->delete();
                $user->stat()->delete();
                $user->tickets()->delete();
                ModelWrite::delete($user);
            });
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '删除失败']);
        }
        HookManager::call('admin.user.destroy.after', [
            'user' => $user,
            'request' => $request,
        ]);

        return $this->success(true);
    }
}
