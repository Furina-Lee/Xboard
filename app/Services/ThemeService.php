<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Illuminate\View\FileViewFinder;
use Illuminate\Http\UploadedFile;
use Exception;
use ZipArchive;

class ThemeService
{
    private const SYSTEM_THEME_DIR = 'theme/';
    private const USER_THEME_DIR = '/storage/theme/';
    private const CONFIG_FILE = 'config.json';
    private const SETTING_PREFIX = 'theme_';
    // The enhanced theme keeps its original ID so existing selections and settings survive upgrades.
    public const DEFAULT_THEME = 'Xboard';
    private const SYSTEM_THEMES = [self::DEFAULT_THEME, 'AchenBuiltin'];
    private const BUILTIN_NAMES = ['mira', 'achen'];

    public function __construct()
    {
        $this->registerThemeViewPaths();
    }

    private function isSystemTheme(string $name): bool
    {
        return in_array(strtolower($name), array_map('strtolower', self::SYSTEM_THEMES), true);
    }

    private function isReservedName(string $name): bool
    {
        // Older releases reserved v2board for writes but could still read an installed copy.
        return $this->isSystemTheme($name) || strtolower($name) === 'v2board';
    }

    public function active(): string
    {
        $selected = admin_setting('frontend_theme');
        return is_string($selected) && trim($selected) !== '' ? $selected : self::DEFAULT_THEME;
    }

    private function isDirectoryName(string $name): bool
    {
        return trim($name) !== '' && $name === basename(str_replace('\\', '/', $name))
            && !in_array($name, ['.', '..'], true);
    }

    /**
     * Register theme view paths
     */
    private function registerThemeViewPaths(): void
    {
        // This service can be resolved repeatedly in one worker. Keep the
        // system directory first without appending the same hints each time.
        $paths = array_filter([
            base_path(self::SYSTEM_THEME_DIR),
            base_path(self::USER_THEME_DIR),
        ], static fn (string $path) => File::isDirectory($path));
        $finder = View::getFinder();
        $existing = $finder instanceof FileViewFinder ? ($finder->getHints()['theme'] ?? []) : [];
        View::replaceNamespace('theme', array_values(array_unique(array_merge($paths, $existing))));
    }

    /**
     * Get theme view path
     */
    public function getThemeViewPath(string $theme): ?string
    {
        $themePath = $this->getThemePath($theme);
        if (!$themePath) {
            return null;
        }
        $file = $themePath . '/dashboard.blade.php';
        return File::isFile($file) ? $file : null;
    }

    /**
     * Get all available themes
     */
    public function getList(): array
    {
        $themes = [];

        // 获取系统主题
        $systemPath = base_path(self::SYSTEM_THEME_DIR);
        if (File::exists($systemPath)) {
            $themes = $this->getThemesFromPath($systemPath, false);
        }

        // 获取用户主题
        $userPath = base_path(self::USER_THEME_DIR);
        if (File::exists($userPath)) {
            $themes = array_merge($themes, $this->getThemesFromPath($userPath, true));
        }

        return $themes;
    }

    /**
     * Get themes from specified path
     */
    private function getThemesFromPath(string $path, bool $canDelete): array
    {
        return collect(File::directories($path))
            ->mapWithKeys(function ($dir) use ($canDelete) {
                $name = basename($dir);
                if ($canDelete && $this->isSystemTheme($name)) {
                    return [];
                }
                if (
                    !File::exists($dir . '/' . self::CONFIG_FILE) ||
                    !File::exists($dir . '/dashboard.blade.php')
                ) {
                    return [];
                }
                $config = $this->readConfigFile($name);
                if (!$config) {
                    return [];
                }

                if ($canDelete && in_array(strtolower((string) ($config['name'] ?? $name)), self::BUILTIN_NAMES, true)) {
                    $config['name'] = ($config['name'] ?? $name) . '（自定义）';
                }
                $config['can_delete'] = $canDelete && !$this->isReservedName($name) && $name !== $this->active();
                $config['is_system'] = !$canDelete;
                return [$name => $config];
            })->toArray();
    }

    /**
     * Upload new theme
     */
    public function upload(UploadedFile $file): bool
    {
        $zip = new ZipArchive;
        $tmpPath = storage_path('tmp/' . uniqid());

        try {
            if ($zip->open($file->path()) !== true) {
                throw new Exception('Invalid theme package');
            }

            try {
                $configEntry = collect(range(0, $zip->numFiles - 1))
                    ->map(fn($i) => $zip->getNameIndex($i))
                    ->first(fn($name) => is_string($name) && basename($name) === self::CONFIG_FILE
                        && $zip->locateName(substr($name, 0, -strlen(self::CONFIG_FILE)) . 'dashboard.blade.php') !== false);
                if (!$configEntry) {
                    throw new Exception('Missing theme config.json or dashboard.blade.php');
                }
                if (!$zip->extractTo($tmpPath)) {
                    throw new Exception('Failed to extract theme files');
                }
            } finally {
                $zip->close();
            }

            $sourcePath = $tmpPath . '/' . rtrim(dirname($configEntry), '.');
            $configFile = $sourcePath . '/' . self::CONFIG_FILE;

            if (!File::exists($configFile)) {
                throw new Exception('Theme config file not found');
            }

            $config = json_decode(File::get($configFile), true);
            if (empty($config['name']) || !is_string($config['name'])) {
                throw new Exception('Theme name not configured');
            }

            $name = $config['name'];
            if (!$this->isDirectoryName($name)) {
                throw new Exception('Invalid theme directory name');
            }
            $targetPath = base_path(self::USER_THEME_DIR . $name);
            // Display names were available to custom themes before the built-ins were renamed.
            // Only existing installations may use them for a version-checked upgrade.
            $existing = File::isFile($targetPath . '/' . self::CONFIG_FILE)
                && File::isFile($targetPath . '/dashboard.blade.php');
            if ($this->isReservedName($name) ||
                (!$existing && in_array(strtolower($name), self::BUILTIN_NAMES, true))) {
                throw new Exception('Cannot upload theme with same name as system theme');
            }

            if (!File::exists($sourcePath . '/dashboard.blade.php')) {
                throw new Exception('Missing required theme file: dashboard.blade.php');
            }

            $userThemePath = base_path(self::USER_THEME_DIR);
            if (!File::exists($userThemePath)) {
                File::makeDirectory($userThemePath, 0755, true);
            }

            $upgrade = File::exists($targetPath);
            if ($upgrade) {
                $oldConfigFile = $targetPath . '/config.json';
                if (!File::exists($oldConfigFile)) {
                    throw new Exception('Existing theme missing config file');
                }
                $oldConfig = json_decode(File::get($oldConfigFile), true);
                $oldVersion = $oldConfig['version'] ?? '0.0.0';
                $newVersion = $config['version'] ?? '0.0.0';
                if (!version_compare($newVersion, $oldVersion, '>')) {
                    throw new Exception('Theme exists and not a newer version');
                }
            }

            $this->replaceDirectory($sourcePath, $targetPath, function () use ($name, $upgrade, $targetPath) {
                $finish = function () use ($name, $upgrade): void {
                    $this->initConfig($name, $upgrade);
                };
                if ($name === $this->active()) {
                    $this->replaceDirectory($targetPath, public_path('theme/' . $name), $finish);
                } else {
                    $finish();
                }
            });
            cache()->forget("theme_{$name}_assets");
            return true;
        } finally {
            if (File::exists($tmpPath)) {
                File::deleteDirectory($tmpPath);
            }
        }
    }

    /** Stage next to the destination so a failed copy never replaces the working directory. */
    private function replaceDirectory(string $source, string $target, ?callable $finish = null): void
    {
        $prefix = dirname($target) . '/.xb-' . bin2hex(random_bytes(12));
        $stage = $prefix . '-stage';
        $backup = $prefix . '-previous';
        $moved = $installed = false;
        try {
            if (!File::copyDirectory($source, $stage) || !File::isFile($stage . '/dashboard.blade.php')) {
                throw new \RuntimeException('Failed to copy theme files');
            }
            if (File::isDirectory($target)) {
                if (!File::moveDirectory($target, $backup)) {
                    throw new \RuntimeException('Failed to back up the current theme');
                }
                $moved = true;
            }
            if (!File::moveDirectory($stage, $target)) {
                throw new \RuntimeException('Failed to publish theme files');
            }
            $installed = true;
            if ($finish) {
                $finish();
            }
        } catch (\Throwable $e) {
            if (($installed && !File::moveDirectory($target, $stage))
                || ($moved && !File::moveDirectory($backup, $target))) {
                Log::error('Theme rollback requires manual recovery', ['target' => $target, 'backup' => $backup]);
            }
            throw $e;
        } finally {
            if (File::isDirectory($stage)) {
                File::deleteDirectory($stage);
            }
        }
        if ($moved) {
            File::deleteDirectory($backup);
        }
    }

    public function publishAssets(string $theme, bool $refresh = false): void
    {
        // Mira and Achen ship with the application under /assets/user. They
        // have no generated files and must also work on read-only deployments.
        if ($this->isSystemTheme($theme)) {
            return;
        }
        $path = $this->getThemePath($theme);
        if (!$path) {
            throw new \RuntimeException('Theme not found');
        }
        $target = public_path('theme/' . $theme);
        if (!$refresh && File::isDirectory($target)) {
            return;
        }
        $this->replaceDirectory($path, $target);
        cache()->forget("theme_{$theme}_assets");
    }

    /**
     * Switch theme
     */
    public function switch(string|null $theme): bool
    {
        if ($theme === null) {
            return true;
        }

        $currentTheme = $this->active();

        try {
            $themePath = $this->getThemePath($theme);
            if (!$themePath) {
                throw new Exception('Theme not found');
            }

            if (!$this->getThemeViewPath($theme)) {
                throw new Exception('Theme view file not found');
            }

            $this->publishAssets($theme, true);
            admin_setting(['current_theme' => $theme, 'frontend_theme' => $theme]);
            if ($currentTheme !== $theme && !$this->isSystemTheme($currentTheme) && $this->exists($currentTheme)) {
                DB::afterCommit(fn () => $this->cleanupThemeFiles($currentTheme));
            }
            return true;

        } catch (Exception $e) {
            Log::error('Theme switch failed', ['theme' => $theme, 'error' => $e->getMessage()]);
            throw $e;
        }
    }

    /**
     * Delete theme
     */
    public function delete(string $theme): bool
    {
        try {
            if (!$this->isDirectoryName($theme) || $this->isReservedName($theme)) {
                throw new Exception('System theme cannot be deleted');
            }

            if ($theme === $this->active()) {
                throw new Exception('Current theme cannot be deleted');
            }

            $themePath = base_path(self::USER_THEME_DIR . $theme);
            if (!File::exists($themePath)) {
                throw new Exception('Theme not found');
            }

            $this->cleanupThemeFiles($theme);
            if (!File::deleteDirectory($themePath)) {
                throw new Exception('Failed to delete theme files');
            }
            admin_setting([self::SETTING_PREFIX . $theme => null]);
            return true;

        } catch (Exception $e) {
            Log::error('Theme deletion failed', ['theme' => $theme, 'error' => $e->getMessage()]);
            throw $e;
        }
    }

    /**
     * Check if theme exists
     */
    public function exists(string $theme): bool
    {
        return $this->getThemePath($theme) !== null;
    }

    /**
     * Get theme path
     */
    public function getThemePath(string $theme): ?string
    {
        if (!$this->isDirectoryName($theme)) {
            return null;
        }
        $systemPath = base_path(self::SYSTEM_THEME_DIR . $theme);
        if (File::exists($systemPath)) {
            return $systemPath;
        }

        if ($this->isSystemTheme($theme)) {
            return null;
        }

        $userPath = base_path(self::USER_THEME_DIR . $theme);
        if (File::exists($userPath)) {
            return $userPath;
        }

        return null;
    }

    /**
     * Get theme config
     */
    public function getConfig(string $theme): ?array
    {
        $config = admin_setting(self::SETTING_PREFIX . $theme);
        if ($config === null) {
            $this->initConfig($theme);
            $config = admin_setting(self::SETTING_PREFIX . $theme);
        }
        return $config;
    }

    /**
     * Update theme config
     */
    public function updateConfig(string $theme, array $config): bool
    {
        try {
            if (!$this->getThemePath($theme)) {
                throw new Exception('Theme not found');
            }

            $schema = $this->readConfigFile($theme);
            if (!$schema) {
                throw new Exception('Invalid theme config file');
            }

            $validFields = collect($schema['configs'] ?? [])->pluck('field_name')->toArray();
            $validConfig = collect($config)
                ->only($validFields)
                ->toArray();

            $currentConfig = $this->getConfig($theme) ?? [];
            $newConfig = array_merge($currentConfig, $validConfig);

            admin_setting([self::SETTING_PREFIX . $theme => $newConfig]);
            return true;

        } catch (Exception $e) {
            Log::error('Config update failed', ['theme' => $theme, 'error' => $e->getMessage()]);
            throw $e;
        }
    }

    /**
     * Read theme config file
     */
    private function readConfigFile(string $theme): ?array
    {
        $themePath = $this->getThemePath($theme);
        if (!$themePath) {
            return null;
        }

        $file = $themePath . '/' . self::CONFIG_FILE;
        $config = File::isFile($file) ? json_decode(File::get($file), true) : null;
        return is_array($config) ? $config : null;
    }

    /**
     * Clean up theme files including public directory
     */
    public function cleanupThemeFiles(string $theme): void
    {
        try {
            $publicThemePath = public_path('theme/' . $theme);
            if (File::exists($publicThemePath)) {
                File::deleteDirectory($publicThemePath);
                Log::info('Cleaned up public theme files', ['theme' => $theme, 'path' => $publicThemePath]);
            }

            $cacheKey = "theme_{$theme}_assets";
            if (cache()->has($cacheKey)) {
                cache()->forget($cacheKey);
                Log::info('Cleaned up theme cache', ['theme' => $theme, 'cache_key' => $cacheKey]);
            }

        } catch (Exception $e) {
            Log::warning('Failed to cleanup theme files', [
                'theme' => $theme,
                'error' => $e->getMessage()
            ]);
        }
    }

    /**
     * Force refresh current theme public files
     */
    public function refreshCurrentTheme(): bool
    {
        try {
            $currentTheme = $this->active();
            if (!$this->getThemeViewPath($currentTheme)) {
                throw new Exception('Current theme path not found');
            }
            $this->publishAssets($currentTheme, true);

            Log::info('Refreshed current theme files', ['theme' => $currentTheme]);
            return true;

        } catch (Exception $e) {
            Log::error('Failed to refresh current theme', [
                'theme' => $currentTheme ?? null,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Initialize theme config
     * 
     * @param string $theme 主题名称
     * @param bool $preserveExisting 是否保留现有配置（更新主题时使用）
     */
    private function initConfig(string $theme, bool $preserveExisting = false): void
    {
        $config = $this->readConfigFile($theme);
        if (!$config) {
            return;
        }

        $defaults = collect($config['configs'] ?? [])
            ->mapWithKeys(fn($col) => [$col['field_name'] => $col['default_value'] ?? ''])
            ->toArray();

        if ($preserveExisting) {
            $existingConfig = admin_setting(self::SETTING_PREFIX . $theme) ?? [];
            $mergedConfig = array_merge($defaults, $existingConfig);
            admin_setting([self::SETTING_PREFIX . $theme => $mergedConfig]);
        } else {
            admin_setting([self::SETTING_PREFIX . $theme => $defaults]);
        }
    }
}
