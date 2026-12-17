<?php

namespace App\Http\Middleware;

use App\Support\ExperimentalFeatures;
use Closure;
use Illuminate\Http\Request;

final class RequireExperimentalFeatures
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless(ExperimentalFeatures::enabled(), 404);
        return $next($request);
    }
}
