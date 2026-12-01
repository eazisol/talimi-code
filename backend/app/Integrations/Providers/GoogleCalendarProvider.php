<?php

namespace App\Integrations\Providers;

use App\Integrations\Security\Redactor;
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

    public function functionalTests(array $values = []): array
    {
        return [[
            'id' => 'event_roundtrip', 'title' => 'Create, read, update and delete an isolated test event', 'kind' => 'server', 'writes' => true, 'proves_end_to_end' => true, 'trigger' => 'func:cal',
            'targets' => ['active'], 'limit' => ['attempts' => 4, 'minutes' => 10],
            'description' => 'Uses YOUR connected Google account (connect it in Settings first). Creates one event titled "[Talimi integration test]" tomorrow, reads it back, renames it and deletes only that event. Existing events are never read for changes or modified.',
            'inputs' => [],
        ]];
    }

    public function runFunctional(string $id, TestContext $context, array $input, \App\Models\User $admin): TestResult
    {
        if ($id !== 'event_roundtrip') {
            return parent::runFunctional($id, $context, $input, $admin);
        }
        $google = app(\App\Services\GoogleService::class);
        if (! $google->hasCalendarAccess($admin)) {
            return TestResult::make(HealthStatus::EXTERNAL_SETUP_REQUIRED, [TestResult::check('authorization', 'failed', 'Your Google account is not connected to Calendar: connect it from Settings first.')], null, null, 'No authorized account.');
        }
        $checks = [TestResult::check('authorization', 'ok', 'Your Google account has Calendar access.')];
        $marker = 'talimi-integration-test:'.bin2hex(random_bytes(8));
        $start = now()->addDay()->setTime(10, 0);
        $eventId = null;
        $t = microtime(true);
        try {
            $eventId = $google->createCalendarEvent($admin, [
                'summary' => '[Talimi integration test]', 'description' => $marker,
                'start' => ['dateTime' => $start->toRfc3339String()], 'end' => ['dateTime' => $start->copy()->addMinutes(15)->toRfc3339String()],
                'reminders' => ['useDefault' => false],
            ]);
            if ($eventId === '') {
                throw new \RuntimeException('Google returned no event id.');
            }
            $checks[] = TestResult::check('event_create', 'ok', 'An isolated test event was created.');

            $found = collect($google->listCalendarEvents($admin, $start->copy()->subHour(), $start->copy()->addHour()))->firstWhere('id', $eventId);
            $checks[] = ($found && ($found['description'] ?? '') === $marker)
                ? TestResult::check('event_read', 'ok', 'The test event was read back with its marker.')
                : TestResult::check('event_read', 'failed', 'The test event could not be read back.');

            $updated = $google->updateCalendarEvent($admin, $eventId, ['summary' => '[Talimi integration test] updated']);
            $checks[] = $updated ? TestResult::check('event_update', 'ok', 'The test event was updated.') : TestResult::check('event_update', 'failed', 'The test event could not be updated.');
        } catch (\Throwable $e) {
            $checks[] = TestResult::check('network', 'failed', Redactor::clean($e->getMessage(), $context->secretValues, 160));
        } finally {
            if ($eventId) {
                try {
                    $google->deleteCalendarEvent($admin, $eventId);
                    $checks[] = TestResult::check('event_delete', 'ok', 'Only the test event was deleted.');
                } catch (\Throwable $e) {
                    $checks[] = TestResult::check('event_delete', 'failed', 'Cleanup failed: delete the event "[Talimi integration test]" by hand.');
                }
            }
        }
        $ok = collect($checks)->every(fn ($c) => $c['status'] !== 'failed');
        if ($ok) {
            $checks[] = TestResult::check('calendar_roundtrip', 'ok', 'Create, read, update and delete of an isolated event succeeded.');
        }

        return TestResult::make($ok ? HealthStatus::CONNECTED : HealthStatus::DEGRADED, $checks, (int) round((microtime(true) - $t) * 1000), $ok ? null : ErrorCategory::UNKNOWN_ERROR, $ok ? null : 'The calendar round trip did not complete.');
    }
}
