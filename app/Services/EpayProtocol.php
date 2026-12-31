<?php

namespace App\Services;

use App\Exceptions\ApiException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use OpenSSLAsymmetricKey;

/** Per-request credentials. Never store this object on a queued verification. */
final readonly class EpayProtocol
{
    private const CLOCK_SKEW = 300;
    private const ENCRYPTED = 'encrypted:';

    public bool $v2;
    private ?string $key;
    private ?OpenSSLAsymmetricKey $merchant;
    private ?OpenSSLAsymmetricKey $platform;

    public function __construct(#[\SensitiveParameter] array $config)
    {
        $version = $config['api_version'] ?? 'v1';
        $this->v2 = match (is_string($version) ? strtolower(trim($version)) : $version) {
            'v1', '1', 1, '' => false,
            'v2', '2', 2 => true,
            default => throw new ApiException('易支付认证版本应为 V1 或 V2。'),
        };
        if (!$this->v2) {
            if (!is_string($config['key'] ?? null) || trim($config['key']) === '') {
                throw new ApiException('请填写易支付 V1 通信密钥。');
            }
            $this->key = $config['key'];
            $this->merchant = null;
            $this->platform = null;
            return;
        }

        if (!extension_loaded('openssl')) {
            throw new ApiException('易支付 V2 需要 PHP OpenSSL 扩展。');
        }
        $private = $config['merchant_private_key'] ?? null;
        if (is_string($private) && str_starts_with($private, self::ENCRYPTED)) {
            try {
                $private = Crypt::decryptString(substr($private, strlen(self::ENCRYPTED)));
            } catch (DecryptException) {
                throw new ApiException('无法读取 V2 商户私钥，请核对面板 APP_KEY 或重新填写私钥。');
            }
        }
        $this->key = null;
        $this->merchant = self::rsaKey($private, true);
        $this->platform = self::rsaKey($config['platform_public_key'] ?? null, false);
    }

    public static function forStorage(#[\SensitiveParameter] array $config, #[\SensitiveParameter] array $saved): array
    {
        $pid = $config['pid'] ?? null;
        if ((!is_string($pid) && !is_int($pid)) || trim((string) $pid) === '') {
            throw new ApiException('请填写易支付商户 ID。');
        }
        $config['pid'] = trim((string) $pid);
        $config['url'] = EpayVerification::gateway($config['url'] ?? null);
        $private = $config['merchant_private_key'] ?? '';
        if ($private === '' && ($saved['merchant_private_key'] ?? '') !== ''
            && (string) ($saved['pid'] ?? '') === $config['pid']
            && EpayVerification::gateway($saved['url'] ?? null) === $config['url']) {
            $config['merchant_private_key'] = $saved['merchant_private_key'];
        } elseif (!is_string($private) || str_starts_with($private, self::ENCRYPTED)) {
            throw new ApiException('请填写有效的 V2 商户 RSA 私钥。');
        }

        $protocol = new self($config);
        $config['api_version'] = $protocol->v2 ? 'v2' : 'v1';
        if ($protocol->v2) {
            unset($config['key']);
            if (!str_starts_with($config['merchant_private_key'], self::ENCRYPTED)) {
                $config['merchant_private_key'] = self::ENCRYPTED . Crypt::encryptString($config['merchant_private_key']);
            }
        } else {
            unset($config['merchant_private_key'], $config['platform_public_key']);
        }
        return $config;
    }

    private static function rsaKey(#[\SensitiveParameter] mixed $value, bool $private): OpenSSLAsymmetricKey
    {
        // Rebuild PEM locally. Never pass a user-supplied path or URI to OpenSSL.
        $labels = $private ? ['PRIVATE KEY', 'RSA PRIVATE KEY'] : ['PUBLIC KEY', 'RSA PUBLIC KEY'];
        $value = is_string($value) ? trim(str_replace('\n', "\n", $value)) : '';
        if (preg_match('~\A-----BEGIN ([A-Z ]+)-----(.+)-----END \1-----\z~s', $value, $m)) {
            $labels = array_intersect($labels, [$m[1]]);
            $value = $m[2];
        }
        $der = base64_decode(preg_replace('/\s+/', '', $value), true);
        if ($der !== false && $der !== '') {
            foreach ($labels as $label) {
                $pem = "-----BEGIN $label-----\n" . chunk_split(base64_encode($der), 64, "\n")
                    . "-----END $label-----\n";
                $key = $private ? @openssl_pkey_get_private($pem) : @openssl_pkey_get_public($pem);
                if ($key && (openssl_pkey_get_details($key)['type'] ?? null) === OPENSSL_KEYTYPE_RSA) {
                    return $key;
                }
            }
        }
        throw new ApiException($private ? '请填写有效的 V2 商户 RSA 私钥。' : '请填写有效的 V2 平台 RSA 公钥。');
    }

    public function sign(array $fields): array
    {
        unset($fields['sign'], $fields['sign_type']);
        if ($this->v2) {
            $fields['timestamp'] = (string) time();
            if (!openssl_sign(self::canonical($fields), $signature, $this->merchant, OPENSSL_ALGO_SHA256)) {
                throw new ApiException('易支付 V2 签名失败，请检查商户私钥。');
            }
            $fields['sign'] = base64_encode($signature);
            $fields['sign_type'] = 'RSA';
        } else {
            $fields['sign'] = $this->md5Signature($fields);
            $fields['sign_type'] = 'MD5';
        }
        return $fields;
    }

    public function verify(array $fields): bool
    {
        $sign = $fields['sign'] ?? null;
        $type = $fields['sign_type'] ?? null;
        unset($fields['sign'], $fields['sign_type']);
        if (!is_string($sign) || $sign === '') {
            return false;
        }
        if (!$this->v2) {
            return ($type ?? 'MD5') === 'MD5' && hash_equals($this->md5Signature($fields), $sign);
        }

        $time = $fields['timestamp'] ?? null;
        if ($type !== 'RSA' || (!is_string($time) && !is_int($time))
            || !preg_match('/\A[0-9]{10}\z/', (string) $time)
            || abs(time() - (int) $time) > self::CLOCK_SKEW) {
            return false;
        }
        $signature = base64_decode($sign, true);
        return $signature !== false && openssl_verify(
            self::canonical($fields), $signature, $this->platform, OPENSSL_ALGO_SHA256
        ) === 1;
    }

    public function successful(array $reply): bool
    {
        return $this->v2
            ? in_array($reply['code'] ?? null, [0, '0'], true) && $this->verify($reply)
            : in_array($reply['code'] ?? null, [1, '1'], true);
    }

    private static function canonical(array $fields): string
    {
        ksort($fields, SORT_STRING);
        $pairs = [];
        foreach ($fields as $name => $value) {
            // V2 signs raw values, including numeric zero (the success code).
            if ($value !== '' && $value !== null && !is_array($value)) {
                $pairs[] = $name . '=' . $value;
            }
        }
        return implode('&', $pairs);
    }

    private function md5Signature(array $fields): string
    {
        ksort($fields);
        return md5(stripslashes(urldecode(http_build_query($fields))) . $this->key);
    }
}
