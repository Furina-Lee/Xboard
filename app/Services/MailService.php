<?php

namespace App\Services;

use App\Jobs\SendEmailJob;
use App\Models\MailLog;
use App\Models\MailTemplate;
use App\Models\User;
use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class MailService
{
    public const NOT_SENT = '邮件发送已取消或邮件服务未确认发送';

    // Render {{key}} / {{key|default}} placeholders.
    private static function renderPlaceholders(string $template, array $vars): string
    {
        if ($template === '' || empty($vars)) {
            return $template;
        }

        return (string) preg_replace_callback('/\{\{\s*([a-zA-Z0-9_.-]+)(?:\|([^}]*))?\s*\}\}/', function ($m) use ($vars) {
            $key = $m[1];
            $default = array_key_exists(2, $m) ? trim((string) $m[2]) : null;

            if (!array_key_exists($key, $vars) || $vars[$key] === null || $vars[$key] === '') {
                return $default !== null ? $default : $m[0];
            }

            $value = $vars[$key];
            if (is_bool($value)) {
                return $value ? '1' : '0';
            }
            if (is_scalar($value)) {
                return (string) $value;
            }

            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
        }, $template);
    }

    /**
     * 获取需要发送提醒的用户总数
     */
    public function getTotalUsersNeedRemind(): int
    {
        return User::where(function ($query) {
            $query->where('remind_expire', true)
                ->orWhere('remind_traffic', true);
        })
            ->where('banned', false)
            ->whereNotNull('email')
            ->count();
    }

    /**
     * 分块处理用户提醒邮件
     */
    public function processUsersInChunks(int $chunkSize, ?callable $progressCallback = null): array
    {
        $statistics = [
            'processed_users' => 0,
            'expire_emails' => 0,
            'traffic_emails' => 0,
            'errors' => 0,
            'skipped' => 0,
        ];

        User::select('id', 'email', 'expired_at', 'transfer_enable', 'u', 'd', 'remind_expire', 'remind_traffic', 'banned')
            ->where(function ($query) {
                $query->where('remind_expire', true)
                    ->orWhere('remind_traffic', true);
            })
            ->where('banned', false)
            ->whereNotNull('email')
            ->chunkById($chunkSize, function ($users) use (&$statistics, $progressCallback) {
                $this->processUserChunk($users, $statistics);

                if ($progressCallback) {
                    $progressCallback();
                }

                // 定期清理内存
                if ($statistics['processed_users'] % 2500 === 0) {
                    gc_collect_cycles();
                }
            });

        return $statistics;
    }

    /**
     * 处理用户块
     */
    private function processUserChunk($users, array &$statistics): void
    {
        foreach ($users as $user) {
            try {
                $statistics['processed_users']++;
                $emailsSent = 0;

                // 检查并发送过期提醒
                if ($this->remindExpire($user)) {
                    $statistics['expire_emails']++;
                    $emailsSent++;
                }

                // 检查并发送流量提醒
                if ($this->remindTraffic($user)) {
                    $statistics['traffic_emails']++;
                    $emailsSent++;
                }

                if ($emailsSent === 0) {
                    $statistics['skipped']++;
                }

            } catch (\Exception $e) {
                $statistics['errors']++;

                Log::error('发送提醒邮件失败', [
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'error' => $e->getMessage()
                ]);
            }
        }
    }

    /**
     * 检查是否应该发送过期提醒
     */
    private function shouldSendExpireRemind(User $user): bool
    {
        if (!$user->remind_expire || $user->banned || $user->expired_at === null) {
            return false;
        }
        $expiredAt = $user->expired_at;
        $now = time();
        return $expiredAt > $now && $expiredAt <= $now + 86400;
    }

    /**
     * 检查是否应该发送流量提醒
     */
    private function shouldSendTrafficRemind(User $user): bool
    {
        if (!$user->remind_traffic || $user->banned || $user->transfer_enable <= 0
            || ($user->expired_at !== null && $user->expired_at <= time())) {
            return false;
        }

        $usedBytes = $user->u + $user->d;
        return $usedBytes >= 0.8 * $user->transfer_enable && $usedBytes < $user->transfer_enable;
    }

    public function remindTraffic(User $user): bool
    {
        if (!$this->shouldSendTrafficRemind($user)) {
            return false;
        }
        $flag = CacheKey::get('LAST_SEND_EMAIL_REMIND_TRAFFIC', $user->id);
        return $this->queueReminder($user, $flag, 'remindTraffic', __('The traffic usage in :app_name has reached 80%', [
            'app_name' => admin_setting('app_name', 'XBoard')
        ]));
    }

    public function remindExpire(User $user): bool
    {
        if (!$this->shouldSendExpireRemind($user)) {
            return false;
        }
        $flag = CacheKey::get('LAST_SEND_EMAIL_REMIND_EXPIRE', "{$user->id}_{$user->expired_at}");
        return $this->queueReminder($user, $flag, 'remindExpire', __('The service in :app_name is about to expire', [
            'app_name' => admin_setting('app_name', 'XBoard')
        ]));
    }

    private function queueReminder(User $user, string $flag, string $template, string $subject): bool
    {
        if (!Cache::add($flag, 1, 86400)) {
            return false;
        }
        try {
            SendEmailJob::dispatch([
                'email' => $user->email,
                'subject' => $subject,
                'template_name' => $template,
                'template_value' => [
                    'name' => admin_setting('app_name', 'XBoard'),
                    'url' => self::reminderUrl()
                ]
            ]);
        } catch (\Throwable $error) {
            Cache::forget($flag);
            throw $error;
        }
        return true;
    }

    private static function reminderUrl(): string
    {
        // Scheduled mail has no browser origin. Never send Laravel's default
        // localhost as the renewal target when no public address is configured.
        $site = trim((string) admin_setting('app_url', ''));
        if ($site === '') {
            $site = trim((string) config('app.url'));
            $host = strtolower((string) parse_url($site, PHP_URL_HOST));
            if (in_array($host, ['', 'localhost', '127.0.0.1', '0.0.0.0', '[::1]'], true)) {
                return '';
            }
        }
        return rtrim($site, '/');
    }

    /**
     * Keep the default Laravel mailer untouched. A long-lived worker can receive
     * jobs before and after a panel SMTP change, including clearing the override.
     */
    private static function mailer(): object
    {
        $key = 'xboard.panel_mailer';
        $host = trim((string) admin_setting('email_host', ''));
        if ($host === '') {
            app()->forgetInstance($key);
            return Mail::getFacadeRoot();
        }

        $config = config('mail');
        $config['host'] = $host;
        $port = admin_setting('email_port');
        $config['port'] = blank($port) ? ($config['port'] ?? 587) : $port;
        if (!filter_var($config['port'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]])) {
            throw new \InvalidArgumentException('SMTP 端口必须是 1 至 65535 之间的整数');
        }
        $config['port'] = (int) $config['port'];
        foreach (['encryption', 'username', 'password'] as $field) {
            $config[$field] = admin_setting("email_$field", $config[$field] ?? null);
        }
        $config['from'] = [
            'address' => admin_setting('email_from_address') ?: config('mail.from.address'),
            'name' => admin_setting('app_name', 'XBoard'),
        ];
        if ($config['encryption'] === 'ssl') {
            $config['scheme'] = 'smtps';
        }

        $cached = app()->bound($key) ? app($key) : null;
        if ($cached && $cached['config'] === $config) {
            return $cached['mailer'];
        }
        $mailer = Mail::build($config);
        $mailer->alwaysFrom($config['from']['address'], $config['from']['name']);
        foreach (['reply_to' => 'alwaysReplyTo', 'to' => 'alwaysTo'] as $field => $method) {
            if (isset($config[$field]['address'])) {
                $mailer->{$method}($config[$field]['address'], $config[$field]['name'] ?? null);
            }
        }
        if (isset($config['return_path']['address'])) {
            $mailer->alwaysReturnPath($config['return_path']['address']);
        }
        app()->instance($key, compact('config', 'mailer'));
        return $mailer;
    }

    /**
     * 发送邮件
     *
     * @param array $params 包含邮件参数的数组，必须包含以下字段：
     *   - email: 收件人邮箱地址
     *   - subject: 邮件主题
     *   - template_name: 邮件模板名称，例如 "welcome" 或 "password_reset"
     *   - template_value: 邮件模板变量，一个关联数组，包含模板中需要替换的变量和对应的值
     * @return array 包含邮件发送结果的数组，包含以下字段：
     *   - email: 收件人邮箱地址
     *   - subject: 邮件主题
     *   - template_name: 邮件模板名称
     *   - error: 如果邮件发送失败，包含错误信息；否则为 null
     * @throws \InvalidArgumentException 如果 $params 参数缺少必要的字段，抛出此异常
     */
    public static function sendEmail(array $params)
    {
        $email = $params['email'];
        $subject = $params['subject'];
        $templateName = $params['template_name'];

        $templateValue = $params['template_value'] ?? [];
        $vars = is_array($templateValue) ? ($templateValue['vars'] ?? []) : [];
        $contentMode = is_array($templateValue) ? ($templateValue['content_mode'] ?? null) : null;

        if (is_array($vars) && !empty($vars)) {
            $subject = self::renderPlaceholders((string) $subject, $vars);

            if (is_array($templateValue) && isset($templateValue['content']) && is_string($templateValue['content'])) {
                $templateValue['content'] = self::renderPlaceholders($templateValue['content'], $vars);
            }
        }

        if ($contentMode === 'text' && is_array($templateValue) && isset($templateValue['content']) && is_string($templateValue['content'])) {
            $templateValue['content'] = e($templateValue['content']);
        }

        $params['template_value'] = $templateValue;

        // Check for DB template override (cached to avoid per-email queries in bulk sends).
        // Cache 'none' sentinel for templates that don't exist in DB.
        $cacheKey = "mail_template:{$templateName}";
        $cached = Cache::get($cacheKey);
        if ($cached === null) {
            $dbTemplate = MailTemplate::where('name', $templateName)->first();
            Cache::put($cacheKey, $dbTemplate ?: 'none', 3600);
        } else {
            $dbTemplate = ($cached === 'none') ? null : $cached;
        }

        try {
            $mailer = self::mailer();
            if ($dbTemplate) {
                $renderVars = self::buildSafeVars($templateValue);
                // The subject is plain text. HTML entities belong only in the message body.
                $renderedSubject = self::renderPlaceholders($dbTemplate->subject, $templateValue);
                $renderedContent = self::renderPlaceholders($dbTemplate->content, $renderVars);
                $subject = $renderedSubject ?: $subject;

                $sent = $mailer->html($renderedContent, function ($message) use ($email, $subject) {
                    $message->to($email)->subject($subject);
                });
                $params['template_name'] = 'db:' . $templateName;
            } else {
                $params['template_name'] = 'mail.default.' . $templateName;
                $sent = $mailer->send(
                    $params['template_name'],
                    $params['template_value'],
                    function ($message) use ($email, $subject) {
                        $message->to($email)->subject($subject);
                    }
                );
            }
            // Laravel returns null when a MessageSending listener vetoes delivery.
            $error = $sent ? null : self::NOT_SENT;
        } catch (\Exception $e) {
            Log::error($e);
            $error = $e->getMessage();
        }
        $log = [
            'email' => $params['email'],
            'subject' => $params['subject'],
            'template_name' => $params['template_name'],
            'error' => $error,
        ];
        if (!MailLog::create($log)->exists) {
            // A log veto must not cause a delivered message to be sent twice.
            Log::warning('Mail delivery log was not saved', ['template' => $log['template_name']]);
        }
        return $log;
    }

    /**
     * Build HTML-escaped vars for DB template rendering.
     */
    private static function buildSafeVars(array $templateValue): array
    {
        $safe = [];
        foreach ($templateValue as $key => $value) {
            if (is_scalar($value)) {
                $safe[$key] = e((string) $value);
            }
        }
        // 'content' may be pre-escaped text or admin-authored HTML.
        // For text mode, apply nl2br so line breaks survive in DB templates
        // (Blade templates handle this with {!! nl2br($content) !!}).
        if (isset($templateValue['content'])) {
            $content = (string) $templateValue['content'];
            $contentMode = $templateValue['content_mode'] ?? null;
            $safe['content'] = ($contentMode === 'text') ? nl2br($content) : $content;
        }
        return $safe;
    }
}
