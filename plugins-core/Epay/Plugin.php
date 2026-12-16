<?php

namespace Plugin\Epay;

use App\Services\Plugin\AbstractPlugin;
use App\Contracts\PaymentInterface;
use App\Services\EpayVerification;
use App\Exceptions\ApiException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public function boot(): void
    {
        $this->filter('available_payment_methods', function ($methods) {
            if ($this->getConfig('enabled', true)) {
                $method = $this->getPluginCode() === 'epays' ? 'EPays' : 'EPay';
                $methods[$method] = [
                    'name' => $this->getConfig('display_name', '易支付'),
                    'icon' => $this->getConfig('icon', '💳'),
                    'plugin_code' => $this->getPluginCode(),
                    'type' => 'plugin'
                ];
            }
            return $methods;
        });
    }

    public function form(): array
    {
        return [
            'url' => [
                'label' => '支付网关地址',
                'type' => 'string',
                'required' => true,
                'description' => '填写彩虹易支付 V1 的 HTTPS 网关根地址，需支持单笔订单查询。'
            ],
            'pid' => [
                'label' => '商户ID',
                'type' => 'string',
                'description' => '请填写商户ID',
                'required' => true
            ],
            'key' => [
                'label' => '通信密钥',
                'type' => 'string',
                'required' => true,
                'description' => '请填写通信密钥'
            ],
            'interface' => [
                'label' => '支付接口',
                'type' => 'string',
                'default' => 'submit',
                'description' => 'submit 为收银台（默认），mapi 为扫码支付。'
            ],
            'type' => [
                'label' => '支付类型',
                'type' => 'string',
                'description' => 'mapi 必填，如 alipay、wxpay、qqpay。submit 可留空。'
            ],
        ];
    }

    public function pay($order): array
    {
        $gateway = EpayVerification::gateway($this->getConfig('url'));
        $interface = strtolower(trim((string) $this->getConfig('interface', '')));
        if (!in_array($interface, ['', 'submit', 'mapi'], true)) {
            throw new ApiException('易支付接口请填写 submit 或 mapi。');
        }
        $params = [
            'money' => $order['total_amount'] / 100,
            'name' => $order['trade_no'],
            'notify_url' => $order['notify_url'],
            'return_url' => $order['return_url'],
            'out_trade_no' => $order['trade_no'],
            'pid' => $this->getConfig('pid')
        ];

        $paymentType = trim((string) $this->getConfig('type'));
        if ($paymentType !== '') {
            $params['type'] = $paymentType;
        }
        if ($interface === 'mapi') {
            if ($paymentType === '') {
                throw new ApiException('mapi 支付需要配置支付类型。');
            }
            $ip = request()->ip();
            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                throw new ApiException('无法获取支付客户端地址。');
            }
            $params['clientip'] = $ip;
            $params['device'] = preg_match('/Android|iPhone|iPad|Mobile/i', request()->userAgent() ?? '') ? 'mobile' : 'pc';
        }

        ksort($params);
        $str = stripslashes(urldecode(http_build_query($params))) . $this->getConfig('key');
        $params['sign'] = md5($str);
        $params['sign_type'] = 'MD5';

        if ($interface === 'mapi') {
            return $this->mapi($gateway, $params);
        }
        return [
            'type' => 1,
            'data' => $gateway . '/submit.php?' . http_build_query($params)
        ];
    }

    private function mapi(string $gateway, array $params): array
    {
        try {
            $response = app(Client::class)->post($gateway . '/mapi.php', [
                'form_params' => $params,
                'connect_timeout' => 3,
                'timeout' => 10,
                'allow_redirects' => false,
                'http_errors' => false,
                'verify' => true,
            ]);
            $data = json_decode((string) $response->getBody(), true, 16, JSON_THROW_ON_ERROR);
        } catch (GuzzleException | \JsonException) {
            throw new ApiException('易支付下单暂时不可用，请稍后重试。');
        }
        if ($response->getStatusCode() !== 200 || !is_array($data)
            || !in_array($data['code'] ?? null, [1, '1'], true)) {
            throw new ApiException('易支付下单失败，请检查支付渠道配置。');
        }

        // The panel renders type 0 as a QR code and opens type 1 in a new window.
        if (is_string($data['qrcode'] ?? null) && trim($data['qrcode']) !== '') {
            return ['type' => 0, 'data' => trim($data['qrcode'])];
        }
        $url = $data['payurl'] ?? null;
        if (is_string($url) && filter_var($url, FILTER_VALIDATE_URL)
            && strtolower(parse_url($url, PHP_URL_SCHEME)) === 'https'
            && parse_url($url, PHP_URL_USER) === null) {
            return ['type' => 1, 'data' => $url];
        }
        $scheme = $data['urlscheme'] ?? null;
        if (is_string($scheme) && preg_match('~\A(?:weixin|alipays|mqqapi)://[^\s]+\z~i', $scheme)) {
            return ['type' => 1, 'data' => $scheme];
        }
        throw new ApiException('易支付没有返回有效的二维码或支付链接。');
    }

    public function notify($params): array|bool
    {
        $secret = $this->getConfig('key');
        if (!is_string($secret) || trim($secret) === '' || !is_array($params)) {
            return false;
        }
        foreach ($params as $value) {
            if (!is_string($value) && !is_int($value)) {
                return false;
            }
        }
        if (!is_string($params['sign'] ?? null)
            || !is_string($params['out_trade_no'] ?? null) || trim($params['out_trade_no']) === ''
            || !is_string($params['trade_no'] ?? null) || trim($params['trade_no']) === '') {
            return false;
        }
        $pid = $this->getConfig('pid');
        if ((!is_string($pid) && !is_int($pid)) || trim((string) $pid) === ''
            || (string) ($params['pid'] ?? '') !== (string) $pid
            || ($params['trade_status'] ?? null) !== 'TRADE_SUCCESS'
            || ($params['sign_type'] ?? 'MD5') !== 'MD5') {
            return false;
        }

        $sign = $params['sign'];
        unset($params['sign'], $params['sign_type']);
        ksort($params);
        $str = stripslashes(urldecode(http_build_query($params))) . $secret;

        if (!hash_equals(md5($str), $sign)) {
            return false;
        }

        return EpayVerification::fromSignedNotification($this->config, $params);
    }
}