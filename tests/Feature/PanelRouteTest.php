<?php

namespace Tests\Feature;

use App\Http\Routes\V2\AdminRoute;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class PanelRouteTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_routes_boot_before_installation_without_php_deprecations(): void
    {
        // The release image runs Artisan before a site's .env exists.
        config(['app.key' => null]);
        $this->withoutDeprecationHandling();
        $router = new Router($this->app['events'], $this->app);
        (new AdminRoute())->map($router);
        $router->getRoutes()->refreshNameLookups();
        $this->assertNotNull($router->getRoutes()->getByName('admin-theme.index'));
    }

    public function test_admin_routes_preserve_current_and_legacy_site_paths(): void
    {
        $this->assertSame(hash('crc32b', (string) config('app.key')), Helper::adminPath());
        admin_setting(['frontend_admin_path' => 'old-panel']);
        $this->assertSame('old-panel', Helper::adminPath());
        admin_setting(['frontend_admin_path' => '20270101000000000001']);
        $this->assertSame('20270101000000000001', Helper::adminPath());
        admin_setting(['secure_path' => 'new-panel']);
        $this->assertSame('new-panel', Helper::adminPath());

        $router = new Router($this->app['events'], $this->app);
        (new AdminRoute())->map($router);
        $router->getRoutes()->refreshNameLookups();
        $this->assertSame('new-panel/admin-theme', $router->getRoutes()->getByName('admin-theme.index')->uri());
    }

    public function test_every_registered_panel_controller_action_exists_and_is_public(): void
    {
        $actions = [];
        $broken = [];
        foreach (Route::getRoutes() as $route) {
            $action = $route->getActionName();
            if (!str_starts_with($action, 'App\\Http\\Controllers\\')) {
                continue;
            }
            [$class, $method] = array_pad(explode('@', $action, 2), 2, '__invoke');
            $actions[$action] = true;
            if (!method_exists($class, $method) || !(new \ReflectionMethod($class, $method))->isPublic()) {
                $broken[] = $action;
            }
        }

        $this->assertGreaterThan(100, count($actions), 'Expected the API routes to be loaded.');
        $this->assertSame([], array_unique($broken));
    }
}
