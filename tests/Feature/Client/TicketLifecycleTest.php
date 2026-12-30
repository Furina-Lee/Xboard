<?php

namespace Tests\Feature\Client;

use App\Exceptions\ApiException;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Services\TicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TicketLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private User $member;
    private User $admin;
    private TicketService $tickets;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->tickets = app(TicketService::class);
        $this->member = $this->user('owner');
        $this->admin = $this->user('support');
        admin_setting(['ticket_must_wait_reply' => 0]);
    }

    private function user(string $name): User
    {
        return User::create([
            'email' => $name . '@example.test', 'password' => 'test', 'uuid' => $name,
            'token' => $name, 'is_admin' => $name === 'support',
        ]);
    }

    private function openTicket(): Ticket
    {
        return $this->tickets->createTicket($this->member->id, 'Example', 1, 'First');
    }

    public function test_second_staff_reply_restarts_the_24_hour_wait(): void
    {
        $ticket = $this->openTicket();
        $this->tickets->replyByAdmin($ticket->id, 'Staff reply', $this->admin->id);
        $ticket->refresh()->update(['updated_at' => time() - 90000]);
        $this->tickets->replyByAdmin($ticket->id, 'New information', $this->admin->id);
        $this->artisan('check:ticket')->assertSuccessful();
        $this->assertSame(Ticket::STATUS_OPENING, (int) $ticket->refresh()->status);
        $this->assertGreaterThan(time() - 60, $ticket->updated_at);
        $ticket->update(['updated_at' => time() - 90000]);
        $this->artisan('check:ticket')->assertSuccessful();
        $this->assertSame(Ticket::STATUS_CLOSED, (int) $ticket->refresh()->status);
        // Staff may add context to an archived ticket without re-opening it.
        $this->tickets->replyByAdmin($ticket->id, 'Staff note', $this->admin->id);
        $this->assertSame(Ticket::STATUS_CLOSED, (int) $ticket->refresh()->status);
        $this->assertSame(4, $ticket->messages()->count());
    }

    public function test_a_closed_ticket_rejects_a_member_reply_from_an_older_view(): void
    {
        $ticket = $this->openTicket()->refresh();
        Ticket::whereKey($ticket->id)->update(['status' => Ticket::STATUS_CLOSED]);
        try {
            $this->assertFalse($this->tickets->reply($ticket, 'Too late', $this->member->id));
        } catch (ApiException $e) {
            $this->assertSame(400, $e->getCode());
        }
        $this->assertSame(1, TicketMessage::count());
        $this->assertSame(Ticket::STATUS_CLOSED, (int) $ticket->refresh()->status);
    }

    public function test_wait_for_support_and_zero_text_are_both_respected(): void
    {
        admin_setting(['ticket_must_wait_reply' => 1]);
        $this->actingAs($this->member, 'sanctum');
        $ticket = $this->openTicket();
        $reply = fn (string $text) => $this->postJson('/api/v1/user/ticket/reply', ['id' => $ticket->id, 'message' => $text]);
        $reply('Wait')->assertBadRequest();
        $this->tickets->replyByAdmin($ticket->id, 'How many?', $this->admin->id);
        $reply('0')->assertOk();
        $reply('Duplicate')->assertBadRequest();
        $this->assertSame('0', $ticket->messages()->latest('id')->firstOrFail()->message);
        $this->assertSame(3, $ticket->messages()->count());
        $this->assertSame(Ticket::REPLY_STATUS_WAITING, (int) $ticket->refresh()->reply_status);
        $ticket->update(['updated_at' => time() - 90000]);
        $this->artisan('check:ticket')->assertSuccessful();
        $this->assertSame(Ticket::STATUS_OPENING, (int) $ticket->refresh()->status);
    }

    public function test_an_archived_ticket_without_its_account_does_not_break_the_inbox(): void
    {
        $this->actingAs($this->admin, 'sanctum');
        $this->openTicket();
        $archive = Ticket::create([
            'user_id' => 99999, 'subject' => 'Imported', 'level' => 1, 'status' => Ticket::STATUS_CLOSED,
            'reply_status' => Ticket::REPLY_STATUS_REPLIED, 'last_reply_user_id' => $this->admin->id,
        ]);
        $base = dirname(route('admin-theme.index', [], false)) . '/ticket';
        $this->postJson($base . '/fetch')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson($base . '/fetch?id=' . $archive->id)->assertOk()->assertJsonPath('data.user', null);
        $this->postJson($base . '/reply', ['id' => $archive->id, 'message' => 'Archive note'])->assertOk();
        $this->assertSame(1, $archive->messages()->count());
        Queue::assertNotPushed(\App\Jobs\SendEmailJob::class);
    }

    public function test_admin_ticket_filters_accept_single_status_values_and_arrays(): void
    {
        $this->actingAs($this->admin, 'sanctum');
        $ticket = $this->openTicket();
        $url = dirname(route('admin-theme.index', [], false)) . '/ticket/fetch';
        $this->getJson($url . '?reply_status=0&status=0')->assertOk()->assertJsonPath('data.0.id', $ticket->id);
        $this->postJson($url, ['status' => [0, 1], 'reply_status' => [0, 1]])->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($url . '?reply_status=1')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_duplicate_creation_preserves_the_callers_transaction(): void
    {
        $outer = DB::transactionLevel();
        DB::beginTransaction();
        try {
            $this->openTicket();
            try {
                $this->openTicket();
                $this->fail('A second open ticket should be refused.');
            } catch (ApiException $e) {
                $this->assertSame('存在未关闭的工单', $e->getMessage());
            }
            $this->assertSame($outer + 1, DB::transactionLevel());
            $this->assertSame(1, Ticket::count());
            $this->assertSame(1, TicketMessage::count());
        } finally {
            if (DB::transactionLevel() > $outer) {
                DB::rollBack($outer);
            }
        }
    }
}
