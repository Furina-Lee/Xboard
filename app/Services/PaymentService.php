<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\Payment;
use App\Support\SecretFields;
use App\Services\Plugin\PluginManager;
use App\Services\Plugin\HookManager;

class PaymentService
{
    public $method;
    protected $config;
    protected $payment;
    protected $pluginManager;
    protected ?string $configuredMethod = null;

    public function __construct($method, $id = NULL, $uuid = NULL)
    {
        $this->method = $method;
        $this->pluginManager = app(PluginManager::class);

        if ($method === 'temp') {
            return;
        }

        if ($id) {
            $paymentModel = Payment::find($id);
            if (!$paymentModel) {
                throw new ApiException('payment not found');
            }
            $payment = $paymentModel->makeVisible('config')->toArray();
        }
        if ($uuid) {
            $paymentModel = Payment::where('uuid', $uuid)->first();
            if (!$paymentModel) {
                throw new ApiException('payment not found');
            }
            $payment = $paymentModel->makeVisible('config')->toArray();
        }

        $this->config = [];
        if (isset($payment)) {
            $this->configuredMethod = $payment['payment'];
            $this->config = is_string($payment['config']) ? json_decode($payment['config'], true) : $payment['config'];
            if (!is_array($this->config)) {
                throw new ApiException('invalid payment config');
            }
            $this->config['enable'] = $payment['enable'];
            $this->config['id'] = $payment['id'];
            $this->config['uuid'] = $payment['uuid'];
            $this->config['notify_domain'] = $payment['notify_domain'] ?? '';
        }

        // Queue workers do not pass through the HTTP plugin middleware.
        $this->pluginManager->initializeEnabledPlugins();
        $paymentMethods = $this->getAvailablePaymentMethods();
        // Keep saved EPays methods usable when the former upload has been removed.
        if ($method === 'EPays' && $this->configuredMethod === 'EPays'
            && !isset($paymentMethods['EPays']) && isset($paymentMethods['EPay'])) {
            $paymentMethods['EPays'] = $paymentMethods['EPay'];
        }
        if (isset($paymentMethods[$this->method])) {
            $pluginCode = $paymentMethods[$this->method]['plugin_code'];
            $paymentPlugins = $this->pluginManager->getEnabledPaymentPlugins();
            foreach ($paymentPlugins as $plugin) {
                if ($plugin->getPluginCode() === $pluginCode) {
                    $this->payment = clone $plugin;
                    $this->payment->setConfig($this->config);
                    return;
                }
            }
        }

        throw new ApiException('payment method is unavailable');
    }

    public function notify($params)
    {
        // Forms may preview another plugin; callbacks must use the configured verifier.
        if ($this->configuredMethod !== $this->method) {
            throw new ApiException('payment method mismatch');
        }
        if (!$this->config['enable'])
            throw new ApiException('gate is not enable');
        return $this->payment->notify($params);
    }

    public function recheckEpay(EpayVerification $check, int $attempt): array|false
    {
        if (!in_array($this->method, ['EPay', 'EPays'], true)
            || $this->configuredMethod !== $this->method || !$this->config['enable']) {
            return false;
        }
        return $check->verify($this->config, $attempt);
    }

    public static function completeNotification(array $verify): bool
    {
        $check = $verify['epay_verification'] ?? null;
        unset($verify['epay_verification']);
        HookManager::call('payment.notify.verified', $verify);
        $order = Order::where('trade_no', $verify['trade_no'])->first();
        if (!$order) {
            return false;
        }
        if ((int) $order->status !== Order::STATUS_PENDING) {
            return $check === null || $check->matches($order);
        }

        $guard = $check ? $check->matches(...) : null;
        return (new OrderService($order))->paid($verify['callback_no'], $guard, notify: true);
    }

    /** The URL copied in the admin panel must match the one sent to the gateway. */
    public static function notificationUrl(string $method, string $uuid, ?string $domain): string
    {
        $default = url("/api/v1/guest/payment/notify/{$method}/{$uuid}");
        $base = rtrim(trim((string) $domain), '/');
        return $base === '' ? $default : $base . parse_url($default, PHP_URL_PATH);
    }

    public function pay($order)
    {
        return $this->payment->pay([
            'notify_url' => self::notificationUrl($this->method, $this->config['uuid'], $this->config['notify_domain']),
            'return_url' => source_base_url('/#/order/' . $order['trade_no']),
            'trade_no' => $order['trade_no'],
            'total_amount' => $order['total_amount'],
            'user_id' => $order['user_id'],
            'stripe_token' => $order['stripe_token']
        ]);
    }

    public function form()
    {
        $form = $this->payment->form();
        $config = SecretFields::formValues($this->config ?? [], $form);
        $result = [];
        foreach ($form as $key => $field) {
            $value = $config[$key] ?? $field['default'] ?? '';
            $hidden = ($field['sensitive'] ?? false) && $value !== '';
            $result[$key] = [
                'type' => $field['type'],
                'label' => $field['label'] ?? '',
                'placeholder' => $hidden ? '已配置。商户和网关不变时留空保留原私钥。' : ($field['placeholder'] ?? ''),
                'description' => $field['description'] ?? '',
                'value' => $hidden ? '' : $value,
                'options' => $field['select_options'] ?? $field['options'] ?? []
            ];
        }
        return $result;
    }

    /**
     * 获取所有可用的支付方式
     */
    public function getAvailablePaymentMethods(): array
    {
        $methods = [];

        $methods = HookManager::filter('available_payment_methods', $methods);

        return $methods;
    }

    /**
     * 获取所有支付方式名称列表（用于管理后台）
     */
    public static function getAllPaymentMethodNames(): array
    {
        $pluginManager = app(PluginManager::class);
        $pluginManager->initializeEnabledPlugins();

        $instance = new self('temp');
        $methods = $instance->getAvailablePaymentMethods();

        if (isset($methods['EPay']) && !isset($methods['EPays'])
            && Payment::where('payment', 'EPays')->exists()) {
            $methods['EPays'] = $methods['EPay'];
        }
        return array_keys($methods);
    }
}
