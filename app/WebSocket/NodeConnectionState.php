<?php

namespace App\WebSocket;

use Workerman\Connection\TcpConnection;
use Workerman\Timer;

/** Per-socket node metadata. Workerman also uses the rest of the context. */
final class NodeConnectionState
{
    public ?int $authTimer = null;
    public ?int $nodeId = null;
    public ?int $machineId = null;

    /** @var list<int> */
    public array $machineNodeIds = [];

    public static function forConnection(TcpConnection $connection): self
    {
        $connection->context ??= new \stdClass();
        return $connection->context->xboardNode ??= new self();
    }

    public function cancelAuthTimer(): void
    {
        if ($this->authTimer !== null) {
            Timer::del($this->authTimer);
            $this->authTimer = null;
        }
    }
}
