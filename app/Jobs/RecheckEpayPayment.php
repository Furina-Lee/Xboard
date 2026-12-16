<?php

namespace App\Jobs;

use App\Models\Order;
use App\Services\EpayVerification;
use App\Services\PaymentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class RecheckEpayPayment implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, Queueable;

    public int $uniqueFor = 600;
    public int $tries = 3;

    public function __construct(private EpayVerification $check, private int $attempt)
    {
        $this->onQueue('order_handle');
    }

    public function uniqueId(): string
    {
        return $this->check->paymentId . ':' . $this->check->tradeNo . ':' . $this->attempt;
    }

    public function handle(): void
    {
        $order = Order::where('trade_no', $this->check->tradeNo)->first();
        if (!$order || (int) $order->status !== Order::STATUS_PENDING || !$this->check->matches($order)) {
            return;
        }
        $payment = new PaymentService('EPay', $this->check->paymentId);
        $verified = $payment->recheckEpay($this->check, $this->attempt);
        if ($verified && !PaymentService::completeNotification($verified)) {
            throw new \RuntimeException('EPay settlement failed.');
        }
    }
}
