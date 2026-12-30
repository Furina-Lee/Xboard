<?php

namespace App\Console\Commands;

use App\Services\NodeSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis;

class CheckTrafficExceeded extends Command
{
    protected $signature = 'check:traffic-exceeded';
    protected $description = '检查流量超标用户并通知节点';

    private const PENDING = NodeSyncService::PENDING_QUOTA_CHECKS;

    public function handle(): int
    {
        $count = Redis::scard(self::PENDING);
        if (!is_numeric($count)) {
            $this->error('Failed to read the pending traffic check queue.');
            return self::FAILURE;
        }

        // Limit work to the current backlog, even while nodes are reporting traffic.
        $checked = $published = 0;
        $retry = [];
        try {
            while ($checked < $count) {
                $members = Redis::spop(self::PENDING, min(500, $count - $checked));
                if (!is_array($members)) {
                    $this->error('Failed to read pending user IDs.');
                    return self::FAILURE;
                }
                if ($members === []) {
                    break;
                }
                $ids = array_map('intval', $members);
                $checked += count($ids);
                try {
                    $published += NodeSyncService::notifyQuotaExceeded($ids, static function (array $failed) use (&$retry) {
                        $retry[] = $failed;
                    });
                } catch (\Throwable $e) {
                    $retry[] = $ids;
                    throw $e;
                }
            }
        } finally {
            // A later run re-checks actual usage, so a renewal between attempts is respected.
            foreach ($retry as $ids) {
                NodeSyncService::queueQuotaCheck($ids);
            }
        }
        $this->info("Checked {$checked} users and published {$published} node notifications.");
        if ($retry) {
            $this->warn('Some node notifications were not published. Affected users were queued for another check.');
            return self::FAILURE;
        }
        return self::SUCCESS;
    }
}
