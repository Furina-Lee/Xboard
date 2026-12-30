<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Jobs\OrderHandleJob;
use App\Models\Order;
use App\Models\Plan;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Support\CommissionCalculator;
use App\Utils\Helper;
use Brick\Math\BigInteger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Services\PlanService;

class OrderService
{
    const STR_TO_TIME = [
        Plan::PERIOD_MONTHLY => 1,
        Plan::PERIOD_QUARTERLY => 3,
        Plan::PERIOD_HALF_YEARLY => 6,
        Plan::PERIOD_YEARLY => 12,
        Plan::PERIOD_TWO_YEARLY => 24,
        Plan::PERIOD_THREE_YEARLY => 36
    ];
    public $order;
    public $user;

    public function __construct(Order $order)
    {
        $this->order = $order;
    }

    private function lockCurrentOrder(): ?Order
    {
        return Order::whereKey($this->order->id)
            ->lockForUpdate()
            ->first();
    }

    private function lockCurrentOrderWhenStatus(int $status): ?Order
    {
        return Order::whereKey($this->order->id)
            ->where('status', $status)
            ->lockForUpdate()
            ->first();
    }

    /**
     * Create an order from a request.
     *
     * @param User $user
     * @param Plan $plan
     * @param string $period
     * @param string|null $couponCode
     * @return Order
     * @throws ApiException
     */
    public static function createFromRequest(
        User $user,
        Plan $plan,
        string $period,
        ?string $couponCode = null,
        ?int $expectedAmount = null,
        ?int $expectedBalance = null,
        ?int $expectedSubtotal = null,
    ): Order {
        $userService = app(UserService::class);
        $planService = new PlanService($plan);

        $planService->validatePurchase($user, $period);
        HookManager::call('order.create.before', [$user, $plan, $period, $couponCode]);

        return DB::transaction(function () use ($user, $plan, $period, $couponCode, $userService, $expectedAmount, $expectedBalance, $expectedSubtotal) {
            $user = User::lockForUpdate()->find($user->id);
            if (!$user) {
                throw new ApiException(__('The user does not exist'));
            }

            if ($userService->isNotCompleteOrderByUserId($user->id)) {
                throw new ApiException(__('You have an unpaid or pending order, please try again later or cancel it'));
            }

            // A price or sale flag can change while this request is waiting on
            // the buyer's other order. Compare only the requested price: a
            // newly created model may omit default columns present in SQL.
            $current = Plan::sharedLock()->find($plan->id);
            $periodKey = PlanService::getPeriodKey($period);
            if (!$current || ($current->prices[$periodKey] ?? null) !== ($plan->getOriginal('prices')[$periodKey] ?? null)) {
                throw new ApiException('套餐信息已变化，请重新确认后再下单。', 409);
            }
            // Re-apply in-memory changes made by order.create.before.
            $current->setRawAttributes(array_replace($current->getAttributes(), $plan->getDirty()));
            $plan = $current;
            (new PlanService($plan))->validatePurchase($user, $period);
            [$orderService, $quote] = self::price($user, $plan, $period, $couponCode, true);
            $order = $orderService->order;
            if (($expectedAmount !== null && $expectedAmount !== $quote['payable_amount'])
                || ($expectedBalance !== null && $expectedBalance !== $quote['balance_amount'])
                || ($expectedSubtotal !== null && $expectedSubtotal !== $quote['original_amount'] - $quote['coupon_amount'])) {
                // Older themes only supply expected_amount and expect HTTP 400.
                $legacyQuote = $expectedBalance === null && $expectedSubtotal === null;
                throw new ApiException('订单金额已变化，请重新确认后再下单。', $legacyQuote ? 400 : 409);
            }
            $order->trade_no = Helper::generateOrderNo();
            if ($quote['balance_amount'] > 0) {
                if (!$userService->addBalance($user->id, -$quote['balance_amount'])) {
                    throw new ApiException(__('Insufficient balance'));
                }
                $order->balance_amount = $quote['balance_amount'];
                $order->total_amount = $quote['payable_amount'];
            }

            $orderService->setInvite(user: $user);

            if (!$order->save()) {
                throw new ApiException(__('Failed to create order'));
            }

            HookManager::call('order.create.after', $order);
            // 兼容旧钩子
            HookManager::call('order.after_create', $order);

            return $order;
        });
    }

    public function open(): void
    {
        $openedOrder = DB::transaction(function () {
            $order = $this->lockCurrentOrderWhenStatus(Order::STATUS_PROCESSING);
            if (!$order) {
                return null;
            }

            $plan = Plan::find($order->plan_id);
            if (!$plan) {
                throw new \RuntimeException('订阅不存在');
            }

            HookManager::call('order.open.before', $order);

            $this->user = User::lockForUpdate()->find($order->user_id);
            if (!$this->user) {
                throw new \RuntimeException('订单用户不存在');
            }

            if ($order->surplus_credit) {
                $this->user->balance += $order->surplus_credit;
            }

            if ($order->surplus_order_ids) {
                Order::whereIn('id', $order->surplus_order_ids)
                    ->update(['status' => Order::STATUS_DISCOUNTED]);
            }

            $reset = match (PlanService::getPeriodKey((string) $order->period)) {
                Plan::PERIOD_ONETIME => $this->buyByOneTime($plan),
                Plan::PERIOD_RESET_TRAFFIC => true,
                default => $this->buyByPeriod($order, $plan),
            };

            $this->setSpeedLimit($plan->speed_limit);
            $this->setDeviceLimit($plan->device_limit);

            // Initial activation and the optional order event can both request a reset.
            // Apply it once, with the new plan and expiry, before marking the order completed.
            if ($reset || $this->orderResetsTraffic($order)) {
                if ((int) $this->user->plan_id === (int) $plan->id) {
                    $this->user->setRelation('plan', $plan);
                }
                if (!app(TrafficResetService::class)->performReset($this->user, TrafficResetLog::SOURCE_ORDER)) {
                    throw new \RuntimeException('订单流量重置失败');
                }
            }

            if (!$this->user->save()) {
                throw new \RuntimeException('用户信息保存失败');
            }

            $order->status = Order::STATUS_COMPLETED;
            if (!$order->save()) {
                throw new \RuntimeException('订单信息保存失败');
            }

            return $order;
        });

        if (!$openedOrder) {
            return;
        }

        $order = $openedOrder;
        $this->order = $order;

        HookManager::call('order.open.after', $order);
    }

    private function orderResetsTraffic(Order $order): bool
    {
        $eventId = match ((int) $order->type) {
            Order::TYPE_NEW_PURCHASE => admin_setting('new_order_event_id', 0),
            Order::TYPE_RENEWAL => admin_setting('renew_order_event_id', 0),
            Order::TYPE_UPGRADE => admin_setting('change_order_event_id', 0),
            default => 0,
        };

        return (int) $eventId === 1;
    }


    public function setOrderType(User $user)
    {
        $order = $this->order;
        if (PlanService::getPeriodKey($order->period) === Plan::PERIOD_RESET_TRAFFIC) {
            $order->type = Order::TYPE_RESET_TRAFFIC;
        } else if ($user->plan_id !== NULL && (int) $order->plan_id !== (int) $user->plan_id && ($user->expired_at > time() || $user->expired_at === NULL)) {
            if (!(int) admin_setting('plan_change_enable', 1))
                throw new ApiException('目前不允许更改订阅，请联系客服或提交工单操作');
            $currentPlan = Plan::find($user->plan_id);
            $newPlan = Plan::findOrFail($order->plan_id);
            $sameCategory = ($user->expired_at === null) === (PlanService::getPeriodKey($order->period) === Plan::PERIOD_ONETIME);
            if ($currentPlan && $sameCategory && $newPlan->transfer_enable < $currentPlan->transfer_enable) {
                throw new ApiException('当前订阅未到期，不支持降级更换套餐，请到期后再购买或联系客服');
            }
            $order->type = Order::TYPE_UPGRADE;
            $order->surplus_amount = 0;
            if ((int) admin_setting('surplus_enable', 1)) {
                $this->getSurplusValue($user, $order);
            }
            // Round the cap down to whole cents. Previously issued orders keep their original credit.
            $order->surplus_amount = min((int) $order->surplus_amount, intdiv((int) $order->total_amount, 2));
            $order->surplus_credit = 0;
            $order->total_amount -= $order->surplus_amount;
        } else if (($user->expired_at === null || $user->expired_at > time()) && $order->plan_id == $user->plan_id) { // 用户订阅未过期或按流量订阅 且购买订阅与当前订阅相同 === 续费
            $order->type = Order::TYPE_RENEWAL;
        } else { // 新购
            $order->type = Order::TYPE_NEW_PURCHASE;
        }
    }

    public function setVipDiscount(User $user)
    {
        $order = $this->order;
        if ($user->discount) {
            $order->discount_amount = $order->discount_amount + ($order->total_amount * ($user->discount / 100));
        }
        $order->discount_amount = min($order->total_amount, max(0, (int) round($order->discount_amount ?? 0)));
        $order->total_amount -= $order->discount_amount;
    }

    public function setInvite(User $user): void
    {
        $order = $this->order;
        if ($user->invite_user_id && ($order->total_amount <= 0))
            return;
        $order->invite_user_id = $user->invite_user_id;
        $inviter = User::find($user->invite_user_id);
        if (!$inviter)
            return;
        $commissionType = (int) $inviter->commission_type;
        if ($commissionType === User::COMMISSION_TYPE_SYSTEM) {
            $commissionType = (bool) admin_setting('commission_first_time_enable', true) ? User::COMMISSION_TYPE_ONETIME : User::COMMISSION_TYPE_PERIOD;
        }
        $isCommission = false;
        switch ($commissionType) {
            case User::COMMISSION_TYPE_PERIOD:
                $isCommission = true;
                break;
            case User::COMMISSION_TYPE_ONETIME:
                $isCommission = !$this->haveValidOrder($user);
                break;
        }

        if (!$isCommission)
            return;
        $order->commission_balance = CommissionCalculator::amount(
            (int) $order->total_amount,
            CommissionCalculator::rateFor($inviter) * 100
        );
    }

    private function haveValidOrder(User $user): Order|null
    {
        return Order::where('user_id', $user->id)
            ->whereNotIn('status', [Order::STATUS_PENDING, Order::STATUS_CANCELLED])
            ->first();
    }

    /**
     * 最近一次新购或换购及之后的续费。重置包不延长套餐，也不打断连续续费。
     *
     * @return list<Order>
     */
    private function currentSubscriptionOrders(User $user): array
    {
        $reset = [Plan::PERIOD_RESET_TRAFFIC, PlanService::getLegacyPeriod(Plan::PERIOD_RESET_TRAFFIC)];
        $history = Order::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [Order::STATUS_COMPLETED, Order::STATUS_DISCOUNTED])
            ->whereNotIn('period', $reset)
            ->lazyByIdDesc(50);

        $orders = [];
        foreach ($history as $source) {
            $period = PlanService::getPeriodKey($source->period);
            $oneTime = $period === Plan::PERIOD_ONETIME;
            if ((int) $source->status !== Order::STATUS_COMPLETED
                || (int) $source->plan_id !== (int) $user->plan_id
                || $oneTime !== ($user->expired_at === null)
                || (!$oneTime && !isset(self::STR_TO_TIME[$period]))) {
                break;
            }
            $orders[] = $source;
            if ($oneTime || (int) $source->type !== Order::TYPE_RENEWAL) {
                break;
            }
        }
        return array_reverse($orders);
    }

    // 金额和剩余秒数或字节数先乘后除。既不丢失整分，也不会因大流量乘以金额而溢出。
    private static function prorate(int $cents, int|BigInteger $remaining, int|BigInteger $total): int
    {
        $total = BigInteger::of($total);
        if ($cents <= 0 || $total->isLessThanOrEqualTo(0)) {
            return 0;
        }
        $remaining = BigInteger::min($total, BigInteger::max(0, $remaining));
        return $remaining->multipliedBy($cents)->quotient($total)->toInt();
    }

    private function getSurplusValue(User $user, Order $order): void
    {
        $orders = $this->currentSubscriptionOrders($user);
        if (!$orders) {
            $order->surplus_amount = 0;
            $order->surplus_order_ids = [];
            return;
        }
        if ($user->expired_at === null) {
            $last = $orders[0];
            $paid = $last->total_amount + ($last->balance_amount ?? 0);
            $quota = (int) $user->transfer_enable;
            if ($paid <= 0 || $quota <= 0) {
                return;
            }
            $remaining = max(0, $quota - $user->u - $user->d);
            $order->surplus_amount = self::prorate($paid, $remaining, $quota);
            $order->surplus_order_ids = [$last->id];
            return;
        }

        // 与开通逻辑逐单对齐月底日期。旧数据没有付款时间时才使用下单时间。
        $firstOrderAt = $paidUntil = 0;
        $amount = $months = 0;
        $ids = [];
        foreach ($orders as $source) {
            $start = (int) ($source->paid_at ?: $source->created_at);
            if ($start > $paidUntil) {
                // 部分旧订单在过期后再次购买时仍标记为续费。
                $firstOrderAt = $paidUntil = $start;
                $amount = $months = 0;
                $ids = [];
            }
            $term = self::STR_TO_TIME[PlanService::getPeriodKey($source->period)];
            $paidUntil = self::addBillingMonths($paidUntil, $term)->timestamp;
            $months += $term;
            $amount += $source->total_amount + $source->balance_amount + $source->surplus_amount - $source->surplus_credit;
            $ids[] = $source->id;
        }

        // 提前开启周期会缩短到期时间。赠送的额外时长也不能折成实付金额。
        $duration = $paidUntil - $firstOrderAt;
        $remaining = max(0, min($paidUntil, $user->expired_at) - now()->timestamp);
        $credit = self::prorate($amount, $remaining, $duration);
        if ((int) admin_setting('change_order_event_id', 0) === 1) {
            $quota = BigInteger::of((int) Plan::find($user->plan_id)?->transfer_enable)
                ->multipliedBy(1073741824)->multipliedBy($months);
            $unused = $quota->minus((int) $user->u)->minus((int) $user->d);
            $credit = min($credit, self::prorate($amount, $unused, $quota));
        }

        $order->surplus_amount = $credit;
        $order->surplus_order_ids = $ids;
    }

    public function paid(string $callbackNo, ?\Closure $guard = null, bool $notify = false)
    {
        try {
            [$order, $shouldDispatch] = DB::transaction(function () use ($callbackNo, $guard) {
                $order = $this->lockCurrentOrder();
                if (!$order) {
                    throw new \RuntimeException('Order not found.');
                }
                if ($guard && !$guard($order)) {
                    throw new \RuntimeException('Order changed during payment verification.');
                }
                if ((int) $order->status !== Order::STATUS_PENDING) {
                    return [$order, false];
                }

                $order->status = Order::STATUS_PROCESSING;
                $order->paid_at = time();
                $order->callback_no = $callbackNo;
                if (!$order->save()) {
                    throw new \RuntimeException('Failed to save order status.');
                }

                return [$order, true];
            });

            $this->order = $order;

            if ($shouldDispatch) {
                OrderHandleJob::dispatchSync($order->trade_no);
                if ($notify) {
                    HookManager::call('payment.notify.success', $order);
                }
            }
        } catch (\Exception $e) {
            Log::error($e);
            return false;
        }
        return true;
    }

    public function cancel(): bool
    {
        try {
            $cancelledOrder = DB::transaction(function () {
                $order = $this->lockCurrentOrderWhenStatus(Order::STATUS_PENDING);
                if (!$order) {
                    return null;
                }

                HookManager::call('order.cancel.before', $order);

                $order->status = Order::STATUS_CANCELLED;
                if (!$order->save()) {
                    throw new \RuntimeException('Failed to save order status.');
                }
                if ($order->balance_amount) {
                    $userService = new UserService();
                    if (!$userService->addBalance($order->user_id, $order->balance_amount)) {
                        throw new \RuntimeException('Failed to add balance.');
                    }
                }

                return $order;
            });

            if (!$cancelledOrder) {
                return false;
            }

            $this->order = $cancelledOrder;
            HookManager::call('order.cancel.after', $cancelledOrder);
            return true;
        } catch (\Exception $e) {
            Log::error($e);
            return false;
        }
    }

    private function setSpeedLimit($speedLimit)
    {
        $this->user->speed_limit = $speedLimit;
    }

    private function setDeviceLimit($deviceLimit)
    {
        $this->user->device_limit = $deviceLimit;
    }

    private function buyByPeriod(Order $order, Plan $plan): bool
    {
        // Determine the old subscription type before replacing the expiry on a plan change.
        $reset = $this->user->expired_at === null || (int) $order->type === Order::TYPE_NEW_PURCHASE;
        if ((int) $order->type === Order::TYPE_UPGRADE) {
            $this->user->expired_at = time();
        }
        $this->user->transfer_enable = $plan->transfer_enable * 1073741824;
        $this->user->plan_id = $plan->id;
        $this->user->group_id = $plan->group_id;
        $this->user->expired_at = $this->getTime($order->period, $this->user->expired_at);
        return $reset;
    }

    private function buyByOneTime(Plan $plan): bool
    {
        $this->user->transfer_enable = $plan->transfer_enable * 1073741824;
        $this->user->plan_id = $plan->id;
        $this->user->group_id = $plan->group_id;
        $this->user->expired_at = NULL;
        return true;
    }

    /**
     * 计算套餐到期时间
     * @param string $periodKey
     * @param int|null $timestamp
     * @return int
     * @throws ApiException
     */
    private function getTime(string $periodKey, ?int $timestamp = null): int
    {
        $timestamp = $timestamp < time() ? time() : $timestamp;
        $periodKey = PlanService::getPeriodKey($periodKey);

        if (isset(self::STR_TO_TIME[$periodKey])) {
            $months = self::STR_TO_TIME[$periodKey];
            return self::addBillingMonths($timestamp, $months)->timestamp;
        }

        throw new ApiException('无效的套餐周期');
    }

    public static function addBillingMonths(int $timestamp, int $months): Carbon
    {
        // Match the panel's local billing day even on the 29th–31st and across DST.
        return Carbon::createFromTimestamp($timestamp, config('app.timezone'))->addMonthsNoOverflow($months);
    }

    public static function preview(User $user, Plan $plan, string $period, ?string $couponCode = null): array
    {
        (new PlanService($plan))->validatePurchase($user, $period);
        return self::price($user, $plan, $period, $couponCode, false)[1];
    }

    /** @return array{self,array<string,int>} One price calculation for preview and final checkout. */
    private static function price(User $user, Plan $plan, string $period, ?string $code, bool $consume): array
    {
        $period = PlanService::getPeriodKey($period);
        $original = (int) round($plan->prices[$period] * 100);
        if ($original < 0) {
            throw new ApiException(__('Order amount is invalid'));
        }
        $order = new Order([
            'user_id' => $user->id, 'plan_id' => $plan->id,
            'period' => $period, 'total_amount' => $original,
        ]);
        $service = new self($order);
        if ($code !== null && $code !== '') {
            $coupon = new CouponService($code, $consume);
            if (!$coupon->use($order, $consume)) {
                throw new ApiException(__('Coupon failed'));
            }
            $order->coupon_id = $coupon->getId();
        }
        $discount = (int) $order->discount_amount;
        $service->setVipDiscount($user);
        $service->setOrderType($user);
        $balance = min(max(0, (int) $user->balance), $order->total_amount);
        return [$service, [
            'type' => (int) $order->type,
            'original_amount' => $original,
            'coupon_amount' => $discount,
            'vip_amount' => (int) $order->discount_amount - $discount,
            'surplus_amount' => (int) $order->surplus_amount,
            'balance_amount' => $balance,
            'payable_amount' => $order->total_amount - $balance,
        ]];
    }
}
