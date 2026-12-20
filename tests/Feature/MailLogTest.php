<?php

namespace Tests\Feature;

use App\Jobs\SendEmailJob;
use App\Models\MailLog;
use App\Models\MailTemplate;
use App\Services\MailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

final class MailLogTest extends TestCase
{
    use RefreshDatabase;

    private const MESSAGE = [
        'email' => 'recipient@example.com',
        'subject' => 'Notice',
        'template_name' => 'notify',
        'template_value' => ['content' => 'Test message'],
    ];

    public function test_successful_delivery_logs_only_message_metadata(): void
    {
        Mail::shouldReceive('send')->once();

        $log = MailService::sendEmail(self::MESSAGE);

        $this->assertSame([
            'email' => 'recipient@example.com',
            'subject' => 'Notice',
            'template_name' => 'mail.default.notify',
            'error' => null,
        ], $log);
        $this->assertDatabaseCount(MailLog::class, 1);
        $this->assertDatabaseHas(MailLog::class, $log);
    }

    public function test_failed_delivery_logs_the_error_and_releases_the_job_for_retry(): void
    {
        MailTemplate::create(['name' => 'notify', 'subject' => 'Notice', 'content' => '{{content}}']);
        Mail::shouldReceive('html')->once()->andThrow(new \RuntimeException('Delivery failed'));
        Log::shouldReceive('error')->once();
        $job = (new SendEmailJob(self::MESSAGE))->withFakeQueueInteractions();

        $job->handle();

        $job->assertReleased();
        $this->assertDatabaseHas(MailLog::class, [
            'email' => 'recipient@example.com',
            'subject' => 'Notice',
            'error' => 'Delivery failed',
        ]);
    }
}
