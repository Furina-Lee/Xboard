<?php

namespace App\Support;

use App\Models\Setting as SettingModel;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Contracts\Cache\Repository;

class Setting
{
    const CACHE_KEY = 'admin_settings';

    // These fields are literal text, including names such as "[2027]" or "123".
    private const TEXT_KEYS = [
        'app_name', 'app_description', 'frontend_theme', 'current_theme',
        'currency', 'currency_symbol', 'secure_path', 'frontend_admin_path', 'subscribe_path',
    ];

    private Repository $cache;
    private ?array $loadedSettings = null; // 请求内缓存
    private bool $readFromDatabase = false;

    public function __construct()
    {
        $this->cache = Cache::store('redis');
    }

    /**
     * 获取配置.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $this->load();
        return Arr::get($this->loadedSettings, strtolower($key), $default);
    }

    /**
     * 设置配置信息.
     */
    public function set(string $key, mixed $value = null): bool
    {
        SettingModel::createOrUpdate(strtolower($key), $value);
        $this->flush();
        return true;
    }

    /**
     * 保存配置到数据库.
     */
    public function save(array $settings): bool
    {
        $write = static function () use ($settings): void {
            foreach ($settings as $key => $value) {
                SettingModel::createOrUpdate(strtolower($key), $value);
            }
        };
        if (count($settings) > 1 && DB::transactionLevel() === 0) {
            DB::transaction($write);
        } else {
            $write();
        }
        $this->flush();
        return true;
    }

    /**
     * 删除配置信息
     */
    public function remove(string $key): bool
    {
        SettingModel::where('name', $key)->delete();
        $this->flush();
        return true;
    }

    /**
     * 更新单个设置项
     */
    public function update(string $key, $value): bool
    {
        return $this->set($key, $value);
    }
    
    /**
     * 批量获取配置项
     */
    public function getBatch(array $keys): array
    {
        $this->load();
        $result = [];
        
        foreach ($keys as $index => $item) {
            $isNumericIndex = is_numeric($index);
            $key = strtolower($isNumericIndex ? $item : $index);
            $default = $isNumericIndex ? config('v2board.' . $item) : (config('v2board.' . $key) ?? $item);
            
            $result[$isNumericIndex ? $item : $index] = Arr::get($this->loadedSettings, $key, $default);
        }
        
        return $result;
    }
    
    /**
     * 将所有设置转换为数组
     */
    public function toArray(): array
    {
        $this->load();
        return $this->loadedSettings;
    }

    private static function readSettings(): array
    {
        $settings = [];
        foreach (SettingModel::query()->get(['name', 'value']) as $row) {
            $key = strtolower($row->name);
            $settings[$key] = in_array($key, self::TEXT_KEYS, true)
                ? $row->getRawOriginal('value') : $row->getContentValue();
        }
        return $settings;
    }

    // Entries can predate this build or have been supplied by a third-party plugin.
    private static function validSnapshot(mixed $settings): bool
    {
        if (!is_array($settings)) {
            return false;
        }
        foreach (self::TEXT_KEYS as $key) {
            if (isset($settings[$key]) && !is_string($settings[$key])) {
                return false;
            }
        }
        return true;
    }

    private function cachedSettings(): array
    {
        if ($this->readFromDatabase) {
            return self::readSettings();
        }

        try {
            $settings = $this->cache->rememberForever(self::CACHE_KEY, static fn () => self::readSettings());
            if (self::validSnapshot($settings)) {
                return $settings;
            }
            $this->cache->forget(self::CACHE_KEY);
        } catch (\Throwable) {
            // Continue with the saved settings during a cache outage.
        }
        return self::readSettings();
    }

    private function load(): void
    {
        if ($this->loadedSettings !== null) {
            return;
        }

        try {
            $settings = $this->cachedSettings();
            foreach ($settings as $key => $value) {
                if (is_string($value) && !in_array($key, self::TEXT_KEYS, true)) {
                    $decoded = json_decode($value, true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $settings[$key] = $decoded;
                    }
                }
            }
            $this->loadedSettings = $settings;
        } catch (\Throwable) {
            // Route registration also runs during installation, before the settings table exists.
            $this->loadedSettings = [];
        }
    }

    /**
     * 清空缓存
     */
    private function flush(): void
    {
        $this->loadedSettings = null;
        // Never populate shared cache with uncommitted values or evict it before
        // other connections can see the write. A rollback drops our local copy.
        $this->readFromDatabase = true;
        DB::afterRollBack(function () {
            $this->loadedSettings = null;
        });
        DB::afterCommit(function () {
            $this->loadedSettings = null;
            $this->cache->forget(self::CACHE_KEY);
            $this->readFromDatabase = false;
        });
    }
}
