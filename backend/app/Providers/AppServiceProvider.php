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
        $this->registerRateLimiters();
    }

    /**
     * Named limiters for lecture uploads.
     *
     * The default `throttle:x,y` middleware derives its key from the user alone, so
     * every throttled route shares one counter. Uploading a large lecture is dozens of
     * chunk requests, which would otherwise exhaust the strict upload budget and get
     * the final assembly rejected. These limiters use their own keys instead.
     */
    private function registerRateLimiters(): void
    {
        RateLimiter::for('lecture-uploads', function (Request $request) {
            return Limit::perMinute(10)->by('lecture-uploads:' . ($request->user()?->id ?: $request->ip()));
        });

        RateLimiter::for('lecture-chunks', function (Request $request) {
            return Limit::perMinute(600)->by('lecture-chunks:' . ($request->user()?->id ?: $request->ip()));
        });
    }
}
