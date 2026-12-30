<?php

namespace App\Services;

use App\Exceptions\ApiException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Validate only the structures Xboard reads or appends to. Preserve client-specific
 * settings, and use the same parser when saving a template and when rendering it.
 */
final class SubscriptionTemplateParser
{
    public static function singBox(?string $content): array
    {
        try {
            $config = json_decode($content ?? '', true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ApiException('Sing-box 模板的 JSON 格式有误');
        }
        if (!is_array($config) || !self::isList($config['outbounds'] ?? null)) {
            throw new ApiException('Sing-box 模板需要 outbounds 数组');
        }
        foreach ($config['outbounds'] as &$outbound) {
            if (!is_array($outbound) || !is_string($outbound['type'] ?? null) || $outbound['type'] === '') {
                throw new ApiException('Sing-box 的每个出站都需要 type');
            }
            if (in_array($outbound['type'], ['selector', 'urltest'], true)) {
                $outbound['outbounds'] ??= [];
                if (!self::isList($outbound['outbounds'])) {
                    throw new ApiException('Sing-box 选择器的 outbounds 必须是数组');
                }
            }
        }
        unset($outbound);
        if (isset($config['route']) && !is_array($config['route'])) {
            throw new ApiException('Sing-box 模板的 route 应为对象');
        }
        foreach (['rules', 'rule_set'] as $key) {
            if (isset($config['route'][$key]) && !self::isList($config['route'][$key])) {
                throw new ApiException("Sing-box 模板的 route.{$key} 必须是数组");
            }
        }
        return $config;
    }

    public static function clash(?string $content): array
    {
        try {
            $config = Yaml::parse($content ?? '');
        } catch (ParseException $exception) {
            $line = $exception->getParsedLine();
            throw new ApiException($line > 0 ? "YAML 格式有误，请检查第 {$line} 行" : 'YAML 格式有误');
        }
        if (!is_array($config) || array_is_list($config)) {
            throw new ApiException('YAML 模板需要键值配置');
        }
        foreach (['proxies', 'proxy-groups', 'rules'] as $key) {
            $config[$key] ??= [];
            if (!self::isList($config[$key])) {
                throw new ApiException("YAML 模板的 {$key} 必须是列表");
            }
        }
        foreach ($config['proxy-groups'] as &$group) {
            if (!is_array($group)) {
                throw new ApiException('YAML 模板的代理组格式有误');
            }
            $group['proxies'] ??= [];
            if (!self::isList($group['proxies'])) {
                throw new ApiException('YAML 模板中每个代理组的 proxies 必须是列表');
            }
        }
        unset($group);
        return $config;
    }

    private static function isList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value);
    }
}
