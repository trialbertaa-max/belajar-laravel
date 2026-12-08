<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('hyu-api', function (Request $request) {
            $limit = (int) config('hyu_api.rate_limit_per_minute', 120);
            $key   = $request->header('X-API-Key') ?: $request->bearerToken() ?: $request->ip();

            return Limit::perMinute($limit)->by((string) $key);
        });
    }
}
