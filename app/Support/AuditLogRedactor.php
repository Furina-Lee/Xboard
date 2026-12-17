<?php

namespace App\Support;

class AuditLogRedactor
{
    public const MASK = SecretFields::MASK;

    public static function isSensitiveKey(string|int $key): bool
    {
        // In audit logs UUIDs can be user or node credentials.
        return is_string($key) && (SecretFields::sensitive($key)
            || preg_match('/(^|[_-])uuid$/i', $key) || preg_match('/[a-z0-9](?:Uuid|UUID)$/', $key));
    }

    public static function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (self::isSensitiveKey($key)) {
                $data[$key] = self::maskValue($value);
            } elseif (is_array($value)) {
                $data[$key] = self::redact($value);
            }
        }
        return $data;
    }

    private static function maskValue(mixed $value): mixed
    {
        if (is_array($value)) {
            return $value === [] ? $value : self::MASK;
        }
        if ($value === null || $value === '' || is_bool($value)) {
            return $value;
        }
        return self::MASK;
    }

    public static function forDisplay(?string $json): ?string
    {
        if ($json === null || $json === '') {
            return $json;
        }
        $data = json_decode($json, true);
        return is_array($data) ? json_encode(self::redact($data), JSON_UNESCAPED_UNICODE) : null;
    }

    /**
     * 对已入库的 request_data（JSON 字符串）脱敏；无法解析或无需改动时返回 null。
     */
    public static function redactJson(?string $json): ?string
    {
        if ($json === null || $json === '') {
            return null;
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return null;
        }
        $redacted = self::redact($data);
        if ($redacted === $data) {
            return null;
        }
        return json_encode($redacted, JSON_UNESCAPED_UNICODE);
    }
}
