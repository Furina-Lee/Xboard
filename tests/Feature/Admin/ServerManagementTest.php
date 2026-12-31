<?php

namespace Tests\Feature\Admin;

use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\ServerMachine;
use App\Models\ServerRoute;
use App\Models\User;
use App\Services\ServerMonitor;
use App\Services\ServerService;
use App\Utils\CacheKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class ServerManagementTest extends TestCase
{
    use RefreshDatabase;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->url = dirname(route('admin-theme.index', [], false)) . '/server';
        $this->actingAs(User::create([
            'email' => 'admin@example.test', 'password' => 'test', 'uuid' => 'admin',
            'token' => 'admin', 'is_admin' => 1,
        ]), 'sanctum');
    }

    private function node(int $i, array $attributes = []): Server
    {
        return Server::withoutEvents(fn () => Server::create($attributes + [
            'name' => "Node $i", 'type' => Server::TYPE_MX, 'host' => 'node.test', 'sort' => $i,
            'port' => 443, 'server_port' => 8000 + $i, 'rate' => 1, 'enabled' => true, 'group_ids' => [1],
        ]));
    }

    public function test_single_node_edit_rejects_an_empty_patch_but_accepts_explicit_unbinding(): void
    {
        $node = $this->node(3);
        $this->postJson("$this->url/manage/update", ['id' => $node->id])->assertUnprocessable();
        $this->postJson("$this->url/manage/update", ['id' => $node->id, 'machine_id' => null])->assertOk();
        $this->assertNull($node->refresh()->machine_id);
    }

    public function test_failed_machine_save_never_returns_an_install_command_or_an_unsaved_token(): void
    {
        $machine = ServerMachine::create(['name' => 'Original', 'token' => 'old-token', 'is_active' => true]);
        ServerMachine::saving(static fn () => false);
        foreach ([
            ['save', ['name' => 'New']],
            ['save', ['name' => 'Edited', 'id' => $machine->id]],
            ['resetToken', ['id' => $machine->id]],
        ] as [$path, $payload]) {
            $this->postJson("$this->url/machine/$path", $payload)
                ->assertStatus(500)->assertJsonPath('status', 'fail')->assertJsonPath('data', null);
        }
        $this->assertSame(1, ServerMachine::count());
        $this->assertSame('Original', $machine->refresh()->name);
        $this->assertSame('old-token', $machine->token);
    }

    public function test_machine_delete_cancellation_keeps_the_nodes_bound_and_silent(): void
    {
        $machine = ServerMachine::create(['name' => 'Host', 'token' => 'old-token', 'is_active' => true]);
        $node = $this->node(1, ['machine_id' => $machine->id]);
        Redis::shouldReceive('publish')->never();
        ServerMachine::deleting(static fn () => false);
        $this->postJson("$this->url/machine/drop", ['id' => $machine->id])
            ->assertStatus(500)->assertJsonPath('status', 'fail');
        $this->assertSame($machine->id, $node->refresh()->machine_id);
        $this->assertNotNull($machine->fresh());
    }

    public function test_cancelled_copy_and_reset_do_not_report_success(): void
    {
        $server = $this->node(1, ['u' => 100, 'd' => 200]);
        Server::saving(static fn () => false);
        foreach (['copy', 'resetTraffic'] as $path) {
            $this->postJson("$this->url/manage/$path", ['id' => $server->id])
                ->assertStatus(500)->assertJsonPath('status', 'fail');
        }
        $this->assertSame(1, Server::count());
        $this->assertSame(100, (int) $server->refresh()->u);
        $this->assertSame(200, (int) $server->d);
    }

    public function test_failed_group_and_route_edits_do_not_return_success(): void
    {
        $group = new ServerGroup();
        $group->name = 'Group';
        $group->save();
        $route = ServerRoute::create(['remarks' => 'Old', 'match' => ['example.test'], 'action' => 'direct']);
        ServerGroup::saving(static fn () => false);
        ServerGroup::deleting(static fn () => false);
        ServerRoute::updating(static fn () => false);
        foreach ([
            'group/save' => ['id' => $group->id, 'name' => 'Changed'],
            'group/drop' => ['id' => $group->id],
            'route/save' => ['id' => $route->id, 'remarks' => 'Changed', 'action' => 'block', 'match' => ['example.test']],
        ] as $path => $payload) {
            $this->postJson("$this->url/$path", $payload)->assertStatus(500)->assertJsonPath('status', 'fail');
        }
        $this->assertSame('Group', $group->refresh()->name);
        $this->assertSame('Old', $route->refresh()->remarks);
    }

    public function test_moving_nodes_updates_both_machines_and_bulk_deleting_publishes_once_after_commit(): void
    {
        $old = ServerMachine::create(['name' => 'Old', 'token' => 'old-machine', 'is_active' => true]);
        $new = ServerMachine::create(['name' => 'New', 'token' => 'new-machine', 'is_active' => true]);
        $moving = $this->node(1, ['machine_id' => $old->id]);
        $kept = $this->node(2, ['machine_id' => $old->id]);
        $second = $this->node(3, ['machine_id' => $new->id]);
        $sent = [];
        Redis::shouldReceive('publish')->andReturnUsing(function ($channel, $payload) use (&$sent) {
            $event = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
            $sent[$event['machine_id']][] = [$channel, $event['event'], array_column($event['data']['nodes'], 'id')];
            return 1;
        });
        $this->postJson("{$this->url}/manage/batchUpdate", [
            'ids' => [$moving->id], 'machine_id' => $new->id,
        ])->assertOk();
        $this->assertSame([['node:push', 'sync.nodes', [$moving->id, $second->id]]], $sent[$new->id] ?? []);
        $this->assertSame([['node:push', 'sync.nodes', [$kept->id]]], $sent[$old->id] ?? []);
        $sent = [];
        DB::transaction(function () use ($moving, $second, &$sent) {
            $this->postJson("{$this->url}/manage/batchDelete", ['ids' => [$moving->id, $second->id]])->assertOk();
            $this->assertSame([], $sent);
        });
        $this->assertSame([$new->id => [['node:push', 'sync.nodes', []]]], $sent);
        $this->assertSame([$kept->id], Server::pluck('id')->all());
    }

    public function test_moving_and_reconfiguring_a_live_node_does_not_apply_the_new_settings_on_the_old_machine(): void
    {
        $old = ServerMachine::create(['name' => 'Old', 'token' => 'old-machine', 'is_active' => true]);
        $new = ServerMachine::create(['name' => 'New', 'token' => 'new-machine', 'is_active' => true]);
        $node = $this->node(1, ['machine_id' => $old->id]);
        Cache::put("node_ws_alive:{$node->id}", true, 300);
        $events = [];
        Redis::shouldReceive('publish')->andReturnUsing(function ($channel, $payload) use (&$events) {
            $event = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
            $events[] = [$event['event'], $event['machine_id'] ?? null];
            return 1;
        });
        DB::transaction(fn () => $node->update(['machine_id' => $new->id, 'server_port' => 9091, 'group_ids' => [2]]));
        $this->assertEqualsCanonicalizing([['sync.nodes', $old->id], ['sync.nodes', $new->id]], $events);
        $events = [];
        $node->update(['server_port' => 9092]);
        $this->assertSame([['sync.config', null]], $events);
    }

    public function test_stale_batches_neither_change_surviving_nodes_nor_publish(): void
    {
        Redis::shouldReceive('publish')->never();
        $node = $this->node(1, ['u' => 30, 'd' => 40, 'show' => true]);
        foreach (['batchUpdate', 'batchResetTraffic', 'batchDelete'] as $action) {
            $this->postJson("{$this->url}/manage/{$action}", [
                'ids' => [$node->id, $node->id + 99], 'show' => 0,
            ])->assertStatus(409);
            $node->refresh();
            $this->assertTrue($node->show);
            $this->assertSame(30, (int) $node->u);
            $this->assertSame(40, (int) $node->d);
        }
        $this->postJson("{$this->url}/manage/batchResetTraffic", ['ids' => [$node->id]])->assertOk();
        $this->assertSame(0, (int) $node->fresh()->u);
        $this->assertSame(0, (int) $node->fresh()->d);
    }

    public function test_copied_node_is_not_started_on_the_original_port(): void
    {
        $machine = ServerMachine::create(['name' => 'One', 'token' => 'one', 'is_active' => true]);
        $source = $this->node(1, ['machine_id' => $machine->id, 'show' => true, 'u' => 34, 'd' => 45]);
        Redis::shouldReceive('publish')->andReturn(1);
        $this->postJson("{$this->url}/manage/copy", ['id' => $source->id])->assertOk();
        $copy = Server::where('id', '!=', $source->id)->sole();
        $this->assertSame([$source->id], ServerService::getMachineNodes($machine)->pluck('id')->all());
        $this->assertFalse($copy->show);
        $this->assertFalse($copy->enabled);
        $this->assertSame($machine->id, (int) $copy->machine_id);
        $this->assertSame(0, (int) $copy->u + (int) $copy->d);
        $this->assertTrue($source->fresh()->enabled);
    }

    public function test_cannot_bind_deleted_machines_but_zero_and_null_still_unbind(): void
    {
        $machine = ServerMachine::create(['name' => 'One', 'token' => 'one', 'is_active' => true]);
        Redis::shouldReceive('publish')->andReturn(1);
        foreach (['update', 'batchUpdate'] as $i => $action) {
            $node = $this->node($i + 1, ['machine_id' => $machine->id]);
            $params = ['id' => $node->id, 'ids' => [$node->id]];
            $url = "{$this->url}/manage/{$action}";
            $this->postJson($url, $params + ['machine_id' => 9999])->assertStatus(422);
            $this->assertSame($machine->id, (int) $node->fresh()->machine_id);
            $this->postJson($url, $params + ['machine_id' => $i ? 0 : null])->assertOk();
            $this->assertNull($node->fresh()->machine_id);
        }
    }

    public function test_deletion_does_not_leave_orphaned_child_nodes(): void
    {
        $parent = $this->node(1);
        $child = $this->node(2, ['parent_id' => $parent->id]);
        $other = $this->node(3);
        $this->postJson("{$this->url}/manage/drop", ['id' => $parent->id])->assertStatus(409);
        $this->postJson("{$this->url}/manage/batchDelete", ['ids' => [$parent->id, $other->id]])->assertStatus(409);
        $this->assertSame(3, Server::count());
        $this->postJson("{$this->url}/manage/batchDelete", ['ids' => [$parent->id, $child->id]])->assertOk();
        $this->assertSame([$other->id], Server::pluck('id')->all());
    }

    public function test_saving_an_mx_node_rejects_stale_or_cyclic_references_and_accepts_unbinding(): void
    {
        $parent = $this->node(1);
        $child = $this->node(2, ['parent_id' => $parent->id]);
        $other = $this->node(3);
        $url = "{$this->url}/manage/save";
        $params = [
            'type' => 'mx', 'host' => 'node.test', 'name' => 'Edit', 'port' => '443',
            'server_port' => '8001', 'rate' => 1, 'protocol_settings' => ['network' => 'tcp', 'tls' => 0],
        ];
        foreach ([
            ['id' => $parent->id, 'parent_id' => $parent->id],
            ['id' => $parent->id, 'parent_id' => $child->id],
            ['id' => $parent->id, 'parent_id' => $other->id],
            ['id' => $other->id, 'parent_id' => 9999],
            ['id' => $other->id, 'machine_id' => 9999],
        ] as $invalid) {
            $this->postJson($url, $invalid + $params)->assertStatus(422);
        }
        $this->assertNull($parent->fresh()->parent_id);
        $this->assertNull($other->fresh()->machine_id);
        $this->postJson($url, ['id' => $child->id, 'parent_id' => '0', 'machine_id' => 0] + $params)->assertOk();
        $this->assertNull($child->fresh()->parent_id);
        $this->postJson($url, ['id' => $parent->id, 'parent_id' => $other->id] + $params)->assertOk();
        $this->assertSame($other->id, (int) $parent->fresh()->parent_id);
    }

    public function test_subscription_skips_orphans_and_shares_cached_status_without_exporting_the_parent(): void
    {
        $parent = $this->node(1, ['show' => true]);
        $child = $this->node(2, ['parent_id' => $parent->id, 'show' => true]);
        $this->node(3, ['parent_id' => 9999, 'show' => true]);
        $user = new User(['group_id' => 1, 'uuid' => 'user', 'transfer_enable' => 1000, 'u' => 0, 'd' => 0]);
        $keys = array_map(fn ($field) => CacheKey::get("SERVER_MX_{$field}", $parent->id),
            ['LAST_CHECK_AT', 'LAST_PUSH_AT', 'ONLINE_USER']);
        Cache::shouldReceive('many')->once()->with($keys)->andReturn(array_combine($keys, [time(), time(), 9]));
        $list = ServerService::getAvailableServers($user);
        $this->assertSame([$parent->id, $child->id], array_column($list, 'id'));
        $this->assertSame([9, 9], array_column($list, 'online'));
        $this->assertArrayNotHasKey('parent', $list[1]);
    }

    public function test_monitor_only_fetches_enabled_parent_heartbeats_and_user_counts_in_one_batch(): void
    {
        $parent = $this->node(1);
        $child = $this->node(2, ['parent_id' => $parent->id]);
        $this->node(3, ['enabled' => false]);
        $keys = array_map(fn ($field) => CacheKey::get("SERVER_MX_{$field}", $parent->id),
            ['LAST_CHECK_AT', 'ONLINE_USER']);
        Cache::shouldReceive('many')->once()->with($keys)->andReturn(array_combine($keys, [time(), 17]));
        $snapshot = ServerMonitor::snapshot();
        $this->assertSame([$parent->id, $child->id], $snapshot->keys()->all());
        $this->assertSame(17, $snapshot->get($child->id)['users']);
        $this->assertTrue($snapshot->get($parent->id)['online']);
    }

    public function test_dashboard_only_counts_enabled_nodes_backed_by_an_enabled_online_parent(): void
    {
        $parent = $this->node(1);
        $this->node(2, ['parent_id' => $parent->id]);
        $this->node(3, ['parent_id' => $parent->id, 'enabled' => false]);
        $disabled = $this->node(4, ['enabled' => false]);
        $this->node(5, ['parent_id' => $disabled->id]);
        $this->node(6, ['parent_id' => 9000]);
        $offline = $this->node(7);
        foreach ([$parent->id, $disabled->id, 9000] as $id) {
            Cache::put(CacheKey::get('SERVER_MX_LAST_CHECK_AT', $id), time(), 300);
        }
        Cache::put(CacheKey::get('SERVER_MX_LAST_CHECK_AT', $offline->id), time() - 900, 300);
        $base = dirname($this->url) . '/stat';
        $this->getJson("$base/getStats")->assertOk()->assertJsonPath('data.onlineNodes', 2);
        $this->getJson("$base/getOverride")->assertOk()->assertJsonPath('data.online_nodes', 2);
    }

    public function test_group_counts_and_node_lists_do_not_query_per_row(): void
    {
        // A rolled-back insert can still advance AUTO_INCREMENT on MariaDB.
        $groupIds = [];
        for ($i = 1; $i <= 12; $i++) {
            $group = new ServerGroup();
            $group->name = "Group $i";
            $group->save();
            $groupIds[$i] = $group->id;
        }
        $first = $this->node(1, ['group_ids' => [$groupIds[1], (string) $groupIds[1], (string) $groupIds[2]]]);
        for ($i = 2; $i <= 12; $i++) {
            $this->node($i, ['group_ids' => [(string) $groupIds[2], $groupIds[$i]], 'parent_id' => $first->id]);
        }
        Cache::put(CacheKey::get('SERVER_MX_LAST_CHECK_AT', $first->id), time(), 300);
        Cache::put(CacheKey::get('SERVER_MX_LAST_PUSH_AT', $first->id), time(), 300);
        Cache::put(CacheKey::get('SERVER_MX_METRICS', $first->id), ['active_connections' => 15], 300);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $groups = collect($this->getJson("{$this->url}/group/fetch")->assertOk()->json('data'))->keyBy('id');
            $this->assertSame(1, $groups[$groupIds[1]]['server_count']);
            $this->assertSame(12, $groups[$groupIds[2]]['server_count']);
            $this->assertSame(1, $groups[$groupIds[12]]['server_count']);
            $this->getJson("{$this->url}/manage/getNodes")->assertOk()->assertJsonCount(12, 'data')
                ->assertJsonCount(2, 'data.0.groups')->assertJsonCount(1, 'data.1.groups')
                ->assertJsonPath('data.1.parent.id', $first->id)
                ->assertJsonPath('data.1.available_status', Server::STATUS_ONLINE)
                ->assertJsonPath('data.1.online_conn', 15);
            $queries = collect(DB::getQueryLog())->filter(fn ($entry) =>
                preg_match('/from\s+["\x60]?v2_server(_group)?["\x60]?(\s|$)/i', $entry['query'])
            );
            $this->assertLessThanOrEqual(5, $queries->count());
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_old_and_new_route_rules_always_return_sequential_match_lists(): void
    {
        $route = ServerRoute::create([
            'remarks' => 'Old', 'match' => [0 => 'one.test', 2 => 'two.test'], 'action' => 'direct',
        ]);
        $this->getJson("{$this->url}/route/fetch")->assertOk()->assertJsonPath('data.0.match', ['one.test', 'two.test']);
        $this->postJson("{$this->url}/route/save", [
            'id' => $route->id, 'remarks' => 'Changed', 'match' => ['one.test', '', '0', 'two.test'], 'action' => 'direct',
        ])->assertOk();
        $this->assertSame(['one.test', '0', 'two.test'], $route->fresh()->match);
        $this->postJson("{$this->url}/route/save", [
            'remarks' => 'Empty', 'match' => [' ', ''], 'action' => 'direct',
        ])->assertUnprocessable();
        $this->postJson("{$this->url}/route/save", [
            'id' => 9000, 'remarks' => 'Deleted', 'match' => ['one.test'], 'action' => 'direct',
        ])->assertNotFound();
        $this->postJson("{$this->url}/group/save", ['id' => 9000, 'name' => 'Deleted'])->assertNotFound();
    }

    public function test_admin_status_uses_one_cache_batch_per_page_and_refreshes_the_next_request(): void
    {
        $parent = $this->node(1);
        $this->node(2, ['parent_id' => $parent->id]);
        $keys = array_map(fn ($field) => CacheKey::get("SERVER_MX_{$field}", $parent->id),
            ['LAST_CHECK_AT', 'LAST_PUSH_AT', 'ONLINE_USER', 'METRICS', 'LOAD_STATUS']);
        Cache::shouldReceive('many')->twice()->with($keys)->andReturn(
            array_combine($keys, [time(), time(), 12, ['active_connections' => 29], ['cpu' => 0.2]]),
            array_fill_keys($keys, null)
        );
        $first = ServerService::getAllServers()->toArray();
        foreach ($first as $item) {
            $this->assertSame(12, $item['online']);
            $this->assertSame(1, $item['is_online']);
            $this->assertSame(29, $item['online_conn']);
            $this->assertSame(0.2, $item['load_status']['cpu']);
        }
        $second = ServerService::getAllServers()->toArray();
        $this->assertSame(0, $second[1]['online']);
        $this->assertSame(0, $second[1]['is_online']);
        $this->assertSame(Server::STATUS_OFFLINE, $second[1]['available_status']);
        $this->assertSame(0, $second[1]['online_conn']);
    }
}
