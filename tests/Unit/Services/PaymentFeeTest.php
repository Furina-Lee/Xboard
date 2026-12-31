<?php

namespace Tests\Unit\Services;

use App\Support\PaymentFee;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PaymentFeeTest extends TestCase
{
    public static function examples(): array
    {
        return json_decode(file_get_contents(__DIR__ . '/../../Fixtures/payment-fees.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    #[DataProvider('examples')]
    public function test_matches_user_checkout(int $net, mixed $fixed, mixed $percent, ?int $expected): void
    {
        $this->assertSame($expected, PaymentFee::calculate($net, $fixed, $percent));
    }

    public function test_deducting_the_channel_fees_restores_the_net_amount(): void
    {
        foreach ([1, 2, 29, 500, 2000, 3157, 97865] as $net) {
            foreach ([0, 1, 123, 500, 1000, 2000, 3333, 4999, 6667, 9999] as $rate) {
                $fixed = 29;
                $fee = PaymentFee::calculate($net, $fixed, $rate / 100);
                $this->assertNotNull($fee);
                $gross = $net + $fee;
                $this->assertSame($net, $gross - $fixed - intdiv($gross * $rate + 5000, 10000));
            }
        }
    }
}
