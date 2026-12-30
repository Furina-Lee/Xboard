<?php

namespace App\Http\Requests\Admin;

use App\Exceptions\ApiException;
use App\Services\LoonTemplate;
use App\Services\SubscriptionTemplateParser;
use App\Services\SubscriptionUserAgents;
use App\Services\ThemeService;
use App\Support\CommissionCalculator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ConfigSave extends FormRequest
{
    const RULES = [
        // invite & commission
        'invite_force' => '',
        'invite_commission' => 'nullable|integer|between:0,100',
        'invite_gen_limit' => 'nullable|integer|min:0',
        'invite_never_expire' => '',
        'commission_first_time_enable' => '',
        'commission_auto_check_enable' => '',
        'commission_withdraw_limit' => 'nullable|numeric|min:0|decimal:0,2',
        'commission_withdraw_method' => 'nullable|array',
        'withdraw_close_enable' => '',
        'commission_distribution_enable' => '',
        'commission_distribution_l1' => 'nullable|numeric|between:0,100|decimal:0,2',
        'commission_distribution_l2' => 'nullable|numeric|between:0,100|decimal:0,2',
        'commission_distribution_l3' => 'nullable|numeric|between:0,100|decimal:0,2',
        // site
        'logo' => 'nullable|url',
        'force_https' => '',
        'stop_register' => '',
        'app_name' => 'nullable|string',
        'app_description' => 'nullable|string',
        'app_url' => 'nullable|url',
        'subscribe_url' => 'nullable',
        'try_out_enable' => '',
        'try_out_plan_id' => 'integer|min:0',
        'try_out_hour' => 'numeric|min:0',
        'tos_url' => 'nullable|url',
        'currency' => '',
        'currency_symbol' => '',
        'ticket_must_wait_reply' => '',
        // subscribe
        'plan_change_enable' => '',
        'reset_traffic_method' => 'in:0,1,2,3,4',
        'surplus_enable' => '',
        'new_order_event_id' => '',
        'renew_order_event_id' => '',
        'change_order_event_id' => '',
        'show_info_to_server_enable' => '',
        'loon_full_config_enable' => 'boolean',
        'show_protocol_to_server_enable' => '',
        'subscribe_path' => '',
        // server
        'server_token' => 'nullable|min:16',
        'server_pull_interval' => 'integer|min:0',
        'server_push_interval' => 'integer|min:0',
        'expiry_remove_enable' => 'boolean',
        'expiry_grace_seconds' => 'integer|min:0',
        'device_limit_mode' => 'integer',
        'server_ws_enable' => 'boolean',
        'server_ws_url' => 'nullable|url',
        'node_installer_url' => ['nullable', 'string', 'max:2048', 'url:https'],
        'node_installer_instance' => ['nullable', 'string', 'regex:/\A[a-z0-9][a-z0-9-]{0,31}\z/'],
        'node_installer_version' => ['nullable', 'string', 'max:128', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/'],
        // frontend
        'frontend_theme' => 'nullable|string',
        'frontend_theme_sidebar' => 'nullable|in:dark,light',
        'frontend_theme_header' => 'nullable|in:dark,light',
        'frontend_theme_color' => 'nullable|in:default,darkblue,black,green',
        'frontend_background_url' => 'nullable|url',
        // email
        'email_host' => 'nullable|string|max:255',
        'email_port' => 'bail|nullable|integer|between:1,65535',
        'email_username' => '',
        'email_password' => '',
        'email_encryption' => '',
        'email_from_address' => 'nullable|email|max:254',
        'remind_mail_enable' => '',
        // telegram
        'telegram_bot_enable' => '',
        'telegram_bot_token' => '',
        'telegram_webhook_url' => 'nullable|url',
        'telegram_discuss_id' => '',
        'telegram_channel_id' => '',
        'telegram_discuss_link' => 'nullable|url',
        // app
        'windows_version' => '',
        'windows_download_url' => '',
        'macos_version' => '',
        'macos_download_url' => '',
        'android_version' => '',
        'android_download_url' => '',
        // safe
        'email_whitelist_enable' => 'boolean',
        'email_whitelist_suffix' => 'nullable|array',
        'email_gmail_limit_enable' => 'boolean',
        'captcha_enable' => 'boolean',
        'captcha_type' => 'in:recaptcha,turnstile,recaptcha-v3',
        'recaptcha_enable' => 'boolean',
        'recaptcha_key' => '',
        'recaptcha_site_key' => '',
        'recaptcha_v3_secret_key' => '',
        'recaptcha_v3_site_key' => '',
        'recaptcha_v3_score_threshold' => 'numeric|min:0|max:1',
        'turnstile_secret_key' => '',
        'turnstile_site_key' => '',
        'email_verify' => 'bool',
        'safe_mode_enable' => 'boolean',
        'register_limit_by_ip_enable' => 'boolean',
        'register_limit_count' => 'integer',
        'register_limit_expire' => 'integer',
        'secure_path' => 'min:8|regex:/^[\w-]*$/',
        'password_limit_enable' => 'boolean',
        'password_limit_count' => 'integer',
        'password_limit_expire' => 'integer',
        'default_remind_expire' => 'boolean',
        'default_remind_traffic' => 'boolean',
        'subscribe_template_surge' => 'bail|sometimes|required|string',
        'subscribe_template_surfboard' => 'bail|sometimes|required|string',
    ];
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        $template = [
            'bail', 'sometimes', 'required', 'string',
            static function (string $attribute, string $value, \Closure $fail): void {
                try {
                    if ($attribute === 'subscribe_template_singbox') {
                        SubscriptionTemplateParser::singBox($value);
                    } else {
                        SubscriptionTemplateParser::clash($value);
                    }
                } catch (ApiException $error) {
                    $name = substr($attribute, strlen('subscribe_template_'));
                    $fail($name . ' ' . $error->getMessage());
                }
            },
        ];
        return self::RULES + [
            'subscribe_template_singbox' => $template,
            'subscribe_template_clash' => $template,
            'subscribe_template_clashmeta' => $template,
            'subscribe_template_stash' => $template,
            SubscriptionUserAgents::SETTING => [
                'bail', 'nullable', 'string', 'max:4096',
                static function (string $attribute, string $value, \Closure $fail): void {
                    try {
                        SubscriptionUserAgents::parse($value);
                    } catch (\InvalidArgumentException $error) {
                        $fail($error->getMessage());
                    }
                },
            ],
            'subscribe_template_loon' => [
                'bail', 'nullable', 'string', 'max:65535',
                static function (string $attribute, string $value, \Closure $fail): void {
                    if (!LoonTemplate::isValid($value)) {
                        $fail('Loon 模板必须在 [Proxy] 段独占一行填写 {{PROXIES}}，且只出现一次。');
                    }
                },
            ],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if (!$validator->errors()->has('frontend_theme') && $this->filled('frontend_theme')
                && !app(ThemeService::class)->getThemeViewPath($this->input('frontend_theme'))) {
                $validator->errors()->add('frontend_theme', '主题已不可用，请重新选择');
            }
            $patch = $this->only([
                'commission_distribution_enable', 'commission_distribution_l1',
                'commission_distribution_l2', 'commission_distribution_l3',
            ]);
            if ($patch && $validator->errors()->isEmpty() && array_sum(CommissionCalculator::levels($patch)) > 10000) {
                $validator->errors()->add('commission_distribution_l1', '三级分销的比例合计不能超过 100%');
            }
        }];
    }

    public function messages()
    {
        // illiteracy prompt
        return [
            'invite_commission.between' => '邀请佣金比例应在 0 至 100 之间',
            'app_url.url' => '站点URL格式不正确，必须携带http(s)://',
            'email_port.integer' => 'SMTP 端口必须是 1 至 65535 之间的整数',
            'email_port.between' => 'SMTP 端口必须是 1 至 65535 之间的整数',
            'email_from_address.email' => '请填写有效的发件人邮箱地址',
            'subscribe_url.url' => '订阅URL格式不正确，必须携带http(s)://',
            'server_token.min' => '通讯密钥长度必须大于16位',
            'tos_url.url' => '服务条款URL格式不正确，必须携带http(s)://',
            'telegram_webhook_url.url' => 'Telegram Webhook地址格式不正确，必须携带http(s)://',
            'telegram_discuss_link.url' => 'Telegram群组地址必须为URL格式，必须携带http(s)://',
            'logo.url' => 'LOGO URL格式不正确，必须携带https(s)://',
            'secure_path.min' => '后台路径长度最小为8位',
            'secure_path.regex' => '后台路径只能为字母或数字',
            'captcha_type.in' => '人机验证类型只能选择 recaptcha、turnstile 或 recaptcha-v3',
            'recaptcha_v3_score_threshold.numeric' => 'reCAPTCHA v3 分数阈值必须为数字',
            'recaptcha_v3_score_threshold.min' => 'reCAPTCHA v3 分数阈值不能小于0',
            'recaptcha_v3_score_threshold.max' => 'reCAPTCHA v3 分数阈值不能大于1'
        ];
    }
}
