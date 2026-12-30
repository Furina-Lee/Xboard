<?php

namespace App\Console\Commands;

use App\Models\Ticket;
use Illuminate\Console\Command;

class CheckTicket extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'check:ticket';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '工单检查任务';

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
        // Keep the deadline and reply state in the update itself. A user can
        // reply between a scheduled scan and a later per-ticket save.
        Ticket::where('status', Ticket::STATUS_OPENING)
            ->where('updated_at', '<=', now()->timestamp - 86400)
            ->where('reply_status', Ticket::REPLY_STATUS_REPLIED)
            ->where(fn ($query) => $query->whereNull('last_reply_user_id')
                ->orWhereColumn('user_id', '<>', 'last_reply_user_id'))
            ->update(['status' => Ticket::STATUS_CLOSED]);
    }
}
