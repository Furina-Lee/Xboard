<?php

namespace App\Services;

use App\Models\Server;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ServerMonitor
{
    public const TIMEOUT = 600;

    /**
     * HTTP and WebSocket both feed Server::last_check_at. Persist observations only
     * during the scheduled check, never in the node request or traffic transaction.
     */
    public static function snapshot(): Collection
    {
        $servers = Server::orderBy('sort')->get()->keyBy('id');
        $state = DB::table('v2_server_monitor')->get()->keyBy('server_id');
        $now = time();
        $parents = [];
        foreach ($servers as $s) {
            if ($s->parent_id || $s->enabled === false) {
                continue;
            }
            $stored = $state->get($s->id);
            $last = max((int) $s->last_check_at, (int) ($stored->last_check_at ?? 0));
            $parents[$s->id] = [
                'last' => $last ?: null,
                'online' => $last && $now - $last <= self::TIMEOUT,
                'users' => (int) $s->online,
                'alerted' => $stored->alerted_at ?? null,
            ];
        }

        return $servers->filter(fn ($s) => $s->enabled !== false && isset($parents[$s->parent_id ?: $s->id]))
            ->map(fn ($s) => ['server' => $s] + $parents[$s->parent_id ?: $s->id]);
    }
}
