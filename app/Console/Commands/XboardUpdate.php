<?php

namespace App\Console\Commands;

use App\Services\ThemeService;
use App\Services\UpdateService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use App\Services\Plugin\PluginManager;

class XboardUpdate extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'xboard:update';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'xboard 更新';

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
        $this->info('正在导入数据库请稍等...');
        $status = Artisan::call("migrate", ['--force' => true]);
        $this->info(Artisan::output());
        if ($status !== self::SUCCESS) {
            $this->error('数据库迁移失败，已停止更新。');
            return self::FAILURE;
        }
        $this->info('正在检查并安装默认插件...');
        PluginManager::installDefaultPlugins();
        $this->info('默认插件检查完成');
        $updateService = new UpdateService();
        $updateService->updateVersionCache();
        $themeService = app(ThemeService::class);
        if (!$themeService->refreshCurrentTheme()) {
            $this->warn('当前主题资源刷新失败，请检查主题文件和目录权限。');
        }
        if (config('queue.default') === 'sync') {
            $this->info('当前使用同步队列，已跳过 Horizon 重启请求。');
        } else {
            try {
                if (Artisan::call('horizon:terminate') === self::SUCCESS) {
                    $this->info('已通知 Horizon 退出，请确认进程管理器会重新启动队列。');
                } else {
                    $this->warn('未能通知 Horizon 退出，请检查队列进程。');
                }
            } catch (\Throwable $e) {
                $this->warn('未能通知 Horizon 退出，请检查队列进程。' . $e->getMessage());
            }
        }
        $this->info('面板更新完毕。');
        return self::SUCCESS;
    }
}
