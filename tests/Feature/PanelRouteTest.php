<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class PanelRouteTest extends TestCase
{
    use RefreshDatabase;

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
