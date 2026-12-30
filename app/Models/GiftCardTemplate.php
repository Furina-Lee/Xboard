<?php

namespace App\Models;

use App\Exceptions\ApiException;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * App\Models\GiftCardTemplate
 *
 * @property int $id
 * @property string $name 礼品卡名称
 * @property string|null $description 礼品卡描述
 * @property int $type 卡片类型
 * @property boolean $status 状态
 * @property array|null $conditions 使用条件配置
 * @property array $rewards 奖励配置
 * @property array|null $limits 限制条件
 * @property array|null $special_config 特殊配置
 * @property string|null $icon 卡片图标
 * @property string $theme_color 主题色
 * @property int $sort 排序
 * @property int $admin_id 创建管理员ID
 * @property int $created_at
 * @property int $updated_at
 */
class GiftCardTemplate extends Model
{
    protected $table = 'v2_gift_card_template';
    protected $dateFormat = 'U';

    // 卡片类型常量
    const TYPE_GENERAL = 1;         // 通用礼品卡
    const TYPE_PLAN = 2;            // 套餐礼品卡
    const TYPE_MYSTERY = 3;         // 盲盒礼品卡

    protected $fillable = [
        'name',
        'description',
        'type',
        'status',
        'conditions',
        'rewards',
        'limits',
        'special_config',
        'icon',
        'background_image',
        'theme_color',
        'sort',
        'admin_id'
    ];

    protected $casts = [
        'type' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'conditions' => 'array',
        'rewards' => 'array',
        'limits' => 'array',
        'special_config' => 'array',
        'status' => 'boolean'
    ];

    /**
     * 获取卡片类型映射
     */
    public static function getTypeMap(): array
    {
        return [
            self::TYPE_GENERAL => '通用礼品卡',
            self::TYPE_PLAN => '套餐礼品卡',
            self::TYPE_MYSTERY => '盲盒礼品卡',
        ];
    }

    /**
     * 获取类型名称
     */
    public function getTypeNameAttribute(): string
    {
        return self::getTypeMap()[$this->type] ?? '未知类型';
    }

    /**
     * 关联兑换码
     */
    public function codes(): HasMany
    {
        return $this->hasMany(GiftCardCode::class, 'template_id');
    }

    /**
     * 关联使用记录
     */
    public function usages(): HasMany
    {
        return $this->hasMany(GiftCardUsage::class, 'template_id');
    }

    /**
     * 关联统计数据
     */
    public function stats(): HasMany
    {
        return $this->hasMany(GiftCardUsage::class, 'template_id');
    }

    /**
     * 检查是否可用
     */
    public function isAvailable(): bool
    {
        return $this->status;
    }

    /**
     * Include every possible draw so a bad prize cannot fail only some redemptions.
     *
     * @return list<int>
     */
    public function rewardPlanIds(): array
    {
        $rewards = $this->rewards;
        $ids = [];
        if ($this->type === self::TYPE_PLAN || isset($rewards['plan_id'])) {
            $ids[] = (int) filter_var($rewards['plan_id'] ?? null, FILTER_VALIDATE_INT);
        }
        if ($this->type === self::TYPE_MYSTERY) {
            foreach ((array) ($rewards['random_rewards'] ?? []) as $draw) {
                if (isset($draw['plan_id'])) {
                    $ids[] = (int) filter_var($draw['plan_id'], FILTER_VALIDATE_INT);
                }
            }
        }
        return array_values(array_unique($ids));
    }

    public function hasValidRewardPlans(): bool
    {
        $ids = $this->rewardPlanIds();
        // Lock the actual rows while issuing a batch. An aggregate count cannot lock rows in PostgreSQL.
        return !$ids || array_diff($ids, Plan::whereKey($ids)->sharedLock()->pluck('id')->all()) === [];
    }

    /**
     * 检查用户是否满足使用条件
     */
    public function checkUserConditions(User $user): bool
    {
        switch ($this->type) {
            case self::TYPE_GENERAL:
                if (!$this->canReceive($user, $this->rewards ?? [])) {
                    return false;
                }
                break;
            case self::TYPE_MYSTERY:
                // Check the whole pool before drawing. Skipping individual outcomes would change the odds.
                $pool = $this->rewards['random_rewards'] ?? null;
                if (!is_array($pool) || !$pool) {
                    return false;
                }
                foreach ($pool as $reward) {
                    if (!is_array($reward) || !$this->canReceive($user, $reward)) {
                        return false;
                    }
                }
                break;
            case self::TYPE_PLAN:
                if ($user->isActive()) {
                    return false;
                }
                break;
        }

        $conditions = $this->conditions ?? [];

        // 检查新用户条件
        if (isset($conditions['new_user_only']) && $conditions['new_user_only']) {
            $maxDays = $conditions['new_user_max_days'] ?? 7;
            if ($user->created_at < (time() - ($maxDays * 86400))) {
                return false;
            }
        }

        // 检查付费用户条件
        if (isset($conditions['paid_user_only']) && $conditions['paid_user_only']) {
            $paidOrderExists = $user->orders()->where('status', Order::STATUS_COMPLETED)->exists();
            if (!$paidOrderExists) {
                return false;
            }
        }

        // 检查允许的套餐
        if (!empty($conditions['allowed_plans']) && !in_array($user->plan_id, (array) $conditions['allowed_plans'])) {
            return false;
        }
        if ($user->plan_id && in_array($user->plan_id, (array) ($conditions['disallowed_plans'] ?? []))) {
            return false;
        }

        // 检查是否需要邀请人
        if (isset($conditions['require_invite']) && $conditions['require_invite']) {
            if (!$user->invite_user_id) {
                return false;
            }
        }

        return true;
    }

    private function canReceive(User $user, array $reward): bool
    {
        if (!$user->plan_id && empty($reward['plan_id']) && (
            ($reward['transfer_enable'] ?? 0) > 0 || ($reward['expire_days'] ?? 0) > 0
            || ($reward['device_limit'] ?? 0) > 0 || !empty($reward['reset_package'])
        )) {
            return false;
        }
        return $this->hasReward($this->applicableRewards($user, $reward));
    }

    private function applicableRewards(User $user, array $reward): array
    {
        if ($user->plan_id && empty($reward['plan_id'])) {
            // A finite top-up must never replace an existing unlimited entitlement.
            if ($user->expired_at === null) {
                unset($reward['expire_days']);
            }
            if (!$user->device_limit) {
                unset($reward['device_limit']);
            }
        }
        return $reward;
    }

    /**
     * 计算实际奖励
     */
    public function calculateActualRewards(User $user, bool $preview = false): array
    {
        $actualRewards = $this->applicableRewards($user, $this->rewards ?? []);
        if ($this->type === self::TYPE_PLAN) {
            $actualRewards['plan_validity_days'] = $this->planValidityDays();
        }

        // 处理盲盒随机奖励
        if ($this->type === self::TYPE_MYSTERY) {
            $randomRewards = $this->rewards['random_rewards'] ?? [];
            if (!is_array($randomRewards) || !$randomRewards) {
                throw new ApiException('盲盒暂未设置奖励，请联系管理员');
            }
            $totalWeight = 0;
            foreach ($randomRewards as $index => $reward) {
                if (!is_array($reward) || !$this->hasReward($reward)) {
                    throw new ApiException('盲盒奖励内容为空，请联系管理员');
                }
                $randomRewards[$index] = $this->applicableRewards($user, $reward);
                $weight = filter_var($reward['weight'] ?? null, FILTER_VALIDATE_INT);
                if (!$weight || $weight < 1 || $weight > PHP_INT_MAX - $totalWeight) {
                    throw new ApiException('盲盒奖励权重无效，请联系管理员');
                }
                $totalWeight += $weight;
            }
            $actualRewards['random_rewards'] = $randomRewards;
            if (!$preview) {
                $random = random_int(1, $totalWeight);
                foreach ($randomRewards as $reward) {
                    $random -= (int) $reward['weight'];
                    if ($random <= 0) {
                        $actualRewards = array_merge($actualRewards, $reward);
                        unset($actualRewards['weight']);
                        break;
                    }
                }
            }
        }

        // 处理节日等特殊奖励(通用逻辑)
        if (isset($this->special_config['festival_bonus'])) {
            $now = time();
            $festivalConfig = $this->special_config;

            if (isset($festivalConfig['start_time']) && isset($festivalConfig['end_time'])) {
                if ($now >= $festivalConfig['start_time'] && $now <= $festivalConfig['end_time']) {
                    $bonus = data_get($festivalConfig, 'festival_bonus', 1.0);
                    if ($bonus > 1.0) {
                        // Only multiply quantities. Plan IDs and invite percentages are not rewards.
                        foreach (['balance', 'transfer_enable', 'device_limit', 'expire_days', 'plan_validity_days'] as $key) {
                            if (is_numeric($actualRewards[$key] ?? null)) {
                                $actualRewards[$key] = self::scaleReward($actualRewards[$key], $bonus);
                            }
                        }
                    }
                }
            }
        }

        if (!$preview && !$this->hasReward($actualRewards)) {
            throw new ApiException('礼品卡暂未设置奖励，请联系管理员');
        }
        return $actualRewards;
    }

    /** Keep the existing whole-unit truncation without losing a cent to binary floating point. */
    public static function scaleReward(int|float|string $quantity, int|float|string $multiplier): int
    {
        return BigDecimal::of((string) $quantity)
            ->multipliedBy((string) $multiplier)
            ->toScale(0, RoundingMode::Down)
            ->toInt();
    }

    private function hasReward(array $reward): bool
    {
        foreach (['balance', 'transfer_enable', 'expire_days', 'device_limit', 'plan_id'] as $key) {
            if (is_numeric($reward[$key] ?? null) && $reward[$key] > 0) {
                return true;
            }
        }
        return !empty($reward['reset_package']);
    }

    // Resolve the same duration for preview and fulfilment before applying any festival bonus.
    private function planValidityDays(): int
    {
        $days = $this->rewards['plan_validity_days'] ?? 0;
        if ($days !== '' && (filter_var($days, FILTER_VALIDATE_INT) === false || $days < 0)) {
            throw new ApiException('礼品卡套餐有效期无效，请联系管理员');
        }
        if ((int) $days > 0) {
            return (int) $days;
        }
        $plan = Plan::find($this->rewards['plan_id'] ?? 0) ?? throw new ApiException('礼品卡对应的套餐不存在，请联系管理员');
        $active = $plan->getActivePeriods();
        $terms = array_filter(array_column($active, 'days'), fn (int $days) => $days > 0);
        if ($terms) {
            return min($terms);
        }
        if (isset($active[Plan::PERIOD_ONETIME])) {
            return 0;
        }
        throw new ApiException('无法确定礼品卡套餐有效期，请联系管理员');
    }

    /**
     * 检查使用频率限制
     */
    public function checkUsageLimit(User $user): bool
    {
        $limits = $this->limits ?? [];

        // 检查每用户最大使用次数
        if (isset($limits['max_use_per_user'])) {
            $usedCount = $this->usages()
                ->where('user_id', $user->id)
                ->count();
            if ($usedCount >= $limits['max_use_per_user']) {
                return false;
            }
        }

        // 检查冷却时间
        if (isset($limits['cooldown_hours'])) {
            $lastUsage = $this->usages()
                ->where('user_id', $user->id)
                ->orderBy('created_at', 'desc')
                ->first();

            if ($lastUsage && isset($lastUsage->created_at)) {
                $cooldownTime = $lastUsage->created_at + ($limits['cooldown_hours'] * 3600);
                if (time() < $cooldownTime) {
                    return false;
                }
            }
        }

        return true;
    }
}
