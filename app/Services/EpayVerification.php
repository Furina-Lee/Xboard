<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Jobs\RecheckEpayPayment;
use App\Models\Order;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * V1/V2 order inquiry following a verified, signed EPay notification.
 * Only identifiers, the amount and protocol version travel to the retry queue.
 */
final readonly class EpayVerification
{
    private const DELAYS = [15, 60, 180];

    private function __construct(
        public int $paymentId,
        private string $pid,
        public string $tradeNo,
        private string $gatewayNo,
        private int $cents,
        // A job serialized before V2 has no version field. Only new jobs supply it.
        private ?bool $v2,
    ) {
    }

    public static function gateway(mixed $url): string
    {
        $url = is_string($url) ? rtrim(trim($url), '/') : '';
        $parts = parse_url($url);
        if (!filter_var($url, FILTER_VALIDATE_URL) || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || str_contains($url, '\\')) {
            throw new ApiException('请配置有效的 HTTPS 易支付网关地址。');
        }
        return preg_replace('~/(?:(?:submit|mapi|api)\.php|api/pay/(?:submit|create|query))$~i', '', $url);
    }

    private static function cents(mixed $amount): ?int
    {
        if (!is_string($amount) && !is_int($amount) && !is_float($amount)) {
            return null;
        }
        if (!preg_match('/\A([0-9]{1,12})(?:\.([0-9]{1,2}))?\z/', (string) $amount, $parts)) {
            return null;
        }
        return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    public static function fromSignedNotification(array $config, array $params, EpayProtocol $protocol): array|false
    {
        $cents = self::cents($params['money'] ?? null);
        if (!$cents || empty($config['id']) || strlen($params['out_trade_no']) > 36
            || strlen($params['trade_no']) > 255) {
            return false;
        }
        $check = new self((int) $config['id'], (string) $config['pid'],
            $params['out_trade_no'], $params['trade_no'], $cents, $protocol->v2);
        return $check->confirm($config, $protocol, 0);
    }

    // Called both before network I/O and under the order row lock at settlement.
    public function matches(Order $order): bool
    {
        return $order->trade_no === $this->tradeNo
            && (int) $order->payment_id === $this->paymentId
            && (int) $order->total_amount + (int) $order->handling_amount === $this->cents
            && ((int) $order->status === Order::STATUS_PENDING
                || (in_array((int) $order->status, [Order::STATUS_PROCESSING, Order::STATUS_COMPLETED, Order::STATUS_DISCOUNTED], true)
                    && $order->callback_no === $this->gatewayNo));
    }

    public function verify(array $config, int $attempt = 0): array|false
    {
        try {
            $protocol = new EpayProtocol($config);
        } catch (ApiException) {
            $this->report('invalid_credentials');
            return false;
        }
        // Jobs queued before V2 was added have no version property and are V1.
        if (($this->v2 ?? false) !== $protocol->v2) {
            $this->report('protocol_changed');
            return false;
        }
        return $this->confirm($config, $protocol, $attempt);
    }

    private function confirm(array $config, EpayProtocol $protocol, int $attempt): array|false
    {
        $order = Order::where('trade_no', $this->tradeNo)->first();
        if (!$order || !$this->matches($order) || (string) ($config['pid'] ?? '') !== $this->pid
            || (int) ($config['id'] ?? 0) !== $this->paymentId) {
            $this->report('order_mismatch');
            return false;
        }
        $result = [
            'trade_no' => $this->tradeNo,
            'callback_no' => $this->gatewayNo,
            'epay_verification' => $this,
        ];
        if ((int) $order->status !== Order::STATUS_PENDING) {
            // An identical receipt was already settled. Do not charge or dispatch again.
            return $result;
        }

        $url = self::gateway($config['url'] ?? null);
        $data = $this->inquire($url, $protocol, $config);
        if (!$data || !$protocol->successful($data)
            || !in_array($data['status'] ?? null, [1, '1'], true)) {
            // Missing, unpaid or temporarily unavailable. Never acknowledge as paid.
            if (isset(self::DELAYS[$attempt]) && !in_array(config('queue.default'), ['sync', 'null'], true)) {
                Log::warning('EPay confirmation pending', ['order_id' => $order->id, 'attempt' => $attempt]);
                RecheckEpayPayment::dispatch($this, $attempt + 1)->delay(self::DELAYS[$attempt]);
            } else {
                $this->report('payment_unconfirmed');
            }
            return false;
        }

        foreach (['pid' => $this->pid, 'out_trade_no' => $this->tradeNo, 'trade_no' => $this->gatewayNo] as $key => $expected) {
            $value = $data[$key] ?? null;
            if ((!is_string($value) && !is_int($value)) || (string) $value !== $expected) {
                $this->report('gateway_order_mismatch');
                return false;
            }
        }
        if ($protocol->v2 && isset($data['refundmoney']) && $data['refundmoney'] !== ''
            && self::cents($data['refundmoney']) !== 0) {
            $this->report('gateway_refund');
            return false;
        }
        if (self::cents($data['money'] ?? null) !== $this->cents) {
            $this->report('gateway_amount_mismatch');
            return false;
        }
        return $result;
    }

    private function inquire(string $url, EpayProtocol $protocol, #[\SensitiveParameter] array $config): ?array
    {
        try {
            $options = [
                'allow_redirects' => false,
                'verify' => true,
                'http_errors' => false,
                'connect_timeout' => 2,
                'timeout' => 5,
            ];
            $fields = ['pid' => $this->pid, 'out_trade_no' => $this->tradeNo];
            if ($protocol->v2) {
                $options['form_params'] = $protocol->sign($fields);
                $response = app(Client::class)->post($url . '/api/pay/query', $options);
            } else {
                // Never log V1 client exceptions: the request URL contains the shared key.
                $options['query'] = ['act' => 'order', 'pid' => $this->pid, 'key' => $config['key'],
                    'out_trade_no' => $this->tradeNo];
                $response = app(Client::class)->get($url . '/api.php', $options);
            }
            if ($response->getStatusCode() !== 200) {
                return null;
            }
            $data = json_decode((string) $response->getBody(), true, 16, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
            return is_array($data) ? $data : null;
        } catch (\Exception) {
            return null;
        }
    }

    private function report(string $reason): void
    {
        Log::warning('EPay verification failed', [
            'payment_id' => $this->paymentId, 'trade_no' => $this->tradeNo, 'reason' => $reason,
        ]);
        try {
            if (admin_setting('telegram_bot_enable', false) && admin_setting('telegram_bot_token')
                && Cache::add('epay-alert:' . $this->paymentId . ':' . $reason, 1, 300)) {
                app(TelegramService::class)->sendMessageWithAdmin(
                    "易支付渠道 #{$this->paymentId} 查单异常（{$reason}），请查看面板日志并与商户账单核对。"
                );
            }
        } catch (\Throwable) {
            Log::warning('EPay administrator alert unavailable', ['payment_id' => $this->paymentId]);
        }
    }
}
