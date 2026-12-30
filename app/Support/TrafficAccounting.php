<?php

namespace App\Support;

final class TrafficAccounting
{
    /** Use the same whole-byte increment for usage and reports on every database. */
    public static function weightedBytes(int $bytes, float $rate): int
    {
        if ($rate === 1.0) {
            return $bytes;
        }
        return (int) round($bytes * $rate, 0, PHP_ROUND_HALF_UP);
    }

    public static function periodStart(string $type): int
    {
        $at = now();
        return ($type === 'm' ? $at->startOfMonth() : $at->startOfDay())->timestamp;
    }
}
