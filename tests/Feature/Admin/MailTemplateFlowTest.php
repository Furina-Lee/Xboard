<?php

namespace Tests\Feature\Admin;

use App\Jobs\SendEmailJob;
use App\Models\MailTemplate;
use App\Models\User;
use App\Services\MailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class MailTemplateFlowTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake();
        $this->base = dirname(route('admin-theme.index', [], false));
        $this->actingAs(User::create([
            'email' => 'editor@example.test', 'password' => 'test', 'uuid' => 'editor',
            'token' => 'editor', 'is_admin' => 1,
        ]), 'sanctum');
    }

    public function test_cancelled_mail_template_cannot_replace_a_saved_template(): void
    {
        $url = "$this->base/mail/template/save";
        $payload = ['name' => 'notify', 'subject' => 'Subject', 'content' => 'Original {{ content }}'];
        $this->postJson($url, $payload)->assertOk();
        \App\Models\MailTemplate::saving(static fn () => false);
        $this->postJson($url, ['subject' => 'Changed'] + $payload)
            ->assertStatus(500)->assertJsonPath('status', 'fail');
        $this->assertSame('Subject', \App\Models\MailTemplate::where('name', 'notify')->value('subject'));
    }

    public function test_bulk_mail_does_not_claim_that_removed_recipients_were_queued(): void
    {
        $id = User::query()->firstOrFail()->id;
        foreach ([[999999], [$id, 999999]] as $ids) {
            $this->postJson("$this->base/user/sendMail", [
                'scope' => 'selected', 'user_ids' => $ids, 'subject' => 'Test', 'content' => 'Notice',
            ])->assertStatus(409)->assertJsonPath('status', 'fail');
        }
        Queue::assertNotPushed(SendEmailJob::class);
    }

    public function test_a_cancelled_transport_must_not_report_a_test_email_as_sent(): void
    {
        Mail::shouldReceive('send')->once()->andReturnNull();
        $this->postJson("$this->base/config/testSendMail")->assertStatus(502)->assertJsonPath('status', 'fail');
        $this->postJson("$this->base/mail/template/save", [
            'name' => 'notify', 'subject' => 'Notice', 'content' => '{{content}}',
        ])->assertOk();
        Mail::shouldReceive('html')->once()->andReturnNull();
        $this->postJson("$this->base/mail/template/test", ['name' => 'notify'])
            ->assertStatus(500)->assertJsonPath('status', 'fail');
        $this->assertSame(2, \App\Models\MailLog::whereNotNull('error')->count());
    }

    public function test_preview_and_api_agree_on_spaced_placeholders_and_reject_missing_variables(): void
    {
        foreach (['notify' => 'content', 'verify' => 'code', 'mailLogin' => 'link'] as $name => $key) {
            $url = "{$this->base}/mail/template";
            $input = ['name' => $name, 'subject' => 'Test {{ name }}'];
            $raw = '<p>{{ ' . $key . ' }}</p>';
            $this->postJson("$url/save", $input + ['content' => $raw])->assertOk();
            $this->postJson("$url/save", $input + ['content' => '{{ ignored }}'])->assertUnprocessable();
            $this->getJson("$url/get?name=$name")->assertOk()->assertJsonPath('data.content', $raw);
            $this->postJson("$url/reset", ['name' => $name])->assertOk();
        }
    }

    public function test_settings_reject_invalid_smtp_ports_and_addresses_before_changing_the_mailer(): void
    {
        $url = "$this->base/config/save";
        $this->postJson($url, ['email_port' => '465', 'email_from_address' => 'mailer@example.test'])->assertOk();
        foreach ([0, -1, 65536, 'smtp', '25.8'] as $invalid) {
            $this->postJson($url, ['email_port' => $invalid])->assertUnprocessable();
        }
        $this->postJson($url, ['email_from_address' => 'mailer'])->assertUnprocessable();
        $this->assertEquals(465, admin_setting('email_port'));
        $this->assertSame('mailer@example.test', admin_setting('email_from_address'));
        $this->postJson($url, ['email_port' => '', 'email_from_address' => ''])->assertOk();
    }

    public function test_reminder_templates_can_hide_unavailable_actions_without_exposing_blade_to_the_editor(): void
    {
        foreach (['remindTraffic', 'remindExpire'] as $name) {
            $html = view("mail.default.$name", ['name' => 'Panel', 'url' => ''])->render();
            $this->assertStringNotContainsString('href=""', $html);
            $content = $this->getJson("$this->base/mail/template/get?name=$name")->assertOk()->json('data.content');
            $this->assertStringContainsString('href="{{url}}"', $content);
            $this->assertStringNotContainsString('@if', $content);
            $this->assertStringNotContainsString('@endif', $content);
        }
    }

    public function test_mail_subject_is_plain_text_while_html_body_is_escaped_once(): void
    {
        MailTemplate::create(['name' => 'notify', 'subject' => '{{ name }}', 'content' => '<p>{{ name }}</p>{{ content }}']);
        $mail = new Email();
        $html = null;
        Mail::shouldReceive('html')->once()->andReturnUsing(function ($body, $callback) use ($mail, &$html) {
            $html = $body;
            $callback(new Message($mail));
            return \Mockery::mock(\Illuminate\Mail\SentMessage::class);
        });
        $result = MailService::sendEmail([
            'email' => 'member@example.test', 'subject' => 'Test', 'template_name' => 'notify',
            'template_value' => ['name' => 'Books & Tea', 'content' => "A & B\nC", 'content_mode' => 'text'],
        ]);
        $this->assertNull($result['error']);
        $this->assertSame('Books & Tea', $mail->getSubject());
        $this->assertSame("<p>Books &amp; Tea</p>A &amp; B<br />\nC", $html);
    }

    public function test_mail_preview_uses_the_panel_url_and_honours_the_override(): void
    {
        $urls = [];
        Mail::shouldReceive('send')->twice()->andReturnUsing(function ($view, $values) use (&$urls) {
            $urls[] = $values['url'];
            return \Mockery::mock(\Illuminate\Mail\SentMessage::class);
        });
        foreach (['', 'https://custom.example.test/'] as $address) {
            admin_setting(['app_url' => $address]);
            $this->postJson("https://admin.example.test:8443{$this->base}/mail/template/test", [
                'name' => 'notify',
            ])->assertOk();
        }
        $this->assertSame(['https://admin.example.test:8443', 'https://custom.example.test'], $urls);
    }

    public function test_bulk_preview_uses_the_selected_account_and_never_reports_negative_remaining_bytes(): void
    {
        $user = User::create([
            'email' => 'reader@example.test', 'password' => 'test', 'uuid' => 'reader',
            'token' => 'reader', 'transfer_enable' => 1000, 'u' => 700, 'd' => 400,
        ]);
        admin_setting(['app_url' => '']);
        $this->postJson("https://panel.example.test{$this->base}/user/sendMail", [
            'scope' => 'selected', 'user_ids' => [$user->id], 'subject' => 'Usage',
            'content' => '{{app.url}} / {{user.email}} / {{user.transfer_used}} / {{user.transfer_left}} / {{user.plan_name|none}}',
        ])->assertOk();
        Queue::assertPushed(SendEmailJob::class, 1);
        $message = null;
        Mail::shouldReceive('send')->once()->andReturnUsing(function ($view, $values) use (&$message) {
            $message = $values['content'];
            return \Mockery::mock(\Illuminate\Mail\SentMessage::class);
        });
        Queue::pushed(SendEmailJob::class)->first()->handle();
        $this->assertSame('https://panel.example.test / reader@example.test / 1100 / 0 / none', $message);
    }
}
