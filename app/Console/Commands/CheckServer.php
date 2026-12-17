<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ServerMonitor;
use App\Services\TelegramService;
use App\Support\ExperimentalFeatures;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CheckServer extends Command
{
    protected $signature = 'check:server {--dry-run : 仅显示预期变化，不发消息或修改记录}';
    protected $description = '检查主节点心跳，向管理员发送掉线和恢复通知';

    public function handle(): int
    {
        if (!ExperimentalFeatures::enabled()) {
            return self::SUCCESS;
        }
        $dryRun = (bool) $this->option('dry-run');
        $lock = Cache::lock('experimental:server-check', 270);
        if (!$lock->get()) {
            return self::SUCCESS;
        }

        try {
            $notify = admin_setting('telegram_bot_enable', 0) && filled(admin_setting('telegram_bot_token'))
                && User::where('is_admin', 1)->whereNotNull('telegram_id')->exists();
            $snapshots = ServerMonitor::snapshot();
            $now = time();
            $rows = [];
            $events = ['节点掉线通知' => [], '节点恢复通知' => []];
            foreach ($snapshots as $id => $item) {
                $node = $item['server'];
                if ($node->parent_id || !$item['last']) {
                    continue;
                }
                $alerted = $item['alerted'];
                if (!$item['online'] && !$alerted) {
                    $events['节点掉线通知'][$id] = sprintf('%s，已 %d 分钟无心跳', $node->name, intdiv($now - $item['last'], 60));
                } elseif ($item['online'] && $alerted) {
                    $events['节点恢复通知'][$id] = sprintf('%s，离线约 %d 分钟', $node->name, max(1, intdiv($item['last'] - $alerted, 60)));
                }
                $rows[$id] = [
                    'server_id' => $id,
                    'last_check_at' => $item['last'],
                    'alerted_at' => $item['online'] || !$notify ? null : ($alerted ?: $item['last']),
                ];
            }

            foreach ($events as $title => $lines) {
                foreach (array_chunk($lines, 10) as $batch) {
                    $message = $title . "\n" . implode("\n", $batch);
                    $this->line($message);
                    if (!$dryRun && $notify) {
                        (new TelegramService())->sendMessageWithAdmin($message);
                    }
                }
            }
            if (!$dryRun) {
                foreach (array_chunk($rows, 200) as $chunk) {
                    DB::table('v2_server_monitor')->upsert($chunk, ['server_id'], ['last_check_at', 'alerted_at']);
                }
                DB::table('v2_server_monitor')->whereIntegerNotInRaw('server_id', array_keys($rows))->delete();
            }
            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
