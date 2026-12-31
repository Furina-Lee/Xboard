<?php

namespace App\Support;

final class PaymentFee
{
    private const MAX_CENTS = 2147483647; // v2_order.total_amount and handling_amount are signed INTs.

    /**
     * Return the fee in cents, or null if the channel cannot quote this amount.
     * The gateway deducts both the fixed fee and a percentage of the gross payment.
     */
    public static function calculate(int $net, mixed $fixed, mixed $percent): ?int
    {
        if ($net === 0) {
            return 0;
        }
        $fixed ??= 0;
        $percent ??= 0;
        if ($net < 0 || $net > self::MAX_CENTS
            || !is_numeric($fixed) || !preg_match('/\A[0-9]+\z/', (string) $fixed) || $fixed > self::MAX_CENTS
            || !is_numeric($percent) || !preg_match('/\A([0-9]+)(?:\.([0-9]{1,2}))?\z/', (string) $percent, $parts)
            || (int) $parts[1] >= 100) {
            return null;
        }

        // Use basis points and round (net + fixed) / (1 - rate) once, to the nearest cent.
        $rate = (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
        $divisor = 10000 - $rate;
        $gross = intdiv(($net + (int) $fixed) * 10000 + intdiv($divisor, 2), $divisor);
        $fee = $gross - $net;

        return $fee <= self::MAX_CENTS ? $fee : null;
    }
}
