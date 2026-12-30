<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

class ApplyRuntimeSettings
{
    public function handle(Request $request, Closure $next)
    {
        $configured = admin_setting('app_url');
        $origin = is_string($configured) ? trim($configured) : '';
        $https = (bool) admin_setting('force_https', false) || str_starts_with(strtolower($origin), 'https://');
        // Clearing either setting must also clear the previous request's override
        // when the framework reuses the URL generator in a long-lived worker.
        URL::useOrigin($origin !== '' ? $origin : null);
        URL::forceScheme($https ? 'https' : null);

        return $next($request);
    }
}

