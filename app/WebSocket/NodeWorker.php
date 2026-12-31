<?php

namespace App\WebSocket;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\DeviceStateService;
use App\Services\NodeRegistry;
use App\Services\ServerService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Workerman\Connection\TcpConnection;
use Workerman\Timer;
use Workerman\Worker;

class NodeWorker
{
    private const AUTH_TIMEOUT = 10;
    private const PING_INTERVAL = 55;

    public const HEARTBEAT_CACHE_KEY = 'ws_server:heartbeat';
    private const HEARTBEAT_INTERVAL = 10;
    private const HEARTBEAT_TTL = 30;

    private const FULL_SYNC_INTERVAL = 0.1;
    private const FULL_SYNC_BUDGET = 0.05;

    private Worker $worker;

    /** @var array<int, TcpConnection> node ID => latest connection awaiting sync */
    private array $pendingFullSync = [];

    private array $handlers = [
        'pong' => [NodeEventHandlers::class, 'handlePong'],
        'report.traffic' => [NodeEventHandlers::class, 'handleTrafficReport'],
        'node.status' => [NodeEventHandlers::class, 'handleNodeStatus'],
        'report.devices' => [NodeEventHandlers::class, 'handleDeviceReport'],
        'request.devices' => [NodeEventHandlers::class, 'handleDeviceRequest'],
    ];

    public function __construct(string $host, int $port)
    {
        $this->worker = new Worker("websocket://{$host}:{$port}");
        $this->worker->count = 1;
        $this->worker->name = 'xboard-ws-server';
    }

    public function run(): void
    {
        $this->setupLogging();
        $this->setupCallbacks();
        Worker::runAll();
    }

    private function setupLogging(): void
    {
        $logPath = storage_path('logs');
        if (!is_dir($logPath)) {
            mkdir($logPath, 0777, true);
        }
        Worker::$logFile = $logPath . '/xboard-ws-server.log';
        Worker::$pidFile = $logPath . '/xboard-ws-server.pid';
    }

    private function setupCallbacks(): void
    {
        $this->worker->onWorkerStart = [$this, 'onWorkerStart'];
        $this->worker->onConnect = [$this, 'onConnect'];
        $this->worker->onWebSocketConnect = $this->guarded(
            'auth',
            [$this, 'onWebSocketConnect'],
            fn(TcpConnection $conn) => $conn->close(json_encode([
                'event' => 'error',
                'data' => ['message' => 'server unavailable'],
            ]))
        );
        $this->worker->onMessage = $this->guarded('message', [$this, 'onMessage']);
        $this->worker->onClose = $this->guarded('close', [$this, 'onClose']);
    }

    public function onWorkerStart(Worker $worker): void
    {
        Log::info("[WS] Worker started, pid={$worker->id}");
        $this->subscribeRedis();
        $this->setupTimers();
    }

    private function setupTimers(): void
    {
        $heartbeat = $this->guarded('heartbeat', function () {
            Cache::put(self::HEARTBEAT_CACHE_KEY, time(), self::HEARTBEAT_TTL);
        });
        $heartbeat();
        Timer::add(self::HEARTBEAT_INTERVAL, $heartbeat);

        Timer::add(self::FULL_SYNC_INTERVAL, $this->guarded('full sync', [$this, 'drainFullSyncQueue']));

        Timer::add(self::PING_INTERVAL, $this->guarded('ping', function () {
            $seen = [];

            foreach (NodeRegistry::getConnectedNodeIds() as $nodeId) {
                $conn = NodeRegistry::get($nodeId);
                if ($conn) {
                    $oid = spl_object_id($conn);
                    if (!isset($seen[$oid])) {
                        $seen[$oid] = true;
                        $conn->send(json_encode(['event' => 'ping']));
                    }
                }
            }

            foreach (NodeRegistry::getConnectedMachineIds() as $machineId) {
                $conn = NodeRegistry::getMachine($machineId);
                if ($conn) {
                    $oid = spl_object_id($conn);
                    if (!isset($seen[$oid])) {
                        $seen[$oid] = true;
                        $conn->send(json_encode(['event' => 'ping']));
                    }
                }
            }
        }));

        Timer::add(10, $this->guarded('device push', [$this, 'pushPendingDevices']));
    }

    private function pushPendingDevices(): void
    {
        $pending = Redis::spop('device:push_pending_nodes', 100);
        if (empty($pending)) {
            return;
        }

        $service = app(DeviceStateService::class);
        foreach ($pending as $id) {
            $nodeId = (int) $id;
            if (NodeRegistry::isOnline($nodeId)) {
                // SPOP removes the entire batch. Retry individual failures without dropping the other nodes.
                $this->guarded(
                    "device push to node#{$nodeId}",
                    fn() => NodeEventHandlers::pushDeviceStateToNode($nodeId, $service),
                    fn() => Redis::sadd('device:push_pending_nodes', $nodeId)
                )();
            }
        }
    }

    /**
     * Workerman stops the whole worker, dropping every node, when a callback
     * throws. A database or Redis blip must only fail the work at hand.
     */
    private function guarded(string $context, callable $callback, ?callable $onFailure = null): \Closure
    {
        return function (...$args) use ($context, $callback, $onFailure) {
            try {
                return $callback(...$args);
            } catch (\Throwable $e) {
                // Exception messages can include query bindings or credentials.
                $this->logFailure($context, $e);
                if ($onFailure) {
                    try {
                        $onFailure(...$args);
                    } catch (\Throwable $failure) {
                        $this->logFailure("{$context} recovery", $failure);
                    }
                }
            }
        };
    }

    private function logFailure(string $context, \Throwable $e): void
    {
        try {
            Log::error("[WS] {$context} failed", ['exception_class' => $e::class, 'code' => $e->getCode()]);
        } catch (\Throwable) {
            // Logging can use the same unavailable database.
        }
    }

    private function queueFullSync(TcpConnection $conn, int $nodeId): void
    {
        if (NodeRegistry::get($nodeId) === $conn) {
            $this->pendingFullSync[$nodeId] = $conn;
        }
    }

    /**
     * Push queued full syncs for a short time slice, then yield to the event
     * loop so handshakes and node messages are never stuck behind them.
     *
     * @return int number of syncs still queued
     */
    public function drainFullSyncQueue(): int
    {
        $deadline = microtime(true) + self::FULL_SYNC_BUDGET;

        while ($this->pendingFullSync && microtime(true) < $deadline) {
            $nodeId = array_key_first($this->pendingFullSync);
            $conn = $this->pendingFullSync[$nodeId];
            unset($this->pendingFullSync[$nodeId]);

            // Closed or replaced while waiting: nobody is listening any more.
            if (NodeRegistry::get($nodeId) !== $conn || !NodeRegistry::isOnline($nodeId)) {
                continue;
            }

            $this->guarded("full sync of node#{$nodeId}", function () use ($conn, $nodeId) {
                $node = Server::find($nodeId);
                $machineId = NodeConnectionState::forConnection($conn)->machineId;
                if (!$node || ($machineId !== null && (!$node->enabled || (int) $node->machine_id !== $machineId))) {
                    return;
                }
                NodeEventHandlers::pushFullSync($conn, $node);
            }, fn() => $conn->close())();
        }

        return count($this->pendingFullSync);
    }

    public function onConnect(TcpConnection $conn): void
    {
        $state = NodeConnectionState::forConnection($conn);
        $state->authTimer = Timer::add(self::AUTH_TIMEOUT, function () use ($conn, $state) {
            $state->authTimer = null;
            if ($state->nodeId === null && $state->machineId === null) {
                $conn->close(json_encode([
                    'event' => 'error',
                    'data' => ['message' => 'auth timeout'],
                ]));
            }
        }, [], false);
    }

    public function onWebSocketConnect(TcpConnection $conn, $httpMessage): void
    {
        $queryString = '';
        if (is_string($httpMessage)) {
            $queryString = parse_url($httpMessage, PHP_URL_QUERY) ?? '';
        } elseif ($httpMessage instanceof \Workerman\Protocols\Http\Request) {
            $queryString = $httpMessage->queryString();
        }

        parse_str($queryString, $params);

        NodeConnectionState::forConnection($conn)->cancelAuthTimer();

        // 判断认证模式
        if (!empty($params['machine_id'])) {
            $this->authenticateMachine($conn, $params);
        } else {
            $this->authenticateNode($conn, $params);
        }
    }

    /**
     * 旧模式：单节点认证
     */
    private function authenticateNode(TcpConnection $conn, array $params): void
    {
        $token = $params['token'] ?? '';
        $nodeId = (int) ($params['node_id'] ?? 0);

        $serverToken = admin_setting('server_token', '');
        if ($token === '' || $serverToken === '' || !hash_equals($serverToken, $token)) {
            $conn->close(json_encode([
                'event' => 'error',
                'data' => ['message' => 'invalid token'],
            ]));
            return;
        }

        $node = ServerService::getServer($nodeId, null);
        if (!$node) {
            $conn->close(json_encode([
                'event' => 'error',
                'data' => ['message' => 'node not found'],
            ]));
            return;
        }

        NodeConnectionState::forConnection($conn)->nodeId = $nodeId;
        NodeRegistry::add($nodeId, $conn);
        Cache::put("node_ws_alive:{$nodeId}", true, 86400);

        app(DeviceStateService::class)->clearAllNodeDevices($nodeId);

        Log::debug("[WS] Node#{$nodeId} connected", [
            'remote' => $conn->getRemoteIp(),
            'total' => NodeRegistry::count(),
        ]);

        $conn->send(json_encode([
            'event' => 'auth.success',
            'data' => ['node_id' => $nodeId, 'traffic_report_ack' => true],
        ]));

        // Sync after the handshake has been answered, see drainFullSyncQueue().
        $this->queueFullSync($conn, $nodeId);
    }

    /**
     * 新模式：机器认证，自动注册该机器下所有已启用节点
     */
    private function authenticateMachine(TcpConnection $conn, array $params): void
    {
        $machineId = (int) ($params['machine_id'] ?? 0);
        $token = $params['token'] ?? '';

        $machine = ServerMachine::where('id', $machineId)
            ->where('token', $token)
            ->first();

        if (!$machine || !$machine->is_active) {
            $conn->close(json_encode([
                'event' => 'error',
                'data' => ['message' => 'invalid machine credentials'],
            ]));
            return;
        }

        $nodes = ServerService::getMachineNodes($machine);

        $machine->forceFill(['last_seen_at' => now()->timestamp])->saveQuietly();

        // 连接上记录所属机器和节点列表（先于注册，保证中途失败时 onClose 能完整清理）
        $nodeIds = $nodes->pluck('id')->all();
        $state = NodeConnectionState::forConnection($conn);
        $state->machineId = $machineId;
        $state->machineNodeIds = $nodeIds;

        NodeRegistry::addMachine($machineId, $conn);

        // 把同一个连接注册到该机器下所有节点
        foreach ($nodeIds as $nodeId) {
            NodeRegistry::add($nodeId, $conn);
            Cache::put("node_ws_alive:{$nodeId}", true, 86400);
        }
        app(DeviceStateService::class)->clearNodesDevices($nodeIds);

        Log::debug("[WS] Machine#{$machineId} connected, nodes: " . implode(',', $nodeIds), [
            'remote' => $conn->getRemoteIp(),
            'total' => NodeRegistry::count(),
            'machines' => NodeRegistry::machineCount(),
        ]);

        $conn->send(json_encode([
            'event' => 'auth.success',
            'data' => [
                'machine_id' => $machineId,
                'node_ids' => $nodeIds,
                'traffic_report_ack' => true,
            ],
        ]));

        // 握手应答之后再逐个推送完整同步，见 drainFullSyncQueue()
        foreach ($nodeIds as $nodeId) {
            $this->queueFullSync($conn, $nodeId);
        }
    }

    public function onMessage(TcpConnection $conn, $data): void
    {
        $msg = json_decode($data, true);
        if (!is_array($msg)) {
            return;
        }

        $event = $msg['event'] ?? '';
        $state = NodeConnectionState::forConnection($conn);

        // 机器连接：从消息中读取 node_id 来分派到具体节点
        if ($state->machineId !== null) {
            if (NodeRegistry::getMachine($state->machineId) !== $conn) {
                return;
            }
            if ($event === 'pong') {
                foreach ($state->machineNodeIds as $nid) {
                    if (NodeRegistry::get($nid) === $conn) {
                        Cache::put("node_ws_alive:{$nid}", true, 86400);
                    }
                }
                return;
            }

            $nodeId = (int) ($msg['data']['node_id'] ?? 0);
            if ($nodeId <= 0 || NodeRegistry::get($nodeId) !== $conn || !in_array($nodeId, $state->machineNodeIds, true)) {
                return;
            }
            if (isset($this->handlers[$event])) {
                $handler = $this->handlers[$event];
                $handler($conn, $nodeId, $msg['data'] ?? []);
            }
            return;
        }

        // 旧模式：单节点
        $nodeId = $state->nodeId;
        if (isset($this->handlers[$event]) && $nodeId && NodeRegistry::get($nodeId) === $conn) {
            $handler = $this->handlers[$event];
            $handler($conn, $nodeId, $msg['data'] ?? []);
        }
    }

    public function onClose(TcpConnection $conn): void
    {
        $state = NodeConnectionState::forConnection($conn);
        $state->cancelAuthTimer();

        // A graceful close can finish after a replacement has reported new devices.
        // Detach every owned mapping before any fallible cache or database operation.
        if ($state->machineId !== null) {
            NodeRegistry::removeMachine($state->machineId, $conn);
        }
        $nodeIds = $state->nodeId === null ? $state->machineNodeIds : [$state->nodeId];
        $detached = [];
        foreach ($nodeIds as $nodeId) {
            if (($this->pendingFullSync[$nodeId] ?? null) === $conn) {
                unset($this->pendingFullSync[$nodeId]);
            }
            if (NodeRegistry::get($nodeId) === $conn) {
                NodeRegistry::remove($nodeId, $conn);
                $detached[] = $nodeId;
            }
        }
        if (!$detached) {
            return;
        }

        $this->clearDetachedNodes($detached);

        Log::debug('[WS] Disconnected', [
            'machine_id' => $state->machineId,
            'nodes' => $detached,
            'total' => NodeRegistry::count(),
            'machines' => NodeRegistry::machineCount(),
        ]);
    }

    /** @param list<int> $nodeIds */
    private function clearDetachedNodes(array $nodeIds): void
    {
        foreach ($nodeIds as $nodeId) {
            unset($this->pendingFullSync[$nodeId]);
            $this->guarded("clear heartbeat of node#{$nodeId}", fn() => Cache::forget("node_ws_alive:{$nodeId}"))();
        }
        $this->guarded('clear node devices', fn () => app(DeviceStateService::class)->clearNodesDevices($nodeIds))();
    }

    private function syncMachineNodes(int $machineId, array $nodes): void
    {
        $conn = NodeRegistry::getMachine($machineId);
        if (!$conn) {
            return;
        }

        $ids = array_map('intval', array_column($nodes, 'id'));
        $changes = NodeRegistry::refreshMachineNodes($machineId, $ids);
        if ($changes['removed']) {
            $this->clearDetachedNodes($changes['removed']);
        }
        if ($changes['added']) {
            $this->guarded('reset devices on reassignment', fn () => app(DeviceStateService::class)->clearNodesDevices($changes['added']))();
            foreach ($changes['added'] as $id) {
                $this->guarded("set heartbeat of node#{$id}", fn () => Cache::put("node_ws_alive:{$id}", true, 86400))();
                $this->queueFullSync($conn, $id);
            }
        }
    }

    private function subscribeRedis(): void
    {
        $host = config('database.redis.default.host', '127.0.0.1');
        $port = config('database.redis.default.port', 6379);

        if (str_starts_with($host, '/')) {
            $redisUri = "unix://{$host}";
        } else {
            $redisUri = "redis://{$host}:{$port}";
        }

        $redis = new \Workerman\Redis\Client($redisUri);

        $password = config('database.redis.default.password');
        if ($password) {
            $redis->auth($password);
        }

        $prefix = config('database.redis.options.prefix', '');
        $channel = $prefix . 'node:push';

        $redis->subscribe([$channel], $this->guarded('redis push', function ($chan, $message) {
            $payload = json_decode($message, true);
            if (!is_array($payload)) {
                return;
            }

            $event = $payload['event'] ?? '';
            $data = $payload['data'] ?? [];

            // Machine-level events (e.g., sync.nodes)
            $machineId = $payload['machine_id'] ?? null;
            if ($machineId && $event) {
                // Update server-side registry when node membership changes
                if ($event === 'sync.nodes') {
                    $this->syncMachineNodes((int) $machineId, $data['nodes'] ?? []);
                }

                $sent = NodeRegistry::sendMachine((int) $machineId, $event, $data);
                if ($sent) {
                    Log::debug("[WS] Pushed {$event} to machine#{$machineId}");
                }
                return;
            }

            // Per-node events
            $nodeId = $payload['node_id'] ?? null;
            if (!$nodeId || !$event) {
                return;
            }

            $sent = NodeRegistry::send((int) $nodeId, $event, $data);
            if ($sent) {
                Log::debug("[WS] Pushed {$event} to node#{$nodeId}");
            }
        }));

        Log::info("[WS] Subscribed to Redis channel: {$channel}");
    }
}
