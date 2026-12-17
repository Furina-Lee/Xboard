<?php

namespace App\Console\Commands;

use App\Support\ExperimentalFeatures;
use App\Jobs\OrderHandleJob;
use App\Services\OrderService;
use Illuminate\Console\Command;
use App\Models\Order;
use App\Models\User;
use App\Models\Plan;
use Illuminate\Support\Facades\DB;

class CheckOrder extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'check:order';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '订单检查任务';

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
        $orders = Order::whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING]);
        if (ExperimentalFeatures::enabled()) {
            // Only the pending state needs to wait. Keep processing orders eligible for retries.
            $orders->where(fn ($query) => $query
                ->where('status', Order::STATUS_PROCESSING)
                ->orWhere('created_at', '<=', time() - OrderHandleJob::PENDING_TIMEOUT));
        } else {
            $orders->orderBy('created_at', 'ASC');
        }

        $orders->lazyById(200)
            ->each(function ($order) {
                OrderHandleJob::dispatch($order->trade_no);
            });
    }
}
