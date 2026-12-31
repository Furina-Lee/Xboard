<?php

namespace App\Console\Commands;

use App\Utils\Helper;
use Illuminate\Console\Command;
use App\Models\User;

class ResetUser extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'reset:user';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '重置所有用户信息';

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
        if (!$this->confirm("确定要重置所有用户安全信息吗？")) {
            return;
        }
        $updated = 0;
        foreach (User::query()->lazyById() as $user) {
            $user->token = Helper::guid();
            $user->uuid = Helper::guid(true);
            if (!$user->save()) {
                $this->error("用户 ID {$user->id} 重置失败，操作已中断，已重置 {$updated} 人。");
                return self::FAILURE;
            }
            $updated++;
            $this->info("已重置用户{$user->email}的安全信息");
        }
        return self::SUCCESS;
    }
}
