<?php

namespace App\Utils;

use App\Services\Plugin\HookManager;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

class Helper
{
    private const SUBSCRIPTION_TOKEN_PATTERN = '/\A[a-f0-9]{32}\z/i';

    public static function adminPath(): string
    {
        // Artisan also registers routes while the image is built, before
        // installation has provided a site configuration.
        return (string) admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', hash('crc32b', (string) config('app.key')))
        );
    }

    public static function validateSubscriptionToken(mixed $token): ?string
    {
        $validator = Validator::make(['token' => $token], [
            'token' => ['bail', 'required', 'string', 'regex:' . self::SUBSCRIPTION_TOKEN_PATTERN],
        ]);

        return $validator->fails() ? null : $validator->validated()['token'];
    }

    public static function uuidToBase64($uuid, $length)
    {
        return base64_encode(substr($uuid, 0, $length));
    }

    public static function getServerKey($timestamp, $length)
    {
        return base64_encode(substr(md5($timestamp), 0, $length));
    }

    public static function guid($format = false)
    {
        if (function_exists('com_create_guid') === true) {
            return md5(trim(com_create_guid(), '{}'));
        }
        $data = openssl_random_pseudo_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40); // set version to 0100
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80); // set bits 6-7 to 10
        if ($format) {
            return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
        }
        return md5(vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4)) . '-' . time());
    }

    public static function generateOrderNo(): string
    {
        $randomChar = mt_rand(10000, 99999);
        return date('YmdHms') . substr(microtime(), 2, 6) . $randomChar;
    }

    public static function exchange($from, $to)
    {
        $result = file_get_contents('https://api.exchangerate.host/latest?symbols=' . $to . '&base=' . $from);
        $result = json_decode($result, true);
        return $result['rates'][$to];
    }

    public static function randomChar($len, $special = false)
    {
        $chars = array(
            "a", "b", "c", "d", "e", "f", "g", "h", "i", "j", "k",
            "l", "m", "n", "o", "p", "q", "r", "s", "t", "u", "v",
            "w", "x", "y", "z", "A", "B", "C", "D", "E", "F", "G",
            "H", "I", "J", "K", "L", "M", "N", "O", "P", "Q", "R",
            "S", "T", "U", "V", "W", "X", "Y", "Z", "0", "1", "2",
            "3", "4", "5", "6", "7", "8", "9"
        );

        if ($special) {
            $chars = array_merge($chars, array(
                "!", "@", "#", "$", "?", "|", "{", "/", ":", ";",
                "%", "^", "&", "*", "(", ")", "-", "_", "[", "]",
                "}", "<", ">", "~", "+", "=", ",", "."
            ));
        }

        $charsLen = count($chars) - 1;
        shuffle($chars);
        $str = '';
        for ($i = 0; $i < $len; $i++) {
            $str .= $chars[mt_rand(0, $charsLen)];
        }
        return $str;
    }

    public static function wrapIPv6($addr) {
        if (filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return "[$addr]";
        } else {
            return $addr;
        }
    }

    public static function multiPasswordVerify($algo, $salt, $password, $hash)
    {
        switch($algo) {
            case 'md5': return md5($password) === $hash;
            case 'sha256': return hash('sha256', $password) === $hash;
            case 'md5salt': return md5($password . $salt) === $hash;
            case 'sha256salt': return hash('sha256', $password . $salt) === $hash;
            default: return password_verify($password, $hash);
        }
    }

    public static function emailSuffixVerify($email, $suffixs)
    {
        $suffix = substr(strrchr($email, '@') ?: '', 1);
        if (!$suffix) {
            return false;
        }

        $normalizeDomain = static function (string $domain): string {
            $domain = trim($domain);
            $ascii = idn_to_ascii(
                $domain,
                IDNA_USE_STD3_RULES | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ | IDNA_NONTRANSITIONAL_TO_ASCII,
                INTL_IDNA_VARIANT_UTS46
            );

            return $ascii === false ? mb_strtolower($domain, 'UTF-8') : strtolower($ascii);
        };

        if (!is_array($suffixs)) {
            $suffixs = preg_split('/,/', $suffixs) ?: [];
        }

        return in_array(
            $normalizeDomain($suffix),
            array_map($normalizeDomain, $suffixs),
            true
        );
    }

    public static function trafficConvert(float $byte): string
    {
        $kb = 1024;
        $mb = 1048576;
        $gb = 1073741824;
        if ($byte >= $gb) {
            return round($byte / $gb, 2) . ' GB';
        } else if ($byte >= $mb) {
            return round($byte / $mb, 2) . ' MB';
        } else if ($byte >= $kb) {
            return round($byte / $kb, 2) . ' KB';
        } else {
            return round(max(0, $byte), 2) . ' B';
        }
    }

    public static function getSubscribeUrl(string $token, $subscribeUrl = null)
    {
        $path = route('client.subscribe', ['token' => $token], false);
        
        if (is_string($subscribeUrl) && ($subscribeUrl = trim($subscribeUrl)) !== '') {
            $finalUrl = rtrim($subscribeUrl, '/') . $path;
            return HookManager::filter('subscribe.url', $finalUrl);
        }
        
        $configured = admin_setting('subscribe_url', '');
        $entries = is_array($configured) ? $configured : preg_split('/[,，\r\n]+/u', (string) $configured);
        $subscribeUrlList = [];
        foreach ($entries ?: [] as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $subscribeUrlList[] = trim($entry);
            }
        }

        if (empty($subscribeUrlList)) {
            return HookManager::filter('subscribe.url', url($path));
        }
        
        $selectedUrl = self::replaceByPattern(Arr::random($subscribeUrlList));
        $finalUrl = rtrim($selectedUrl, '/') . $path;
        
        return HookManager::filter('subscribe.url', $finalUrl);
    }

    public static function randomPort($range): int {
        $portRange = explode('-', (string) $range, 2);
        $min = (int) $portRange[0];
        $max = (int) ($portRange[1] ?? $portRange[0]);
        if ($min > $max) {
            [$min, $max] = [$max, $min];
        }
        return random_int($min, $max);
    }

    public static function base64EncodeUrlSafe($data)
    {
        $encoded = base64_encode($data);
        return str_replace(['+', '/', '='], ['-', '_', ''], $encoded);
    }

    /**
     * 根据规则替换域名中对应的字符串
     *
     * @param string $input 用户输入的字符串
     * @return string 替换后的字符串
     */
    public static function replaceByPattern($input)
    {
        $patterns = [
            '/\[(\d+)-(\d+)\]/' => function ($matches) {
                $min = intval($matches[1]);
                $max = intval($matches[2]);
                if ($min > $max) {
                    list($min, $max) = [$max, $min];
                }
                $randomNumber = rand($min, $max);
                return $randomNumber;
            },
            '/\[uuid\]/' => function () {
                return  self::guid(true);
            }
        ];
        foreach ($patterns as $pattern => $callback) {
            $input = preg_replace_callback($pattern, $callback, $input);
        }
        return $input;
    }

    public static function getIpByDomainName($domain) {
        return gethostbynamel($domain) ?: [];
    }
    
    public static function getTlsFingerprint($utls = null)
    {

        if (is_array($utls) || is_object($utls)) {
            if (!data_get($utls, 'enabled')) {
                return null;
            }
            $fingerprint = data_get($utls, 'fingerprint', 'chrome');
            if ($fingerprint !== 'random') {
                return $fingerprint;
            }
        }

        $fingerprints = ['chrome', 'firefox', 'safari', 'ios', 'edge', 'qq'];
        return Arr::random($fingerprints);
    }

    public static function normalizeEchSettings($ech = null): ?array
    {
        if (!is_array($ech) && !is_object($ech)) {
            return null;
        }

        if (!data_get($ech, 'enabled')) {
            return null;
        }

        return array_filter([
            'enabled' => true,
            'config' => self::trimToNull(data_get($ech, 'config')),
            'query_server_name' => self::trimToNull(data_get($ech, 'query_server_name')),
            'key' => self::trimToNull(data_get($ech, 'key')),
            'key_path' => self::trimToNull(data_get($ech, 'key_path')),
            'config_path' => self::trimToNull(data_get($ech, 'config_path')),
        ], static fn($value) => $value !== null);
    }

    public static function toMihomoEchConfig(?string $config): ?string
    {
        $config = self::trimToNull($config);
        if (!$config) {
            return null;
        }

        if (str_starts_with($config, '-----BEGIN')) {
            if (preg_match('/-----BEGIN ECH CONFIGS-----\s*(.*?)\s*-----END ECH CONFIGS-----/s', $config, $matches)) {
                return preg_replace('/\s+/', '', $matches[1]);
            }
            return null;
        }

        return preg_replace('/\s+/', '', $config);
    }

    public static function trimToNull($value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);
        return $value === '' ? null : $value;
    }

    public static function encodeURIComponent($str) {
        $revert = array('%21'=>'!', '%2A'=>'*', '%27'=>"'", '%28'=>'(', '%29'=>')');
        return strtr(rawurlencode($str), $revert);
    }

    public static function buildMxUri($password, array $server): string
    {
        $settings = data_get($server, 'protocol_settings', []);
        $tlsSettings = data_get($settings, 'tls_settings', []);
        $network = data_get($settings, 'network', 'tcp');
        $networkSettings = data_get($settings, 'network_settings', []);
        $config = [
            'mode' => 'multi',
            'security' => '',
            'type' => $network,
        ];

        $serverName = trim((string) data_get($settings, 'server_name'))
            ?: trim((string) data_get($tlsSettings, 'server_name'));

        switch ((int) data_get($settings, 'tls', 0)) {
            case 1:
                $config['security'] = 'tls';
                $config['fp'] = data_get($tlsSettings, 'fingerprint', 'chrome');
                if ($serverName !== '') {
                    $config['sni'] = $serverName;
                }
                if (data_get($tlsSettings, 'allow_insecure', data_get($settings, 'allow_insecure', false))) {
                    $config['allowInsecure'] = '1';
                }
                break;
            case 2:
                $config['security'] = 'reality';
                $config['pbk'] = data_get($tlsSettings, 'public_key', '');
                $config['sid'] = data_get($tlsSettings, 'short_id', '');
                if ($serverName !== '') {
                    $config['sni'] = $serverName;
                    $config['servername'] = $serverName;
                }
                $config['spx'] = '/';
                $config['fp'] = data_get($tlsSettings, 'fingerprint', 'chrome');
                break;
        }

        switch ($network) {
            case 'ws':
                if ($path = data_get($networkSettings, 'path')) {
                    $config['path'] = $path;
                }
                if ($host = data_get($networkSettings, 'headers.Host')) {
                    $config['host'] = $host;
                }
                break;
            case 'grpc':
                if ($serviceName = data_get($networkSettings, 'serviceName')) {
                    $config['serviceName'] = $serviceName;
                }
                break;
            case 'mc1':
                $config['sni'] = $serverName ?: $server['host'];
                if (trim((string) ($networkSettings['host'] ?? '')) === '') {
                    $networkSettings['host'] = $config['sni'];
                }
                if (trim((string) ($networkSettings['path'] ?? '')) === '') {
                    $networkSettings['path'] = '/';
                }
                self::configureMc1Settings($networkSettings, $config);
                break;
            case 'mundordp':
                self::configureMundoRdpSettings($networkSettings, $config);
                break;
            case 'xhttp':
                $config['type'] = 'jatp';
                $config['endpoint_path'] = data_get($networkSettings, 'path');
                $config['endpoint'] = data_get($networkSettings, 'host', $server['host'] ?? '');
                if ($split = data_get($networkSettings, 'split')) {
                    $config['split'] = $split;
                }
                break;
        }

        return 'mx://' . rawurlencode((string) $password) . '@' . self::wrapIPv6($server['host']) . ':' . $server['port']
            . '?' . http_build_query(array_filter(
                $config,
                static fn($value) => $value !== null && $value !== ''
            ), '', '&', PHP_QUERY_RFC3986)
            . '#' . self::encodeURIComponent($server['name']) . "\r\n";
    }

    public static function withMc1Defaults(array $settings, bool $newPath = false): array
    {
        $tlsSettings = $settings['tls_settings'] ?? [];
        $networkSettings = $settings['network_settings'] ?? [];
        $sni = trim((string) ($tlsSettings['server_name'] ?? ''));
        if ($sni === '') {
            $sni = trim((string) ($settings['server_name'] ?? '')) ?: 'mx-' . bin2hex(random_bytes(6)) . '.example';
        }
        $tlsSettings['server_name'] = $sni;

        if (trim((string) ($networkSettings['host'] ?? '')) === '') {
            $networkSettings['host'] = $sni;
        }
        if (trim((string) ($networkSettings['mode'] ?? '')) === '') {
            $networkSettings['mode'] = 'auto';
        }
        if ($newPath || trim((string) ($networkSettings['path'] ?? '')) === '') {
            $networkSettings['path'] = '/' . bin2hex(random_bytes(8));
        }

        $settings['server_name'] = $sni;
        $settings['tls_settings'] = $tlsSettings;
        $settings['network_settings'] = $networkSettings;

        return $settings;
    }

    public static function configureMc1Settings(array $settings, array &$config, string $defaultHost = ''): void
    {
        $config['path'] = $settings['path'] ?? '/';
        $config['host'] = $settings['host'] ?? $defaultHost;
        $config['mode'] = $settings['mode'] ?? 'auto';
        if (isset($settings['cidrSegments'])) {
            $config['cidr'] = is_array($settings['cidrSegments'])
                ? implode(',', $settings['cidrSegments'])
                : $settings['cidrSegments'];
        }
    }

    public static function configureMundoRdpSettings(array $settings, array &$config): void
    {
        $config['username'] = isset($settings['username']) && trim((string) $settings['username']) !== ''
            ? $settings['username']
            : 'MundoUser';

        foreach (['certificateFingerprint', 'fakeTitle', 'fakeMessage'] as $field) {
            if (isset($settings[$field]) && trim((string) $settings[$field]) !== '') {
                $config[$field] = $settings[$field];
            }
        }

        foreach (['acceptProxyProtocol', 'useTLSCertificate'] as $field) {
            if (array_key_exists($field, $settings)) {
                $config[$field] = filter_var($settings[$field], FILTER_VALIDATE_BOOLEAN);
            }
        }
    }

    public static function getEmailSuffix(): array|bool
    {
        $suffix = admin_setting('email_whitelist_suffix', Dict::EMAIL_WHITELIST_SUFFIX_DEFAULT);
        if (!is_array($suffix)) {
            return preg_split('/,/', $suffix);
        }
        return $suffix;
    }
    
    /**
     * convert the transfer_enable to GB
     * @param float $transfer_enable
     * @return float
     */
    public static function transferToGB(float $transfer_enable): float
    {
        return $transfer_enable / 1073741824;
    }

    /**
     * 转义 Telegram Markdown 特殊字符
     * @param string $text
     * @return string
     */
    public static function escapeMarkdown(string $text): string
    {
        return str_replace(['_', '*', '`', '['], ['\_', '\*', '\`', '\['], $text);
    }
}
