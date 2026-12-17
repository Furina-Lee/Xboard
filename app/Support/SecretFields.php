<?php

namespace App\Support;

final class SecretFields
{
    // The existing server-token field requires at least sixteen characters.
    public const MASK = '****************';

    public const SETTINGS = [
        'email_password', 'telegram_bot_token', 'server_token', 'recaptcha_key',
        'recaptcha_v3_secret_key', 'turnstile_secret_key',
    ];

    public static function sensitive(string $name, array $definition = []): bool
    {
        if (($definition['sensitive'] ?? false) || ($definition['type'] ?? null) === 'password') {
            return true;
        }
        $name = strtolower(preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $name));
        if (preg_match('/(^|_)(site|public)_key$|^password_limit_/', $name)) {
            return false;
        }
        return (bool) preg_match('/secret|password|passwd|private[_-]?key|api[_-]?key|webhook[_-]?key|token|(^|[_-])(pwd|key|sk|credentials?|authorization|cookie)$/', $name);
    }

    public static function formValues(array $data, array $schema): array
    {
        foreach ($schema as $key => $field) {
            $data[$key] ??= $field['default'] ?? '';
        }
        return self::mask($data, $schema);
    }

    public static function mask(array $data, array $schema = []): array
    {
        foreach ($data as $key => $value) {
            if (self::sensitive((string) $key, (array) ($schema[$key] ?? []))) {
                if (filled($value) && !is_bool($value)) {
                    $data[$key] = self::MASK;
                }
            } elseif (is_array($value)) {
                $data[$key] = self::mask($value);
            }
        }
        return $data;
    }

    /** A form opened before switching off must never persist the placeholder. */
    public static function restore(array $input, array $saved, bool $preserve, array $schema = []): array
    {
        foreach ($input + $saved as $key => $value) {
            $old = $saved[$key] ?? null;
            if (self::sensitive((string) $key, (array) ($schema[$key] ?? []))) {
                if ($value === self::MASK || ($preserve && blank($input[$key] ?? null))) {
                    if (array_key_exists($key, $saved)) {
                        $input[$key] = $old;
                    } elseif ($value === self::MASK) {
                        $input[$key] = '';
                    }
                }
            } elseif (isset($input[$key]) && is_array($input[$key])) {
                $input[$key] = self::restore($input[$key], is_array($old) ? $old : [], $preserve);
            }
        }
        return $input;
    }
}
