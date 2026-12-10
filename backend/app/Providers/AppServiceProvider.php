<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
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
        $this->configurePasswordResetUrl();
        \App\Settings\PlatformSettings::applyToConfig();
        // Long-running queue workers boot once: re-read the (cache-invalidated) settings before every job so an admin change applies
        // to the next job without a worker restart.
        \Illuminate\Support\Facades\Queue::before(function () {
            \App\Settings\PlatformSettings::flush();
            \App\Settings\PlatformSettings::applyToConfig();
        });

        // Controllers type-hint `int $id`; a value like /courses/abc would otherwise throw a
        // TypeError (HTTP 500). Constrain it at routing so it is an ordinary 404.
        Route::pattern('id', '[0-9]+');
    }

    /**
     * Point password-reset emails at the SPA instead of a named web route.
     *
     * The framework notification otherwise calls route('password.reset'), which this
     * API-only app does not define (forgot-password returned a 500). The link opens
     * the frontend /reset-password page, which posts token + email back to
     * POST /api/v1/auth/reset-password.
     */
    private function configurePasswordResetUrl(): void
    {
        ResetPassword::createUrlUsing(function ($notifiable, string $token): string {
            $base = rtrim((string) config('app.frontend_url'), '/');

            return $base.'/reset-password?'.http_build_query([
                'token' => $token,
                'email' => $notifiable->getEmailForPasswordReset(),
            ], '', '&', PHP_QUERY_RFC3986);
        });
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
        // Chat sends: 20 per minute per user. The 429 body carries a stable code; the SPA maps it to
        // its own translated text (EN/AR/HE) and shows the Retry-After seconds.
        RateLimiter::for('messages-send', function (Request $request) {
            return Limit::perMinute(20)
                ->by('messages-send:'.($request->user()?->id ?: $request->ip()))
                ->response(function (Request $request, array $headers) {
                    $seconds = (int) ($headers['Retry-After'] ?? 60);

                    return response()->json([
                        'message' => "You are sending messages too fast. Wait {$seconds} seconds and try again.",
                        'code' => 'MESSAGE_RATE_LIMITED',
                        'retry_after' => $seconds,
                    ], 429, $headers);
                });
        });

        RateLimiter::for('lecture-uploads', function (Request $request) {
            return Limit::perMinute(10)->by('lecture-uploads:'.($request->user()?->id ?: $request->ip()));
        });

        // Interactive AI calls (ask, quiz, glossary, assistant) get their own bucket: with the default
        // `throttle:10,1` the counter is shared with every other API request, so a page load alone
        // used up the budget and the first Ask AI click answered 429.
        RateLimiter::for('ai-interactive', function (Request $request) {
            return Limit::perMinute(10)->by('ai-interactive:'.($request->user()?->id ?: $request->ip()));
        });

        // --- batch5 E begin --- credential endpoints: per IP+email so one attacker cannot lock out
        // everybody behind a shared IP, plus a looser per-IP ceiling against address spraying.
        RateLimiter::for('auth-login', function (Request $request) {
            $email = mb_strtolower(trim((string) $request->input('email')));

            return [
                Limit::perMinute(10)->by('auth-login:'.$request->ip().'|'.$email),
                Limit::perMinute(40)->by('auth-login-ip:'.$request->ip()),
            ];
        });
        RateLimiter::for('auth-register', function (Request $request) {
            return Limit::perMinute(30)->by('auth-register:'.$request->ip());
        });
        RateLimiter::for('auth-forgot', function (Request $request) {
            $email = mb_strtolower(trim((string) $request->input('email')));

            return [
                Limit::perMinute(5)->by('auth-forgot:'.$request->ip().'|'.$email),
                Limit::perMinute(30)->by('auth-forgot-ip:'.$request->ip()),
            ];
        });
        RateLimiter::for('auth-reset', function (Request $request) {
            $email = mb_strtolower(trim((string) $request->input('email')));

            return [
                Limit::perMinute(10)->by('auth-reset:'.$request->ip().'|'.$email),
                Limit::perMinute(30)->by('auth-reset-ip:'.$request->ip()),
            ];
        });
        // Own buckets: bare `throttle:10,1` shares one counter with every other API call, so a
        // normal page load used up the budget before the first upload.
        RateLimiter::for('student-verification', function (Request $request) {
            return Limit::perMinute(10)->by('student-verification:'.($request->user()?->id ?: $request->ip()));
        });
        RateLimiter::for('support-reports', function (Request $request) {
            return Limit::perMinute(10)->by('support-reports:'.($request->user()?->id ?: $request->ip()));
        });
        RateLimiter::for('contact-form', function (Request $request) {
            return Limit::perMinute(5)->by('contact-form:'.$request->ip());
        });
        // Guessing the current password through an authenticated session.
        RateLimiter::for('password-change', function (Request $request) {
            return Limit::perMinute(5)->by('password-change:'.($request->user()?->id ?: $request->ip()));
        });
        // Phone verification (#63): own buckets, so ordinary API traffic neither uses them up nor is slowed by them.
        RateLimiter::for('phone-code', fn (Request $request) => Limit::perHour(6)->by('phone-code:'.($request->user()?->id ?: $request->ip())));
        RateLimiter::for('phone-confirm', fn (Request $request) => Limit::perHour(20)->by('phone-confirm:'.($request->user()?->id ?: $request->ip())));
        // Privacy data export — own bucket so ordinary API traffic cannot exhaust it.
        RateLimiter::for('data-export', function (Request $request) {
            return Limit::perHour(3)->by('data-export:'.($request->user()?->id ?: $request->ip()));
        });
        // --- batch5 E end ---

        RateLimiter::for('lecture-chunks', function (Request $request) {
            return Limit::perMinute(600)->by('lecture-chunks:'.($request->user()?->id ?: $request->ip()));
        });
    }
}
