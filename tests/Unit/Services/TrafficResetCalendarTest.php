<?php

namespace Tests\Unit\Services;

use App\Models\Plan;
use App\Models\User;
use App\Services\TrafficResetService;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TrafficResetCalendarTest extends TestCase
{
    public static function periods(): array
    {
        return [
            'end of January' => [Plan::RESET_TRAFFIC_FIRST_DAY_MONTH, '2027-01-31 22:15:30', '2028-12-31 12:00:00', '2027-02-01 00:00:00'],
            'year boundary' => [Plan::RESET_TRAFFIC_FIRST_DAY_MONTH, '2027-12-31 22:15:30', '2028-12-31 12:00:00', '2028-01-01 00:00:00'],
            'short current month' => [Plan::RESET_TRAFFIC_MONTHLY, '2027-02-01 12:00:00', '2027-05-31 09:13:47', '2027-02-28 09:13:47'],
            'short following month' => [Plan::RESET_TRAFFIC_MONTHLY, '2027-01-31 09:13:47', '2027-05-31 09:13:47', '2027-02-28 09:13:47'],
            'last day has passed' => [Plan::RESET_TRAFFIC_MONTHLY, '2027-02-28 09:13:47', '2027-05-31 09:13:47', '2027-03-31 09:13:47'],
            'leap February' => [Plan::RESET_TRAFFIC_MONTHLY, '2028-02-29 09:13:46', '2028-05-31 09:13:47', '2028-02-29 09:13:47'],
            'annual February 29' => [Plan::RESET_TRAFFIC_YEARLY, '2027-01-05 17:00:00', '2028-02-29 18:20:45', '2027-02-28 18:20:45'],
            'restore leap day' => [Plan::RESET_TRAFFIC_YEARLY, '2027-02-28 18:20:45', '2032-02-29 18:20:45', '2028-02-29 18:20:45'],
            'yearly from 31st to 30 day month' => [Plan::RESET_TRAFFIC_YEARLY, '2027-03-31 10:00:00', '2029-04-10 17:45:00', '2027-04-10 17:45:00'],
            'first day next year' => [Plan::RESET_TRAFFIC_FIRST_DAY_YEAR, '2027-12-31 23:59:59', '2029-05-30 01:02:03', '2028-01-01 00:00:00'],
            'no reset' => [Plan::RESET_TRAFFIC_NEVER, '2027-01-31 10:00:00', '2030-05-31 14:58:00', null],
            'no expiry' => [Plan::RESET_TRAFFIC_MONTHLY, '2027-01-31 10:00:00', null, null],
        ];
    }

    #[DataProvider('periods')]
    public function test_period_is_clamped_before_comparing_with_now(int $type, string $now, ?string $expires, ?string $expected): void
    {
        $tz = 'Asia/Shanghai';
        config(['app.timezone' => $tz]);
        $user = new User();
        $user->setRelation('plan', (new Plan())->forceFill(['reset_traffic_method' => $type]));
        $user->expired_at = $expires ? Carbon::parse($expires, $tz)->timestamp : null;
        Carbon::setTestNow(Carbon::parse($now, $tz));
        try {
            $actual = (new TrafficResetService())->calculateNextResetTime($user);
            $this->assertSame($expected, $actual?->toDateTimeString());
            if ($actual !== null) {
                $this->assertSame($tz, $actual->timezoneName);
                $this->assertGreaterThan(Carbon::now($tz)->timestamp, $actual->timestamp);
            }
        } finally {
            Carbon::setTestNow();
        }
    }
}
