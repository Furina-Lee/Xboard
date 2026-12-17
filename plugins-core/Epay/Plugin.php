<?php

namespace Plugin\Epay;

use App\Services\Plugin\AbstractPlugin;
use App\Contracts\PaymentInterface;
use App\Services\EpayProtocol;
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
                'description' => '填写彩虹易支付的 HTTPS 网关根地址，需支持对应版本的单笔查单。'
            ],
            'pid' => [
                'label' => '商户ID',
                'type' => 'string',
                'description' => '请填写商户ID',
                'required' => true
            ],
            'api_version' => [
                'label' => '认证版本',
                'type' => 'select',
                'default' => 'v1',
                'options' => [
                    ['value' => 'v1', 'label' => 'V1（MD5）'],
                    ['value' => 'v2', 'label' => 'V2（RSA-SHA256）'],
                ],
                'description' => '旧渠道默认使用 V1。有待支付订单时建议另建 V2 渠道。'
            ],
            'key' => [
                'label' => 'V1 通信密钥',
                'type' => 'string',
                'description' => '仅 V1 需要填写。'
            ],
            'merchant_private_key' => [
                'label' => 'V2 商户私钥',
                'type' => 'text',
                'sensitive' => true,
                'description' => '仅 V2 需要。填写商户 RSA 私钥，支持 PEM 或纯 Base64。'
            ],
            'platform_public_key' => [
                'label' => 'V2 平台公钥',
                'type' => 'text',
                'description' => '仅 V2 需要。请从易支付后台复制平台公钥，用于校验通知和接口返回。'
            ],
            'interface' => [
                'label' => '支付接口',
                'type' => 'select',
                'default' => 'submit',
                'options' => [
                    ['value' => 'submit', 'label' => '收银台（submit）'],
                    ['value' => 'mapi', 'label' => '扫码 / 跳转（mapi）'],
                ],
                'description' => 'V2 下的 mapi 使用统一下单接口 create。'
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
        $protocol = new EpayProtocol($this->config);
        $amount = (int) $order['total_amount'];
        $params = [
            'money' => $protocol->v2 ? sprintf('%d.%02d', intdiv($amount, 100), $amount % 100) : $amount / 100,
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
            if ($protocol->v2) {
                $params['method'] = 'web';
            }
        }

        $params = $protocol->sign($params);
        if ($interface === 'mapi') {
            return $this->mapi($protocol, $gateway, $params);
        }
        return [
            'type' => 1,
            'data' => $gateway . ($protocol->v2 ? '/api/pay/submit?' : '/submit.php?') . http_build_query($params)
        ];
    }

    private function mapi(EpayProtocol $protocol, string $gateway, array $params): array
    {
        try {
            $endpoint = $protocol->v2 ? '/api/pay/create' : '/mapi.php';
            $response = app(Client::class)->post($gateway . $endpoint, [
                'form_params' => $params,
                'connect_timeout' => 3,
                'timeout' => 10,
                'allow_redirects' => false,
                'http_errors' => false,
                'verify' => true,
            ]);
            $data = json_decode((string) $response->getBody(), true, 16, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        } catch (GuzzleException | \JsonException) {
            throw new ApiException('易支付下单暂时不可用，请稍后重试。');
        }
        if ($response->getStatusCode() !== 200 || !is_array($data)
            || !$protocol->successful($data)) {
            throw new ApiException('易支付下单失败，请检查支付渠道配置。');
        }

        if ($protocol->v2) {
            $data = match ($data['pay_type'] ?? null) {
                'qrcode' => ['qrcode' => $data['pay_info'] ?? null],
                'jump' => ['payurl' => $data['pay_info'] ?? null],
                'urlscheme' => ['urlscheme' => $data['pay_info'] ?? null],
                default => throw new ApiException('该网关返回的支付类型暂不支持，请改用 submit 收银台。'),
            };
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
        if (!is_array($params) || ($params['trade_status'] ?? null) !== 'TRADE_SUCCESS'
            || !is_string($params['out_trade_no'] ?? null) || trim($params['out_trade_no']) === ''
            || !is_string($params['trade_no'] ?? null) || trim($params['trade_no']) === '') {
            return false;
        }
        $pid = $this->getConfig('pid');
        if ((!is_string($pid) && !is_int($pid)) || trim((string) $pid) === ''
            || (!is_string($params['pid'] ?? null) && !is_int($params['pid'] ?? null))
            || (string) $params['pid'] !== (string) $pid) {
            return false;
        }
        try {
            $protocol = new EpayProtocol($this->config);
        } catch (ApiException) {
            return false;
        }
        foreach ($params as $value) {
            // Laravel converts empty optional fields to null. V2 excludes them.
            if (!is_string($value) && !is_int($value) && !($protocol->v2 && $value === null)) {
                return false;
            }
        }
        if (!$protocol->verify($params)) {
            return false;
        }

        return EpayVerification::fromSignedNotification($this->config, $params, $protocol);
    }
}
