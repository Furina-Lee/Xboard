<?php

namespace App\Support;

use App\Models\User;

/** 金额用分，分销比例用万分之一，避免各数据库对小数金额的取整方式不同。 */
final class CommissionCalculator
{
    public static function rateFor(User $inviter): int
    {
        return (int) ($inviter->commission_rate ?? admin_setting('invite_commission', 10));
    }

    public static function amount(int $cents, int $basisPoints): int
    {
        return intdiv(max(0, $cents) * max(0, $basisPoints) + 5000, 10000);
    }

    /** @return list<int> */
    public static function levels(array $settings = []): array
    {
        $read = static fn (string $key) => array_key_exists($key, $settings) ? $settings[$key] : admin_setting($key, 0);
        if (!(int) $read('commission_distribution_enable')) {
            return [10000];
        }
        return array_map(static fn (int $level) => (int) round((float) $read('commission_distribution_l' . $level) * 100), [1, 2, 3]);
    }

    /** @return list<int> */
    public static function split(int $cents): array
    {
        $shares = [];
        $allocated = 0;
        $cumulative = 0;
        foreach (self::levels() as $rate) {
            // 按累计比例取整，避免分开四舍五入后把 1 分按 50/50 发成 2 分。
            $cumulative += max(0, $rate);
            $next = self::amount($cents, $cumulative);
            $shares[] = $next - $allocated;
            $allocated = $next;
        }
        return $shares;
    }
}
