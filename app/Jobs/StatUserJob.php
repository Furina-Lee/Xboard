<?php


namespace App\Jobs;

use App\Models\StatUser;
use App\Support\TrafficAccounting;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StatUserJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected array $data;
    protected array $server;
    protected string $protocol;
    protected string $recordType;
    protected ?int $recordAt = null;

    public $tries = 3;
    public $timeout = 60;
    public $maxExceptions = 3;

    /**
     * Calculate the number of seconds to wait before retrying the job.
     */
    public function backoff(): array
    {
        return [1, 5, 10];
    }

    /**
     * Create a new job instance.
     */
    public function __construct(array $server, array $data, string $protocol, string $recordType = 'd', ?int $recordAt = null)
    {
        $this->onQueue('stat');
        $this->data = $data;
        $this->server = $server;
        $this->protocol = $protocol;
        $this->recordType = $recordType;
        $this->recordAt = $recordAt ?? TrafficAccounting::periodStart($recordType);
    }

    public function handle(): void
    {
        $recordAt = $this->recordAt ?? TrafficAccounting::periodStart($this->recordType);
        // The queue retries the entire batch. A partial commit would count earlier users twice.
        ksort($this->data, SORT_NUMERIC);
        DB::transaction(function () use ($recordAt) {
            foreach ($this->data as $uid => $v) {
                try {
                    $this->processUserStat($uid, [
                        TrafficAccounting::weightedBytes($v[0], $this->server['rate']),
                        TrafficAccounting::weightedBytes($v[1], $this->server['rate']),
                    ], $recordAt);
                } catch (\Exception $e) {
                    Log::error('StatUserJob failed for user ' . $uid . ': ' . $e->getMessage());
                    throw $e;
                }
            }
        }, 3);
    }

    protected function processUserStat(int $uid, array $v, int $recordAt): void
    {
        $driver = config('database.default');
        if ($driver === 'sqlite') {
            $this->processUserStatForSqlite($uid, $v, $recordAt);
        } elseif ($driver === 'pgsql') {
            $this->processUserStatForPostgres($uid, $v, $recordAt);
        } else {
            $this->processUserStatForOtherDatabases($uid, $v, $recordAt);
        }
    }

    protected function processUserStatForSqlite(int $uid, array $v, int $recordAt): void
    {
        $row = StatUser::firstOrNew([
            'user_id' => $uid,
            'server_rate' => $this->server['rate'],
            'record_at' => $recordAt,
            'record_type' => $this->recordType,
        ]);
        $row->u = ($row->u ?? 0) + $v[0];
        $row->d = ($row->d ?? 0) + $v[1];
        $row->save();
    }

    protected function processUserStatForOtherDatabases(int $uid, array $v, int $recordAt): void
    {
        StatUser::upsert(
            [
                'user_id' => $uid,
                'server_rate' => $this->server['rate'],
                'record_at' => $recordAt,
                'record_type' => $this->recordType,
                'u' => $v[0],
                'd' => $v[1],
                'created_at' => time(),
                'updated_at' => time(),
            ],
            ['user_id', 'server_rate', 'record_at', 'record_type'],
            [
                'u' => DB::raw("u + VALUES(u)"),
                'd' => DB::raw("d + VALUES(d)"),
                'updated_at' => time(),
            ]
        );
    }

    /**
     * PostgreSQL upsert with arithmetic increments using ON CONFLICT ... DO UPDATE
     */
    protected function processUserStatForPostgres(int $uid, array $v, int $recordAt): void
    {
        $table = (new StatUser())->getTable();
        $now = time();

        $sql = "INSERT INTO {$table} (user_id, server_rate, record_at, record_type, u, d, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ON CONFLICT (user_id, server_rate, record_at)
                DO UPDATE SET
                    u = {$table}.u + EXCLUDED.u,
                    d = {$table}.d + EXCLUDED.d,
                    updated_at = EXCLUDED.updated_at";

        DB::statement($sql, [
            $uid,
            $this->server['rate'],
            $recordAt,
            $this->recordType,
            $v[0],
            $v[1],
            $now,
            $now,
        ]);
    }
}
