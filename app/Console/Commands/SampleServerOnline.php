<?php

namespace App\Console\Commands;

use App\Services\ServerMonitor;
use App\Models\ServerOnlineLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 每 5 分钟记录一次各节点在线人数和是否在线，供后台「节点趋势」使用；顺带清理 30 天前的记录。
 * 已停用的节点不记录。
 */
class SampleServerOnline extends Command
{
    protected $signature = 'server:sample-online';

    protected $description = '记录各节点在线人数（供后台节点趋势）';

    public const KEEP_DAYS = 30;

    public function handle(): int
    {
        $now = time();
        // 对齐到 5 分钟，同一时段重复执行不会多记
        $slot = $now - $now % 300;
        $rows = [];
        $heartbeats = [];
        foreach (ServerMonitor::snapshot() as $id => $item) {
            if (!$item['last']) {
                continue;
            }
            // Retain the last heartbeat after the cache expires, once per parent.
            if (!$item['server']->parent_id) {
                $heartbeats[$id] = ['server_id' => $id, 'last_check_at' => $item['last']];
            }
            $rows[] = [
                'server_id' => $id,
                'online' => $item['online'] ? $item['users'] : 0,
                'is_online' => $item['online'],
                'recorded_at' => $slot,
            ];
        }
        foreach (array_chunk($heartbeats, 200) as $chunk) {
            DB::table('v2_server_monitor')->upsert($chunk, ['server_id'], ['last_check_at']);
        }
        DB::table('v2_server_monitor')->whereIntegerNotInRaw('server_id', collect($heartbeats)->keys())->delete();

        foreach (array_chunk($rows, 200) as $chunk) {
            ServerOnlineLog::upsert($chunk, ['server_id', 'recorded_at'], ['online', 'is_online']);
        }
        ServerOnlineLog::where('recorded_at', '<', $now - self::KEEP_DAYS * 86400)->delete();
        $this->info('记录了 ' . count($rows) . ' 个节点');
        return self::SUCCESS;
    }
}
