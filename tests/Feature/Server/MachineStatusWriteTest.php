<?php

namespace Tests\Feature\Server;

use App\Models\ServerMachine;
use App\Models\ServerMachineLoadHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MachineStatusWriteTest extends TestCase
{
    use RefreshDatabase;

    public static function rejectedWrites(): array
    {
        return [[ServerMachine::class], [ServerMachineLoadHistory::class]];
    }

    #[DataProvider('rejectedWrites')]
    public function test_status_and_history_are_acknowledged_only_when_both_are_saved(string $model): void
    {
        $machine = ServerMachine::create(['name' => 'Fixture', 'token' => 'local-only', 'is_active' => true]);
        $params = ['machine_id' => $machine->id, 'token' => $machine->token, 'cpu' => 1.35, 'mem' => ['total' => 100, 'used' => 10]];
        $path = '/api/v2/server/machine/status';
        $this->postJson($path, $params)->assertOk()->assertJsonPath('data', true);
        $saved = $machine->refresh()->load_status;
        $lastSeen = $machine->last_seen_at;
        $this->travel(10)->seconds();
        $model::saving(static fn () => false);
        $params['cpu'] = 52;
        $this->postJson($path, $params)->assertStatus(500);
        $this->assertSame($saved, $machine->refresh()->load_status);
        $this->assertSame($lastSeen, $machine->last_seen_at);
        $this->assertSame(1, ServerMachineLoadHistory::where('machine_id', $machine->id)->count());
    }
}
