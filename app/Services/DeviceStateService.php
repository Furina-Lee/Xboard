<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Redis;

class DeviceStateService
{
    private const PREFIX = 'user_devices:';
    private const TTL = 300;                     // device state ttl
    private const BATCH_SIZE = 500;

    /**
     * 移除 Redis key 的前缀
     */
    private function removeRedisPrefix(string $key): string
    {
        $prefix = config('database.redis.options.prefix', '');
        return $prefix && str_starts_with($key, $prefix) ? substr($key, strlen($prefix)) : $key;
    }

    /**
     * 批量设置设备
     * 用于 HTTP /alive 和 WebSocket report.devices
     */
    public function setDevices(int $userId, int $nodeId, array $ips): void
    {
        $key = self::PREFIX . $userId;
        $timestamp = time();

        $this->removeNodeDevices($nodeId, $userId);

        // Normalize: strip port suffix and deduplicate
        $ips = array_values(array_unique(array_filter(array_map([self::class, 'normalizeIP'], $ips))));

        if (!empty($ips)) {
            $fields = [];
            foreach ($ips as $ip) {
                $fields["{$nodeId}:{$ip}"] = $timestamp;
            }
            Redis::hMset($key, $fields);
            Redis::expire($key, self::TTL);
        }

        $this->notifyUpdate($userId);
    }

    /**
     * 获取某节点的所有设备数据
     * 返回: {userId: [ip1, ip2, ...], ...}
     */
    public function getNodeDevices(int $nodeId): array
    {
        return $this->getNodesDevices([$nodeId])[$nodeId];
    }

    /**
     * 一次扫描获取多个节点的设备。哈希字段的第一个冒号后可能是 IPv6。
     * @return array<int, array<int, string[]>>
     */
    public function getNodesDevices(array $nodeIds): array
    {
        $result = array_fill_keys($nodeIds, []);
        if (!$result) {
            return [];
        }

        $keys = array_map([$this, 'removeRedisPrefix'], Redis::keys(self::PREFIX . '*'));
        foreach ($this->deviceHashes($keys) as $uid => $data) {
            foreach ($data as $field => $timestamp) {
                $separator = strpos($field, ':');
                if ($separator === false) {
                    continue;
                }
                $nodeId = (int) substr($field, 0, $separator);
                if (isset($result[$nodeId])) {
                    $result[$nodeId][$uid][] = substr($field, $separator + 1);
                }
            }
        }

        return $result;
    }

    /** 分批读取设备哈希，避免每个用户一次往返或一次取回所有用户的哈希。 */
    private function deviceHashes(array $keys): \Generator
    {
        foreach (array_chunk($keys, self::BATCH_SIZE) as $batch) {
            $hashes = count($batch) === 1 ? [Redis::hgetall($batch[0])] : $this->readDeviceBatch($batch);
            foreach ($batch as $index => $key) {
                if (!is_array($hashes[$index] ?? null)) {
                    throw new \RuntimeException('Incomplete device state reply');
                }
                yield (int) substr($key, strlen(self::PREFIX)) => $hashes[$index];
            }
        }
    }

    private function readDeviceBatch(array $batch): array
    {
        $read = static function ($pipe) use ($batch) {
            foreach ($batch as $key) {
                $pipe->hgetall($key);
            }
        };

        // Laravel wraps PhpRedis's native pipeline and forwards Predis commands.
        $connection = Redis::connection();
        $replies = $connection instanceof PhpRedisConnection
            ? $connection->pipeline($read)
            : $connection->command('pipeline', [$read]);

        if (!is_array($replies)) {
            throw new \RuntimeException('Incomplete device state reply');
        }
        return $replies;
    }

    /**
     * 删除某节点某用户的设备
     */
    public function removeNodeDevices(int $nodeId, int $userId): void
    {
        $key = self::PREFIX . $userId;
        $prefix = "{$nodeId}:";

        foreach (Redis::hkeys($key) as $field) {
            if (str_starts_with($field, $prefix)) {
                Redis::hdel($key, $field);
            }
        }
    }

    /**
     * 清除节点所有设备数据（用于节点断开连接）
     */
    public function clearAllNodeDevices(int $nodeId): array
    {
        return $this->clearNodesDevices([$nodeId]);
    }

    /** 同一台机器上的节点共用一次查询，每个受影响用户只更新一次。 */
    public function clearNodesDevices(array $nodeIds): array
    {
        $affected = [];
        foreach ($this->getNodesDevices($nodeIds) as $nodeId => $devices) {
            foreach ($devices as $userId => $ips) {
                $fields = array_map(fn($ip) => "{$nodeId}:{$ip}", $ips);
                Redis::hdel(self::PREFIX . $userId, ...$fields);
                $affected[$userId] = true;
            }
        }

        $ids = array_keys($affected);
        $this->notifyUpdates($ids);
        return $ids;
    }

    /**
     * get user device count (deduplicated by IP, filter expired data)
     */
    public function getDeviceCount(int $userId): int
    {
        return count($this->getUsersDevices([$userId])[$userId] ?? []);
    }

    /**
     * get user device count (for alivelist interface)
     */
    public function getAliveList(Collection $users): array
    {
        // Reuse the same pipelined reads and deduplication as WebSocket sync.
        $result = [];
        foreach ($users->pluck('id')->unique()->chunk(self::BATCH_SIZE) as $batch) {
            foreach ($this->getUsersDevices($batch->values()->all()) as $id => $devices) {
                $result[$id] = count($devices);
            }
        }

        return $result;
    }

    /**
     * get devices of multiple users (for sync.devices, filter expired data)
     */
    public function getUsersDevices(array $userIds): array
    {
        $result = [];
        $now = time();
        $keys = array_map(fn($uid) => self::PREFIX . $uid, $userIds);
        foreach ($this->deviceHashes($keys) as $userId => $data) {
            if (!empty($data)) {
                $ips = [];
                foreach ($data as $field => $timestamp) {
                    if (!is_numeric($timestamp) || (int) $timestamp < $now - self::TTL || !is_string($field)) {
                        continue;
                    }
                    $parts = explode(':', $field, 2);
                    if (isset($parts[1]) && $parts[1] !== '' && ctype_digit($parts[0])) {
                        $ips[] = self::normalizeIP($parts[1]);
                    }
                }
                if (!empty($ips)) {
                    $result[$userId] = array_values(array_unique($ips));
                }
            }
        }

        return $result;
    }

    /**
     * Strip port from IP address: "1.2.3.4:12345" → "1.2.3.4", "[::1]:443" → "::1"
     */
    private static function normalizeIP(string $ip): string
    {
        $ip = trim($ip);
        // [IPv6]:port
        if (preg_match('/^\[(.+)\]:\d+$/', $ip, $m)) {
            return $m[1];
        }
        // IPv4:port
        if (preg_match('/^(\d+\.\d+\.\d+\.\d+):\d+$/', $ip, $m)) {
            return $m[1];
        }
        return $ip;
    }

    public function notifyUpdate(int $userId): void
    {
        $this->notifyUpdates([$userId]);
    }

    public function notifyUpdates(array $userIds): void
    {
        foreach (array_chunk(array_unique($userIds), self::BATCH_SIZE) as $batch) {
            $devices = $this->getUsersDevices($batch);
            $byCount = [];
            foreach ($batch as $userId) {
                $byCount[count($devices[$userId] ?? [])][] = $userId;
            }
            foreach ($byCount as $count => $ids) {
                User::query()->whereIn('id', $ids)->update([
                    'online_count' => $count,
                    'last_online_at' => now(),
                ]);
                foreach ($ids as $userId) {
                    $this->recordPeak($userId, $devices[$userId] ?? []);
                }
            }
        }
    }

    private function recordPeak(int $userId, array $ips): void
    {
        $count = count($ips);
        if ($count < 2) {
            return;
        }
        try {
            // Only the number of distinct networks is needed, never their addresses.
            $data = json_encode([
                'n' => $count, 'at' => time(),
                'subnets' => count(array_unique(array_map([RiskService::class, 'subnet'], $ips))),
            ], JSON_THROW_ON_ERROR);
            $script = <<<'LUA'
local old = redis.call('HGET', KEYS[1], ARGV[1])
if not old or tonumber(cjson.decode(old).n) < tonumber(ARGV[2]) then
    redis.call('HSET', KEYS[1], ARGV[1], ARGV[3])
    redis.call('EXPIRE', KEYS[1], 691200)
end
return 1
LUA;
            $arguments = [$script, 1, self::PEAK_PREFIX . date('Y-m-d'), (string) $userId, $count, $data];
            $connection = Redis::connection();
            if ($connection instanceof PhpRedisConnection) {
                // Laravel's wrapper converts the Redis wire order to the extension's argument order.
                $connection->eval(...$arguments);
            } else {
                $connection->command('eval', $arguments);
            }
        } catch (\Throwable) {
            // Optional peak history must never interrupt a node report.
        }
    }

    public const PEAK_PREFIX = 'user_device_peak:';

    public function getPeaks(string $date): array
    {
        $result = [];
        try {
            $peaks = Redis::hgetall(self::PEAK_PREFIX . $date) ?: [];
        } catch (\Throwable $e) {
            throw new \App\Exceptions\ApiException('在线 IP 峰值依赖 Redis，当前无法读取。');
        }
        foreach ($peaks as $uid => $json) {
            $v = json_decode((string) $json, true);
            if (is_array($v)) {
                $result[(int) $uid] = $v;
            }
        }
        return $result;
    }
}
