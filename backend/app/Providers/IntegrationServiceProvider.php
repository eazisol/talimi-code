<?php

namespace App\Providers;

use App\Integrations\Providers\AiSettingsProvider;
use App\Integrations\Providers\AwsStorageProvider;
use App\Integrations\Providers\GeminiProvider;
use App\Integrations\Providers\GoogleCalendarProvider;
use App\Integrations\Providers\GoogleDriveProvider;
use App\Integrations\Providers\GoogleOAuthProvider;
use App\Integrations\Providers\GreenApiProvider;
use App\Integrations\Providers\OpenAiProvider;
use App\Integrations\Providers\PaymentsProvider;
use App\Integrations\Providers\ReverbProvider;
use App\Integrations\Providers\SmtpProvider;
use App\Integrations\Providers\WebXceedProvider;
use App\Integrations\Providers\StripeProvider;
use App\Integrations\Providers\ZoomProvider;
use App\Integrations\Registry\IntegrationRegistry;
use App\Integrations\Security\EndpointGuard;
use App\Integrations\Security\SecretCipher;
use App\Integrations\Services\IntegrationSettingsService;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Wires the Integration Management framework.
 *
 * REGISTERING A NEW INTEGRATION: add its provider class to PROVIDERS below (a reviewed change), then see
 * docs/integrations/ADD_NEW_INTEGRATION.md. Providers are code; there is no runtime registration.
 */
class IntegrationServiceProvider extends ServiceProvider
{
    /** @var array<int, class-string<\App\Integrations\Contracts\IntegrationProvider>> */
    public const PROVIDERS = [
        AiSettingsProvider::class,
        GeminiProvider::class,
        OpenAiProvider::class,
        GoogleOAuthProvider::class,
        GoogleCalendarProvider::class,
        GoogleDriveProvider::class,
        SmtpProvider::class,
        WebXceedProvider::class,
        ReverbProvider::class,
        GreenApiProvider::class,
        AwsStorageProvider::class,
        PaymentsProvider::class,
        ZoomProvider::class,
        StripeProvider::class,
    ];

    public function register(): void
    {
        $this->app->singleton(SecretCipher::class);
        $this->app->singleton(EndpointGuard::class);
        $this->app->singleton(IntegrationRegistry::class, function () {
            $registry = new IntegrationRegistry();
            foreach (self::PROVIDERS as $provider) {
                $registry->register(new $provider());
            }

            return $registry;
        });
        $this->app->singleton(IntegrationSettingsService::class);
    }

    public function boot(): void
    {
        // Put database-managed settings into the Laravel config before any request or job uses them.
        $this->app->booted(fn () => $this->refresh());

        // A queue worker is long-running: re-check before every job and on every loop so a rotated credential
        // is picked up without restarting the worker, and a job never runs with a stale one.
        Queue::before(fn () => $this->refresh());
        Event::listen(Looping::class, fn () => $this->refresh());
    }

    private function refresh(): void
    {
        try {
            $this->app->make(IntegrationSettingsService::class)->refresh();
        } catch (Throwable $e) {
            // Never let the settings layer take the application down: keep the server configuration.
            report($e);
        }
    }
}
