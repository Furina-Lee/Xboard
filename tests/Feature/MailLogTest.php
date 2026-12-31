<?php

namespace Tests\Feature;

use App\Jobs\SendEmailJob;
use App\Models\MailLog;
use App\Models\MailTemplate;
use App\Services\MailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Event;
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
        Mail::shouldReceive('send')->once()->andReturn(\Mockery::mock(\Illuminate\Mail\SentMessage::class));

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

    public function test_worker_reuses_unchanged_transport_and_applies_new_and_cleared_mail_settings(): void
    {
        config([
            'mail.driver' => 'array',
            'mail.host' => 'default.example.test',
            'mail.from.address' => 'default@example.test',
        ]);
        $hosts = $senders = [];
        Mail::extend('array', function (array $config) use (&$hosts) {
            $hosts[] = $config['host'];
            return new ArrayTransport();
        });
        Event::listen(MessageSent::class, function (MessageSent $event) use (&$senders) {
            $senders[] = $event->message->getFrom()[0]->getAddress();
        });
        foreach (['one', 'one', 'two', ''] as $name) {
            admin_setting([
                'email_host' => $name ? "$name.example.test" : '',
                'email_from_address' => $name ? "$name@example.test" : '',
            ]);
            $result = MailService::sendEmail([
                'template_value' => ['content' => 'Hello', 'name' => 'Site', 'url' => 'https://example.test'],
            ] + self::MESSAGE);
            $this->assertNull($result['error']);
        }
        $this->assertSame(['one.example.test', 'two.example.test', 'default.example.test'], $hosts);
        $this->assertSame(['one@example.test', 'one@example.test', 'two@example.test', 'default@example.test'], $senders);
        $this->assertSame('default.example.test', config('mail.host'));
        $this->assertSame('default@example.test', config('mail.from.address'));
    }
}
