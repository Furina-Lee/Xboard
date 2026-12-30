<?php
namespace App\Services;


use App\Exceptions\ApiException;
use App\Jobs\SendEmailJob;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Services\Plugin\HookManager;

class TicketService
{
    public function reply($ticket, $message, $userId)
    {
        try {
            [$current, $reply] = DB::transaction(function () use ($ticket, $message, $userId) {
                $current = Ticket::whereKey($ticket->id)->lockForUpdate()->first();
                if (!$current || (int) $current->user_id !== (int) $ticket->user_id) {
                    throw new ApiException(__('Ticket does not exist'));
                }

                // Staff may append an additional note to a closed ticket. For a member,
                // recheck the latest state after a concurrent close or reply finishes.
                $owner = (int) $userId === (int) $current->user_id;
                if ($owner && (int) $current->status === Ticket::STATUS_CLOSED) {
                    throw new ApiException(__('The ticket is closed and cannot be replied'));
                }
                if ($owner && (int) admin_setting('ticket_must_wait_reply', 0)
                    && (int) $current->messages()->latest('id')->value('user_id') === (int) $userId) {
                    throw new ApiException(__('Please wait for the technical enginneer to reply'));
                }

                $reply = TicketMessage::create([
                    'user_id' => $userId,
                    'ticket_id' => $current->id,
                    'message' => $message,
                ]);
                $current->reply_status = $owner ? Ticket::REPLY_STATUS_WAITING : Ticket::REPLY_STATUS_REPLIED;
                $current->last_reply_user_id = $userId;
                // Repeated replies by the same author otherwise leave no dirty fields.
                $current->updated_at = now()->timestamp;
                if (!$reply->exists || !$current->save()) {
                    throw new \RuntimeException('工单消息保存失败');
                }
                return [$current, $reply];
            });
            $ticket->setRawAttributes($current->getAttributes(), true);
            return $reply;
        } catch (ApiException $e) {
            throw $e;
        } catch (\Exception $e) {
            report($e);
            return false;
        }
    }

    public function replyByAdmin($ticketId, $message, $userId): void
    {
        $ticket = Ticket::where('id', $ticketId)->first();
        if (!$ticket) {
            throw new ApiException('工单不存在');
        }
        $ticketMessage = $this->reply($ticket, $message, $userId);
        if (!$ticketMessage) {
            throw new ApiException('工单回复失败');
        }
        HookManager::call('ticket.reply.admin.after', [$ticket, $ticketMessage]);
        $this->sendEmailNotify($ticket, $ticketMessage);
    }

    public function createTicket($userId, $subject, $level, $message)
    {
        return DB::transaction(function () use ($userId, $subject, $level, $message) {
            // Lock a row that also exists when the member has no prior tickets.
            if (!User::whereKey($userId)->lockForUpdate()->first(['id'])) {
                throw new ApiException(__('The user does not exist'));
            }
            if (Ticket::where('status', Ticket::STATUS_OPENING)->where('user_id', $userId)->lockForUpdate()->first(['id'])) {
                throw new ApiException('存在未关闭的工单');
            }
            $ticket = Ticket::create([
                'user_id' => $userId,
                'subject' => $subject,
                'level' => $level,
                'reply_status' => Ticket::REPLY_STATUS_WAITING,
                'last_reply_user_id' => $userId,
            ]);
            if (!$ticket->exists) {
                throw new ApiException('工单创建失败');
            }
            $ticketMessage = TicketMessage::create([
                'user_id' => $userId,
                'ticket_id' => $ticket->id,
                'message' => $message,
            ]);
            if (!$ticketMessage->exists) {
                throw new ApiException('工单消息创建失败');
            }
            return $ticket;
        });
    }

    // 半小时内不再重复通知
    private function sendEmailNotify(Ticket $ticket, TicketMessage $ticketMessage)
    {
        $user = User::find($ticket->user_id);
        if (!$user || !$user->email) {
            return;
        }
        $cacheKey = 'ticket_sendEmailNotify_' . $ticket->user_id;
        if (!Cache::get($cacheKey)) {
            Cache::put($cacheKey, 1, 1800);
            SendEmailJob::dispatch([
                'email' => $user->email,
                'subject' => '您在' . admin_setting('app_name', 'XBoard') . '的工单得到了回复',
                'template_name' => 'notify',
                'template_value' => [
                    'name' => admin_setting('app_name', 'XBoard'),
                    'url' => url('/'),
                    'content_mode' => 'text',
                    'content' => "主题：{$ticket->subject}\r\n回复内容：{$ticketMessage->message}"
                ]
            ]);
        }
    }
}
