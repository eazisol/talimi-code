<?php

namespace App\Integrations\Providers;

use App\Integrations\DTOs\ErrorCategory;
use App\Integrations\DTOs\Field;
use App\Integrations\DTOs\HealthStatus;
use App\Integrations\DTOs\TestResult;
use App\Integrations\Services\IntegrationSettingsService;
use App\Integrations\Services\TestContext;
use Illuminate\Support\Facades\DB;

/** Calendar sync settings. Credentials come from the shared google_oauth integration, never duplicated here. */
class GoogleCalendarProvider extends AbstractProvider
{
    public function key(): string
    {
        return 'google_calendar';
    }

    public function dependencies(): array
    {
        return ['google_oauth'];
    }

    public function meta(): array
    {
        return [
            'name' => 'Google Calendar',
            'description' => 'Two-way calendar sync using the shared Google OAuth client.',
            'category' => 'calendar',
            'icon' => 'calendar',
            'order' => 50,
            'features' => ['calendar_sync'],
            'criticality' => 'optional',
            'supports_enable' => false,
            'supports_test' => true,
            'documentation' => 'https://developers.google.com/calendar',
            'runtime_updates' => true,
            'external_setup' => 'Enable the Google Calendar API for the Google Cloud project and add the calendar scope to the consent screen.',
            'schema_version' => 1,
            'status' => 'supported',
        ];
    }

    public function fields(): array
    {
        return [
            new Field('calendar_sync_budget', 'Interactive sync budget (seconds)', 'number', 'How long an interactive sync may call Google before the rest goes to the queue. Keep it below the web server read timeout.', min: 3, max: 60, configPath: 'services.google.calendar_sync_budget', envVar: 'GOOGLE_CALENDAR_SYNC_BUDGET', default: 15, group: 'limits'),
        ];
    }

    public function test(TestContext $context): TestResult
    {
        if (! app(IntegrationSettingsService::class)->isConfigured('google_oauth')) {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('configuration', 'failed', 'The shared Google OAuth client is not configured.')], null, ErrorCategory::INVALID_CONFIGURATION, 'Configure Google OAuth first.');
        }
        $checks = [TestResult::check('configuration', 'ok', 'The shared Google OAuth client is configured.')];

        // Counts only: the token columns are never selected.
        $linked = DB::table('users')->whereNotNull('google_refresh_token')->where('google_scopes', 'like', '%calendar%')->count();
        $synced = DB::table('users')->whereNotNull('google_calendar_synced_at')->count();
        $checks[] = TestResult::check('resource', $linked > 0 ? 'ok' : 'warning', "{$linked} connected account(s), {$synced} synced at least once.");
        $checks[] = TestResult::check('end_to_end', 'skipped', 'A live sync needs an authorized account and runs from the Calendar page, not from here.');

        return TestResult::make($linked === 0 ? HealthStatus::EXTERNAL_SETUP_REQUIRED : HealthStatus::CONNECTED, $checks, null, null,
            $linked === 0 ? 'No account has connected Calendar yet.' : null);
    }
}
