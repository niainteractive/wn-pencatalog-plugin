<?php namespace Niainteractive\PenCatalog\Classes\Middleware;

use Closure;
use Illuminate\Support\Facades\RateLimiter;

class CatalogThrottle
{
    public function handle($request, Closure $next)
    {
        if (!$request->is('pens', 'pens/*', 'pens3', 'pens3/*')) {
            return $next($request);
        }

        $key = 'pencatalog:browse:' . hash('sha256', $request->ip());

        $maxAttempts = 20;
        $decaySeconds = 60;

        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            return response('Too Many Requests', 429)
                ->header('Retry-After', RateLimiter::availableIn($key))
                ->header('Cache-Control', 'no-store');
        }

        RateLimiter::hit($key, $decaySeconds);

        return $next($request);
    }
}