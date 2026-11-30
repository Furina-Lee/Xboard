<?php

namespace App\Services;

use App\Protocols\Clash;
use App\Protocols\ClashMeta;
use App\Protocols\General;
use App\Protocols\Loon;
use App\Protocols\QuantumultX;
use App\Protocols\Shadowrocket;
use App\Protocols\Shadowsocks;
use App\Protocols\SingBox;
use App\Protocols\Stash;
use App\Protocols\Surfboard;
use App\Protocols\Surge;
use InvalidArgumentException;

class SubscriptionUserAgents
{
    public const SETTING = 'subscribe_ua_rules';

    public const TEMPLATES = [
        'clashmeta' => ClashMeta::class,
        'clash' => Clash::class,
        'general' => General::class,
        'singbox' => SingBox::class,
        'loon' => Loon::class,
        'quantumultx' => QuantumultX::class,
        'shadowrocket' => Shadowrocket::class,
        'shadowsocks' => Shadowsocks::class,
        'stash' => Stash::class,
        'surfboard' => Surfboard::class,
        'surge' => Surge::class,
    ];

    public static function rulesText(): string
    {
        $rules = admin_setting(self::SETTING, '');
        return is_string($rules) ? $rules : '';
    }

    public static function parse(string $text): array
    {
        $rules = [];
        foreach (preg_split('/\r\n|\n|\r/', $text) as $index => $line) {
            if (trim($line) === '') {
                continue;
            }

            [$keyword, $template] = array_pad(explode('=', $line, 2), 2, '');
            $keyword = strtolower(trim($keyword));
            $template = strtolower(trim($template));
            if (!preg_match('/\A[a-z0-9][a-z0-9._%()+\/ -]{0,63}\z/', $keyword)
                || !isset(self::TEMPLATES[$template]) || isset($rules[$keyword])) {
                throw new InvalidArgumentException(__('Invalid or duplicate client UA rule on line :line.', ['line' => $index + 1]));
            }
            $rules[$keyword] = self::TEMPLATES[$template];
        }
        return $rules;
    }

    public static function match(string $userAgent): ?string
    {
        try {
            $rules = self::parse(self::rulesText());
        } catch (InvalidArgumentException) {
            return null;
        }

        $matched = null;
        $length = 0;
        foreach ($rules as $keyword => $protocol) {
            $keyword = (string) $keyword;
            if (strlen($keyword) > $length && stripos($userAgent, $keyword) !== false) {
                $matched = $protocol;
                $length = strlen($keyword);
            }
        }
        return $matched;
    }
}
