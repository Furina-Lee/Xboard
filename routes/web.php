<?php

use App\Services\ThemeService;
use App\Services\UpdateService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\File;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/


Route::get('/', function (Request $request) {
    if (admin_setting('app_url') && admin_setting('safe_mode_enable', 0)) {
        $requestHost = $request->getHost();
        $configHost = parse_url(admin_setting('app_url'), PHP_URL_HOST);
        
        if ($requestHost !== $configHost) {
            abort(403);
        }
    }

    $theme = admin_setting('frontend_theme', ThemeService::DEFAULT_THEME);
    $themeService = new ThemeService();

    try {
        if (!$themeService->getThemeViewPath($theme)) {
            Log::warning('Theme unavailable, using built-in theme for this request', ['theme' => $theme]);
            $theme = ThemeService::DEFAULT_THEME;
        }

        if (!$themeService->getThemeViewPath($theme)) {
            throw new Exception('主题视图文件不存在');
        }

        $publicThemePath = public_path('theme/' . $theme);
        if (!File::exists($publicThemePath)) {
            $themePath = $themeService->getThemePath($theme);
            if (!$themePath || !File::copyDirectory($themePath, $publicThemePath)) {
                throw new Exception('主题初始化失败');
            }
            Log::info('Theme initialized in public directory', ['theme' => $theme]);
        }

        $renderParams = [
            'title' => admin_setting('app_name', 'Xboard'),
            'theme' => $theme,
            'version' => app(UpdateService::class)->getCurrentVersion(),
            'description' => admin_setting('app_description', 'Xboard is best'),
            'logo' => admin_setting('logo'),
            'theme_config' => $themeService->getConfig($theme)
        ];
        return view('theme::' . $theme . '.dashboard', $renderParams);
    } catch (Exception $e) {
        Log::error('Theme rendering failed', [
            'theme' => $theme,
            'error' => $e->getMessage()
        ]);
        abort(500, '主题加载失败');
    }
});

$adminPath = admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));
$renderAdmin = function (Request $request) use ($adminPath) {
    $next = $request->routeIs('admin.next') || !$request->boolean('legacy');
    $settings = [
        'title' => admin_setting('app_name', 'XBoard'),
        'version' => app(UpdateService::class)->getCurrentVersion(),
        'logo' => admin_setting('logo'),
        'secure_path' => $adminPath,
    ];
    if (!$next) {
        $settings += [
            'theme_sidebar' => admin_setting('frontend_theme_sidebar', 'light'),
            'theme_header' => admin_setting('frontend_theme_header', 'dark'),
            'theme_color' => admin_setting('frontend_theme_color', 'default'),
            'background_url' => admin_setting('frontend_background_url'),
        ];
    }
    return response()->view($next ? 'admin-next' : 'admin', $settings)
        ->header('Cache-Control', 'private, no-store');
};

Route::get('/' . $adminPath, $renderAdmin)->name('admin.entry');
Route::get('/' . $adminPath . '/next', $renderAdmin)->name('admin.next');

// Browser-side plugin admin panels cannot attach the Sanctum bearer header to
// a script tag. The secure-path asset route therefore serves only the two
// fixed UI files after checking that the plugin is enabled.
Route::get('/' . $adminPath . '/plugin-assets/{code}/{asset}', [\App\Http\Controllers\V2\Admin\PluginController::class, 'asset'])
    ->where('code', '[A-Za-z0-9_-]+')
    ->where('asset', 'admin\\.(?:js|css)');

Route::get('/' . (admin_setting('subscribe_path', 's')) . '/{token}', [\App\Http\Controllers\V1\Client\ClientController::class, 'subscribe'])
    ->middleware('client')
    ->name('client.subscribe');
