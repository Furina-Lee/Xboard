<?php

namespace App\Services\Plugin;

use App\Models\Plugin;
use App\Support\ModelWrite;
use App\Support\SecretFields;
use App\Utils\Helper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class PluginConfigService
{
    /** Metadata keys accepted for plugin-provided admin actions. */
    private const ACTION_KEYS = ['actions', 'buttons', 'custom_actions', 'custom_buttons', 'admin_actions', 'admin_buttons'];

    protected $pluginManager;

    public function __construct()
    {
        $this->pluginManager = app(PluginManager::class);
    }

    /**
     * 获取插件配置
     *
     * @param string $pluginCode
     * @return array
     */
    public function getConfig(string $pluginCode): array
    {
        $defaultConfig = $this->getDefaultConfig($pluginCode);
        if (empty($defaultConfig)) {
            return [];
        }
        $dbConfig = SecretFields::formValues($this->getDbConfig($pluginCode), $defaultConfig);
        $result = [];
        foreach ($defaultConfig as $key => $item) {
            if (!is_array($item) || $this->isActionField($item)) {
                continue;
            }
            $result[$key] = [
                'type' => $item['type'],
                'label' => $item['label'] ?? '',
                'placeholder' => $item['placeholder'] ?? '',
                'description' => $item['description'] ?? '',
                'value' => $dbConfig[$key] ?? $item['default'],
                'options' => $item['options'] ?? []
            ];
        }

        return $result;
    }

    /**
     * Return plugin-declared admin actions without mixing them into saved values.
     * The metadata is deliberately reduced to same-origin relative targets so a
     * plugin cannot make the new panel open an arbitrary external URL.
     *
     * @return list<array{id:string,label:string,description:string,target:string,method:string,kind:string,payload:array,confirm:string}>
     */
    public function getActions(string $pluginCode): array
    {
        $configFile = $this->pluginManager->getPluginPath($pluginCode) . '/config.json';
        if (!File::exists($configFile)) {
            return [];
        }
        $config = json_decode(File::get($configFile), true);
        if (!is_array($config)) {
            return [];
        }

        $entries = [];
        foreach (self::ACTION_KEYS as $key) {
            if (array_key_exists($key, $config)) {
                $entries = array_merge($entries, $this->actionEntries($config[$key]));
            }
        }
        foreach (($config['config'] ?? []) as $key => $field) {
            if (!is_array($field)) {
                continue;
            }
            foreach (self::ACTION_KEYS as $actionKey) {
                if (array_key_exists($actionKey, $field)) {
                    $entries = array_merge($entries, $this->actionEntries($field[$actionKey], (string) $key));
                }
            }
            if ($this->isActionField($field)) {
                $entries[] = $field + ['id' => (string) $key];
            }
        }

        $actions = [];
        foreach ($entries as $entry) {
            $action = $this->normalizeAction($entry, count($actions));
            if ($action !== null) {
                $actions[] = $action;
            }
        }
        return $actions;
    }

    /**
     * Discover the conventional browser-side admin entry used by plugins that
     * add their own management button to the plugin card. The frontend loads
     * this only for installed and enabled plugins.
     *
     * @return array{script:string,style:?string,script_id:string,api_base:string}|null
     */
    public function getAdminAssets(string $pluginCode): ?array
    {
        $pluginPath = $this->pluginManager->getPluginPath($pluginCode);
        $scriptFile = $pluginPath . '/resources/assets/admin.js';
        if (!File::isFile($scriptFile)) {
            return null;
        }

        $securePath = trim(Helper::adminPath(), '/');
        $secureSegments = implode('/', array_map('rawurlencode', explode('/', $securePath)));
        $assetBase = '/' . $secureSegments . '/plugin-assets/' . rawurlencode($pluginCode);
        $styleFile = $pluginPath . '/resources/assets/admin.css';
        $source = File::get($scriptFile);
        $scriptId = 'xboard-plugin-' . $pluginCode . '-admin-script';
        if (preg_match('/document\s*\.\s*getElementById\s*\(\s*[\'\"]([^\'\"]+)[\'\"]\s*\)/', $source, $matches)) {
            $scriptId = $matches[1];
        }

        return [
            'script' => $assetBase . '/admin.js',
            'style' => File::isFile($styleFile) ? $assetBase . '/admin.css' : null,
            'script_id' => $scriptId,
            'api_base' => '/api/v2/' . $secureSegments . '/plugin/' . rawurlencode($pluginCode),
        ];
    }

    /**
     * 更新插件配置
     *
     * @param string $pluginCode
     * @param array $config
     * @return bool
     */
    public function updateConfig(string $pluginCode, array $config): bool
    {
        $defaultConfig = $this->getDefaultConfig($pluginCode);
        if (empty($defaultConfig)) {
            throw new \Exception('插件配置结构不存在');
        }
        $fields = array_filter($defaultConfig, fn ($field) => is_array($field) && !$this->isActionField($field));
        $input = array_intersect_key($config, $fields);
        if (!$input) {
            throw new \Exception('没有可保存的插件配置项，请刷新后重试');
        }
        DB::transaction(static function () use ($pluginCode, $input, $fields) {
            $plugin = Plugin::where('code', $pluginCode)->lockForUpdate()->first();
            if (!$plugin) {
                throw new \Exception('插件尚未安装或已卸载');
            }
            $saved = $plugin->config ? json_decode($plugin->config, true, flags: JSON_THROW_ON_ERROR) : [];
            if (!is_array($saved)) {
                throw new \Exception('原插件配置格式错误');
            }
            $saved = array_intersect_key($saved, $fields);
            $values = SecretFields::restore($input, $saved, true, $fields) + $saved;
            $plugin->config = json_encode($values, JSON_THROW_ON_ERROR);
            ModelWrite::save($plugin, '保存插件配置失败');
        });

        return true;
    }

    /**
     * 获取插件默认配置
     *
     * @param string $pluginCode
     * @return array
     */
    protected function getDefaultConfig(string $pluginCode): array
    {
        $configFile = $this->pluginManager->getPluginPath($pluginCode) . '/config.json';
        if (!File::exists($configFile)) {
            return [];
        }

        $config = json_decode(File::get($configFile), true);
        return $config['config'] ?? [];
    }

    private function isActionField(array $field): bool
    {
        return in_array(strtolower((string) ($field['type'] ?? '')), ['button', 'action', 'actions'], true);
    }

    /** @return list<array> */
    private function actionEntries(mixed $value, ?string $fallbackId = null): array
    {
        if (is_string($value)) {
            return [['id' => $fallbackId, 'label' => $value, 'target' => $value]];
        }
        if (!is_array($value)) {
            return [];
        }
        $hasActionShape = array_intersect(
            ['label', 'title', 'name', 'target', 'endpoint', 'path', 'route', 'url', 'href', 'method', 'action'],
            array_keys($value)
        );
        if ($hasActionShape) {
            return [$value + ['id' => $fallbackId]];
        }
        $entries = [];
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $entries[] = $item + ['id' => (string) $key];
            } elseif (is_string($item)) {
                $entries[] = ['id' => (string) $key, 'label' => (string) $key, 'target' => $item];
            }
        }
        return $entries;
    }

    private function normalizeAction(array $entry, int $index): ?array
    {
        $target = null;
        $kind = 'request';
        foreach (['endpoint', 'path', 'api', 'action', 'target'] as $key) {
            if (isset($entry[$key]) && is_string($entry[$key]) && trim($entry[$key]) !== '') {
                $target = trim($entry[$key]);
                break;
            }
        }
        if ($target === null) {
            foreach (['href', 'url', 'route', 'link'] as $key) {
                if (isset($entry[$key]) && is_string($entry[$key]) && trim($entry[$key]) !== '') {
                    $target = trim($entry[$key]);
                    $kind = 'link';
                    break;
                }
            }
        }
        if ($target === null || preg_match('#^(?:[a-z][a-z0-9+.-]*:|//)#i', $target)) {
            return null;
        }
        $target = '/' . ltrim($target, '/');
        $method = strtoupper((string) ($entry['method'] ?? ($kind === 'link' ? 'GET' : 'POST')));
        if (!in_array($method, ['GET', 'POST'], true)) {
            $method = 'POST';
        }
        $payload = $entry['payload'] ?? $entry['body'] ?? $entry['data'] ?? $entry['params'] ?? [];
        if (!is_array($payload)) {
            $payload = [];
        }
        $label = $entry['label'] ?? $entry['title'] ?? $entry['name'] ?? ('插件操作 ' . ($index + 1));
        $confirm = $entry['confirm'] ?? $entry['confirmation'] ?? '';
        return [
            'id' => (string) ($entry['id'] ?? $entry['code'] ?? 'action-' . ($index + 1)),
            'label' => mb_substr(trim((string) $label), 0, 80),
            'description' => mb_substr(trim((string) ($entry['description'] ?? '')), 0, 160),
            'target' => $target,
            'method' => $method,
            'kind' => $kind,
            'payload' => $payload,
            'confirm' => mb_substr(trim((string) $confirm), 0, 200),
        ];
    }

    /**
     * 获取数据库中的配置
     *
     * @param string $pluginCode
     * @return array
     */
    public function getDbConfig(string $pluginCode): array
    {
        $plugin = Plugin::query()
            ->where('code', $pluginCode)
            ->first();

        if (!$plugin || empty($plugin->config)) {
            return [];
        }

        return json_decode($plugin->config, true);
    }
}
