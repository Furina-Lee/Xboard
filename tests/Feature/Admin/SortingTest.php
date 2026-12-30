<?php

namespace Tests\Feature\Admin;

use App\Models\Knowledge;
use App\Models\Notice;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SortingTest extends TestCase
{
    use RefreshDatabase;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->url = dirname(route('admin-theme.index', [], false));
        $this->actingAs(User::create([
            'email' => 'admin@example.test', 'password' => 'test', 'uuid' => 'admin',
            'token' => 'admin', 'is_admin' => 1,
        ]), 'sanctum');
    }

    private function lists(): iterable
    {
        yield 'plan' => fn ($i) => Plan::create([
            'name' => "Plan $i", 'sort' => $i, 'transfer_enable' => 20, 'prices' => ['monthly' => 8],
        ]);
        yield 'knowledge' => fn ($i) => Knowledge::create([
            'title' => "Guide $i", 'body' => 'Instructions', 'language' => 'zh-CN',
            'category' => 'Manual', 'sort' => $i, 'show' => true,
        ]);
        yield 'notice' => fn ($i) => Notice::create([
            'title' => "Notice $i", 'content' => 'News', 'sort' => $i, 'show' => true,
        ]);
        yield 'payment' => fn ($i) => Payment::create([
            'payment' => 'EPay', 'name' => "Method $i", 'uuid' => "method-$i", 'sort' => $i, 'config' => [],
        ]);
        yield 'server/manage' => fn ($i) => Server::create([
            'name' => "Node $i", 'type' => Server::TYPE_MX, 'host' => 'node.test', 'sort' => $i,
            'port' => 443, 'server_port' => 8000 + $i, 'rate' => 1, 'group_ids' => [1],
        ]);
    }

    private function payload(string $path, array $ids): array
    {
        if ($path !== 'server/manage') {
            return ['ids' => $ids];
        }
        return array_map(fn ($id, $pos) => ['id' => $id, 'order' => $pos + 1], $ids, array_keys($ids));
    }

    public function test_successful_reorder_and_stale_lists_are_atomic(): void
    {
        foreach ($this->lists() as $path => $create) {
            $one = $create(1);
            $two = $create(2);
            $ids = [$two->id, $one->id];
            $url = "{$this->url}/$path/sort";
            $this->postJson($url, $this->payload($path, $ids))->assertOk();
            $this->assertEquals(2, $one->fresh()->sort, $path);
            $this->assertEquals(1, $two->fresh()->sort, $path);
            $depth = DB::transactionLevel();
            $this->postJson($url, $this->payload($path, [$one->id, 9000]))->assertStatus(409);
            $this->postJson($url, $this->payload($path, [$one->id, $one->id]))->assertUnprocessable();
            $this->assertSame($depth, DB::transactionLevel(), $path);
            $this->assertEquals(2, $one->fresh()->sort, $path);
            $this->assertEquals(1, $two->fresh()->sort, $path);
        }
    }

    public function test_editing_an_already_removed_article_or_notice_returns_a_useful_error(): void
    {
        $this->getJson("{$this->url}/knowledge/fetch?id=999")->assertNotFound();
        $this->postJson("{$this->url}/knowledge/save", [
            'id' => 999, 'title' => 'Guide', 'body' => 'Text', 'category' => 'News', 'language' => 'zh-CN',
        ])->assertNotFound();
        $this->postJson("{$this->url}/notice/save", [
            'id' => 999, 'title' => 'News', 'content' => 'Removed',
        ])->assertNotFound();
        $this->assertSame(0, Knowledge::count());
        $this->assertSame(0, Notice::count());
    }
}
