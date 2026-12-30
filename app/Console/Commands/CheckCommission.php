<?php

namespace App\Console\Commands;

use App\Models\CommissionLog;
use Illuminate\Console\Command;
use App\Models\Order;
use App\Models\User;
use App\Support\CommissionCalculator;
use Illuminate\Support\Facades\DB;

class CheckCommission extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'check:commission';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '返佣服务';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $this->autoCheck();
        $this->autoPayCommission();
    }

    public function autoCheck()
    {
        if ((int)admin_setting('commission_auto_check_enable', 1)) {
            Order::where('commission_status', 0)
                ->where('invite_user_id', '!=', NULL)
                ->where('status', Order::STATUS_COMPLETED)
                ->where('updated_at', '<=', strtotime('-3 day', time()))
                ->update([
                    'commission_status' => 1
                ]);
        }
    }

    public function autoPayCommission()
    {
        $ready = Order::where('commission_status', 1)
            ->whereNotNull('invite_user_id')
            ->whereIn('status', [Order::STATUS_COMPLETED, Order::STATUS_DISCOUNTED]);

        $firstFailure = null;
        (clone $ready)->select('id')->chunkById(200, function ($orders) use ($ready, &$firstFailure) {
            foreach ($orders as $candidate) {
                try {
                    DB::transaction(function () use ($ready, $candidate) {
                        // 审核状态和入账在同一事务内核对，重复运行不会再次发放。
                        $order = (clone $ready)->whereKey($candidate->id)->lockForUpdate()->first();
                        if (!$order) {
                            return;
                        }
                        if (!$this->payHandle($order->invite_user_id, $order)) {
                            throw new \RuntimeException('佣金入账失败');
                        }
                        $order->commission_status = 2;
                        if (!$order->save()) {
                            throw new \RuntimeException('佣金状态更新失败');
                        }
                    }, 3);
                } catch (\Exception $error) {
                    // 失败的订单保留待发放状态，不阻塞后续订单，整批处理完再报告失败。
                    $firstFailure ??= $error;
                }
            }
        });
        if ($firstFailure !== null) {
            throw $firstFailure;
        }
    }

    public function payHandle($inviteUserId, Order $order)
    {
        $column = (int) admin_setting('withdraw_close_enable', 0) ? 'balance' : 'commission_balance';
        $visited = [$order->user_id => true];
        $order->actual_commission_balance = 0;
        foreach (CommissionCalculator::split((int) $order->commission_balance) as $amount) {
            if (!$inviteUserId || isset($visited[$inviteUserId])) {
                break;
            }
            $inviter = User::find($inviteUserId);
            if (!$inviter) {
                break;
            }
            $visited[$inviteUserId] = true;
            // 即使这一层为 0 分，下一层也对应上一级邀请人。
            $inviteUserId = $inviter->invite_user_id;
            if ($amount <= 0) {
                continue;
            }
            if (!$inviter->increment($column, $amount)) {
                return false;
            }
            $log = CommissionLog::create([
                'invite_user_id' => $inviter->id,
                'user_id' => $order->user_id,
                'trade_no' => $order->trade_no,
                'order_amount' => $order->total_amount,
                'get_amount' => $amount,
            ]);
            if (!$log->exists) {
                return false;
            }
            $order->actual_commission_balance += $amount;
        }
        return true;
    }

}
