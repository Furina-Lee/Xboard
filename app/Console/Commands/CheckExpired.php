<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Models\User;
use App\Services\NodeSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class CheckExpired extends Command
{
    protected $signature = 'check:expired {--dry-run : 仅统计，不推送或更新同步记录}';
    protected $description = '通知在线节点移除已到期用户';

    private const BATCH_SIZE = 500;
    private const TTL = 7 * 86400;

    public function handle(): int
    {
        if (!(int) admin_setting('expiry_remove_enable', 1)) {
            $this->info('Expiry removal is disabled.');
            return self::SUCCESS;
        }

        $groups = $this->onlineGroups();
        if (!$groups) {
            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $cutoff = now()->timestamp - max(0, (int) admin_setting('expiry_grace_seconds', 60));
        $notified = $skipped = 0;

        // Never advance a failed or offline group. Groups caught up to the same
        // point share a query, even when many nodes serve the same users.
        $keys = array_map(fn ($id) => "expiry_checked:{$id}", array_keys($groups));
        $checkpoints = Cache::many($keys);
        $windows = [];
        foreach (array_keys($groups) as $id) {
            $windows[(int) ($checkpoints["expiry_checked:{$id}"] ?? 0)][] = $id;
        }
        foreach ($windows as $since => $groupIds) {
            $complete = array_fill_keys($groupIds, true);
            $users = User::toBase()
                ->whereIntegerInRaw('group_id', $groupIds)
                ->where('expired_at', '<=', $cutoff)
                // Include backdated changes, with two ticks of overlap for concurrent writes.
                ->when($since > 0, fn ($q) => $q->where(fn ($q) => $q
                    ->where('expired_at', '>', $since - 120)
                    ->orWhere('updated_at', '>=', $since - 120)))
                ->select(['id', 'group_id', 'expired_at'])
                ->lazyById(self::BATCH_SIZE);

            foreach ($users->chunk(self::BATCH_SIZE) as $chunk) {
                $batch = $chunk->collect()->keyBy(fn ($u) => "expiry_removed:{$u->id}:{$u->expired_at}");
                $marked = Cache::many($batch->keys()->all());
                $pending = $batch->reject(fn ($u, $key) => (int) ($marked[$key] ?? 0) === (int) $u->group_id);
                $skipped += $batch->count() - $pending->count();
                if ($pending->isEmpty()) {
                    continue;
                }

                // A renewal or plan change may have committed while we checked the cache.
                $current = User::toBase()->whereIntegerInRaw('id', $pending->pluck('id')->all())
                    ->get(['id', 'group_id', 'expired_at'])->keyBy('id');
                $pending = $pending->filter(fn ($u) =>
                    $current->get($u->id)?->expired_at === $u->expired_at
                    && $current->get($u->id)->group_id === $u->group_id);

                foreach ($pending->groupBy('group_id', preserveKeys: true) as $groupId => $targets) {
                    if ($dryRun) {
                        $this->line("group {$groupId}: would remove {$targets->count()} user(s) from " . count($groups[$groupId]) . ' node(s).');
                    } elseif ($this->publish($groups[$groupId], $targets)) {
                        Cache::putMany(array_fill_keys($targets->keys()->all(), $groupId), self::TTL);
                        $notified += $targets->count();
                    } else {
                        unset($complete[$groupId]);
                    }
                }
            }

            if (!$dryRun && $complete) {
                $keys = array_map(fn ($id) => "expiry_checked:{$id}", array_keys($complete));
                Cache::putMany(array_fill_keys($keys, $cutoff), self::TTL);
            }
        }

        $this->info("Expired users: {$notified} notified, {$skipped} already notified.");
        return self::SUCCESS;
    }

    /** Both numeric and string group IDs occur in existing node configurations. */
    private function onlineGroups(): array
    {
        $groups = [];
        $nodes = Server::where('enabled', true)->get(['id', 'group_ids']);
        if ($nodes->isEmpty()) {
            return [];
        }
        $online = Cache::many($nodes->map(fn ($node) => "node_ws_alive:{$node->id}")->all());
        foreach ($nodes as $node) {
            if (empty($online["node_ws_alive:{$node->id}"])) {
                continue;
            }
            foreach ($node->group_ids ?? [] as $id) {
                if ((is_int($id) || (is_string($id) && ctype_digit($id))) && (int) $id > 0) {
                    $groups[(int) $id][$node->id] = $node->id;
                }
            }
        }
        return $groups;
    }

    private function publish(array $nodeIds, Collection $pending): bool
    {
        $payload = [
            'action' => 'remove',
            'users' => $pending->map(fn ($user) => ['id' => (int) $user->id])->values()->all(),
        ];
        $published = true;
        foreach ($nodeIds as $nodeId) {
            if (!NodeSyncService::tryPush($nodeId, 'sync.user.delta', $payload)) {
                $this->warn("Node {$nodeId}: Redis publish failed or had no subscribers; retry later.");
                $published = false;
            }
        }
        return $published;
    }
}
