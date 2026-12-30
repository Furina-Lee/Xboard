<?php

namespace App\Services;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

class NodeSyncService
{
    public const PENDING_QUOTA_CHECKS = 'traffic:pending_check';

    /** Recheck current usage, never submit the same traffic for accounting again. */
    public static function queueQuotaCheck(array $userIds): void
    {
        foreach (array_chunk($userIds, 500) as $batch) {
            if (Redis::sadd(self::PENDING_QUOTA_CHECKS, ...$batch) === false) {
                throw new \RuntimeException('Unable to queue a traffic quota check.');
            }
        }
    }

    /**
     * Check if node has active WS connection
     */
    public static function isNodeOnline(int $nodeId): bool
    {
        return (bool) Cache::get("node_ws_alive:{$nodeId}");
    }

    /**
     * Push node config update
     */
    public static function notifyConfigUpdated(int $nodeId): void
    {
        if (!self::isNodeOnline($nodeId))
            return;

        $node = Server::find($nodeId);
        if (!$node)
            return;

        self::push($nodeId, 'sync.config', ['config' => ServerService::buildNodeConfig($node)]);
    }

    /**
     * Push all users to all nodes in the group
     */
    public static function notifyUsersUpdatedByGroup(int $groupId): void
    {
        self::notifyUsersUpdatedByGroups([$groupId]);
    }

    /** @param list<int> $groupIds */
    public static function notifyUsersUpdatedByGroups(array $groupIds): bool
    {
        $published = true;
        $seen = [];
        // A single node can serve both sides of a plan change.
        foreach (array_chunk($groupIds, 100) as $batch) {
            $servers = Server::where(function ($query) use ($batch) {
                foreach ($batch as $groupId) {
                    $query->orWhere(fn ($q) => $q->forGroup($groupId));
                }
            })->lazyById(100);

            foreach ($servers as $server) {
                if (isset($seen[$server->id]) || !self::isNodeOnline($server->id)) {
                    continue;
                }
                $seen[$server->id] = true;
                $users = ServerService::getAvailableUsers($server)->toArray();
                if (!self::tryPush($server->id, 'sync.users', ['users' => $users])) {
                    $published = false;
                }
            }
        }
        return $published;
    }

    /**
     * Push user changes (add/remove) to affected nodes
     */
    public static function notifyUserChanged(User $user): void
    {
        if (!$user->group_id)
            return;

        $servers = Server::forGroup($user->group_id)->get();
        foreach ($servers as $server) {
            if (!self::isNodeOnline($server->id))
                continue;

            if ($user->isAvailable()) {
                self::push($server->id, 'sync.user.delta', [
                    'action' => 'add',
                    'users' => [
                        [
                            'id' => $user->id,
                            'uuid' => $user->uuid,
                            'speed_limit' => $user->speed_limit,
                            'device_limit' => $user->device_limit,
                        ]
                    ],
                ]);
            } else {
                self::push($server->id, 'sync.user.delta', [
                    'action' => 'remove',
                    'users' => [['id' => $user->id]],
                ]);
            }
        }
    }

    /**
     * Push user removal from a specific group's nodes
     */
    public static function notifyUserRemovedFromGroup(int $userId, int $groupId): void
    {
        $servers = Server::forGroup($groupId)
            ->get();

        foreach ($servers as $server) {
            if (!self::isNodeOnline($server->id))
                continue;

            self::push($server->id, 'sync.user.delta', [
                'action' => 'remove',
                'users' => [['id' => $userId]],
            ]);
        }
    }

    /**
     * Return publications accepted by the WS subscriber, not just cached online nodes.
     * @param null|callable(array): void $onPublishFailed Receives affected user IDs once per group.
     */
    public static function notifyQuotaExceeded(array $userIds, ?callable $onPublishFailed = null): int
    {
        if ($userIds === []) {
            return 0;
        }

        $users = User::toBase()
            ->whereIntegerInRaw('id', $userIds)
            ->whereRaw('u + d >= transfer_enable')
            ->where('transfer_enable', '>', 0)
            ->where('banned', 0)
            ->get(['id', 'group_id'])
            ->groupBy('group_id');

        $notified = 0;
        foreach ($users as $groupId => $groupUsers) {
            if (!$groupId) {
                continue;
            }

            // Older installs can store IDs as either JSON strings or numbers.
            $servers = Server::forGroup($groupId)
                ->get(['id']);

            $removedUsers = $groupUsers->map(fn ($user) => ['id' => $user->id])->values()->all();
            $failed = false;
            foreach ($servers as $server) {
                if (!self::isNodeOnline($server->id)) {
                    continue;
                }
                if (self::tryPush($server->id, 'sync.user.delta', [
                    'action' => 'remove',
                    'users' => $removedUsers,
                ])) {
                    $notified++;
                } else {
                    $failed = true;
                }
            }
            if ($failed && $onPublishFailed) {
                $onPublishFailed(array_column($removedUsers, 'id'));
            }
        }

        return $notified;
    }

    /**
     * Full sync: push config + users to a node
     */
    public static function notifyFullSync(int $nodeId): void
    {
        if (!self::isNodeOnline($nodeId))
            return;

        $node = Server::find($nodeId);
        if (!$node)
            return;

        self::push($nodeId, 'sync.config', ['config' => ServerService::buildNodeConfig($node)]);

        $users = ServerService::getAvailableUsers($node)->toArray();
        self::push($nodeId, 'sync.users', ['users' => $users]);
    }

    /**
     * Notify machine that its node set has changed.
     * Always publishes via Redis so the WS process can update its in-memory registry.
     */
    public static function notifyMachineNodesChanged(int $machineId): void
    {
        $machine = ServerMachine::find($machineId);

        $nodeList = [];
        if ($machine) {
            $nodes = ServerService::getMachineNodes($machine);
            $nodeList = $nodes->map(fn($n) => [
                'id' => $n->id,
                'type' => $n->type,
                'name' => $n->name,
            ])->values()->toArray();
        }

        // Always publish via Redis so the WS process can update its in-memory registry
        self::pushMachine($machineId, 'sync.nodes', ['nodes' => $nodeList]);
    }

    /**
     * Publish a push command to Redis — picked up by the Workerman WS server
     */
    public static function push(int $nodeId, string $event, array $data): void
    {
        self::tryPush($nodeId, $event, $data);
    }

    /** A Redis subscriber accepted the publication. Delivery to the node is asynchronous. */
    public static function tryPush(int $nodeId, string $event, array $data): bool
    {
        try {
            $subscribers = Redis::publish('node:push', json_encode([
                'node_id' => $nodeId,
                'event' => $event,
                'data' => $data,
            ], JSON_THROW_ON_ERROR));
            return is_numeric($subscribers) && $subscribers > 0;
        } catch (\Throwable $e) {
            Log::warning("[NodePush] Redis publish failed: {$e->getMessage()}", [
                'node_id' => $nodeId,
                'event' => $event,
            ]);
            return false;
        }
    }

    /**
     * Publish a machine-level push command to Redis — picked up by the Workerman WS server
     */
    public static function pushMachine(int $machineId, string $event, array $data): void
    {
        try {
            Redis::publish('node:push', json_encode([
                'machine_id' => $machineId,
                'event' => $event,
                'data' => $data,
            ]));
        } catch (\Throwable $e) {
            Log::warning("[NodePush] Redis machine publish failed: {$e->getMessage()}", [
                'machine_id' => $machineId,
                'event' => $event,
            ]);
        }
    }
}
