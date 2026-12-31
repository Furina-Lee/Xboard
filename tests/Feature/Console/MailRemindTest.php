<?php

namespace Tests\Feature\Console;

use App\Jobs\SendEmailJob;
use App\Models\User;
use App\Services\MailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MailRemindTest extends TestCase
{
    use RefreshDatabase;

    public function test_traffic_reminder_skips_expired_users_and_counts_only_queued_messages(): void
    {
        Queue::fake();
        $now = time();
        $this->user(1, $now - 60, 90);
        $this->user(2, $now, 80);
        $this->user(3, null, 80); // no time limit
        $this->user(4, $now + 86400, 99);
        $this->user(5, $now + 86400, 79);
        $this->user(6, $now + 86400, 100);
        $this->user(7, $now + 86400, 101);
        $this->user(8, $now + 86400, 90, 0);
        $service = new MailService();
        $stats = $service->processUsersInChunks(3);
        Queue::assertPushed(SendEmailJob::class, 2);
        $this->assertSame(2, $stats['traffic_emails']);
        $this->assertSame($stats['processed_users'] - 2, $stats['skipped']);
        $this->assertSame(0, $stats['errors']);

        $again = $service->processUsersInChunks(2);
        $this->assertSame(0, $again['traffic_emails']);
        $this->assertSame($again['processed_users'], $again['skipped']);
        Queue::assertPushed(SendEmailJob::class, 2);
    }

    public function test_direct_traffic_notification_suppresses_expired_and_disabled_accounts(): void
    {
        Queue::fake();
        $service = new MailService();
        $service->remindTraffic($this->user(1, time() - 1, 85));
        $user = $this->user(2, time() + 60, 85);
        $user->remind_traffic = false;
        $service->remindTraffic($user);
        Queue::assertNotPushed(SendEmailJob::class);
        $user->remind_traffic = true;
        $service->remindTraffic($user);
        $service->remindTraffic($user);
        Queue::assertPushed(SendEmailJob::class, 1);
    }

    public function test_expiry_reminder_is_sent_once_per_expiry_even_when_the_job_restarts(): void
    {
        Queue::fake();
        $user = $this->user(1, time() + 3600, 30);
        $user->update(['remind_expire' => true]);
        $service = new MailService();
        $this->assertSame(1, $service->processUsersInChunks(1)['expire_emails']);
        $this->assertSame(0, $service->processUsersInChunks(1)['expire_emails']);
        Queue::assertPushed(SendEmailJob::class, 1);
        $user->update(['expired_at' => time() + 7200]);
        $this->assertSame(1, $service->processUsersInChunks(1)['expire_emails']);
        Queue::assertPushed(SendEmailJob::class, 2);
    }

    public function test_background_mail_uses_configured_sites_and_does_not_send_localhost_links(): void
    {
        Queue::fake();
        $service = new MailService();
        $links = [];
        Mail::shouldReceive('send')->times(3)->andReturnUsing(function ($view, $values) use (&$links) {
            $links[] = $values['url'];
            return \Mockery::mock(\Illuminate\Mail\SentMessage::class);
        });
        admin_setting(['app_url' => '']);
        config(['app.url' => 'http://localhost']);
        $service->remindTraffic($this->user(1, null, 90));
        config(['app.url' => 'https://default.example.test/']);
        $service->remindTraffic($this->user(2, null, 90));
        admin_setting(['app_url' => 'https://panel.example.test/site/']);
        $service->remindTraffic($this->user(3, null, 90));
        Queue::pushed(SendEmailJob::class)->each(fn ($job) => $job->handle());
        $this->assertSame(['', 'https://default.example.test', 'https://panel.example.test/site'], $links);
    }

    private function user(int $id, ?int $expiry, int $usage, int $limit = 100): User
    {
        return User::create([
            'email' => "mail{$id}@example.test", 'uuid' => "mail-{$id}", 'token' => md5("test-$id"),
            'password' => 'test', 'u' => 20, 'd' => $usage - 20, 'transfer_enable' => $limit,
            'expired_at' => $expiry, 'remind_traffic' => true, 'remind_expire' => false, 'banned' => false,
        ]);
    }
}
