<?php

namespace App\Jobs;

use App\Services\NodeSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

final class NodeGroupSyncJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;
    public int $timeout = 55;
    public array $backoff = [5, 20];

    /** @param list<int> $groups */
    public function __construct(private readonly array $groups)
    {
        $this->onQueue('node_sync');
    }

    /** Bulk updates bypass UserObserver. Rebuild from the committed rows in the worker. */
    public static function schedule(iterable $groups): void
    {
        $unique = [];
        foreach ($groups as $group) {
            if ((int) $group > 0) {
                $unique[(int) $group] = (int) $group;
            }
        }
        if ($unique) {
            DB::afterCommit(static fn () => self::dispatch(array_values($unique)));
        }
    }

    public function handle(): void
    {
        if (!NodeSyncService::notifyUsersUpdatedByGroups($this->groups)) {
            throw new \RuntimeException('部分节点的用户列表未能发布，请检查节点通信服务');
        }
    }
}
