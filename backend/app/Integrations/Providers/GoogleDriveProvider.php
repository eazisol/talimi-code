<?php

namespace App\Integrations\Providers;

use App\Integrations\DTOs\ErrorCategory;
use App\Integrations\DTOs\Field;
use App\Integrations\DTOs\HealthStatus;
use App\Integrations\DTOs\TestResult;
use App\Integrations\Services\IntegrationSettingsService;
use App\Integrations\Services\TestContext;
use App\Services\FileService;
use Illuminate\Support\Facades\DB;

/** Drive import settings. Credentials come from the shared google_oauth integration. */
class GoogleDriveProvider extends AbstractProvider
{
    protected ?string $enabledPath = 'services.google.drive.import_enabled';

    public function key(): string
    {
        return 'google_drive';
    }

    public function dependencies(): array
    {
        return ['google_oauth'];
    }

    public function meta(): array
    {
        return [
            'name' => 'Google Drive',
            'description' => 'Browse and import lecture audio/video from a student Drive using the shared Google OAuth client.',
            'category' => 'storage',
            'icon' => 'hard-drive',
            'order' => 60,
            'features' => ['drive_browse', 'drive_import'],
            'criticality' => 'optional',
            'supports_enable' => true,
            'supports_test' => true,
            'documentation' => 'https://developers.google.com/drive',
            'runtime_updates' => true,
            'external_setup' => 'Enable the Google Drive API for the Google Cloud project and add the drive.readonly scope to the consent screen.',
            'schema_version' => 1,
            'status' => 'supported',
            'enable_label' => 'Import into lectures',
        ];
    }

    public function fields(): array
    {
        $mimes = array_map(
            fn ($m) => ['value' => $m, 'label' => $m],
            array_values(array_unique(array_merge(FileService::lectureAudioMimes(), ['video/mp4', 'video/webm', 'application/ogg']))),
        );

        return [
            new Field('import_max_bytes', 'Largest importable file (bytes)', 'number', 'Files above this size are refused.', min: 1_048_576, max: 1_073_741_824, configPath: 'services.google.drive.import_max_bytes', envVar: 'DRIVE_IMPORT_MAX_BYTES', default: 157_286_400, group: 'limits'),
            new Field('import_mime_allowlist', 'Allowed file types', 'multiselect', 'Only these MIME types may be imported.', options: $mimes, configPath: 'services.google.drive.import_mime_allowlist', envVar: 'DRIVE_IMPORT_MIME_ALLOWLIST', group: 'limits'),
        ];
    }

    public function test(TestContext $context): TestResult
    {
        if (! app(IntegrationSettingsService::class)->isConfigured('google_oauth')) {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('configuration', 'failed', 'The shared Google OAuth client is not configured.')], null, ErrorCategory::INVALID_CONFIGURATION, 'Configure Google OAuth first.');
        }
        $checks = [TestResult::check('configuration', 'ok', 'The shared Google OAuth client is configured.')];
        $linked = DB::table('users')->whereNotNull('google_refresh_token')->where('google_scopes', 'like', '%drive%')->count();
        $checks[] = TestResult::check('resource', $linked > 0 ? 'ok' : 'warning', "{$linked} connected account(s).");
        $checks[] = TestResult::check('end_to_end', 'skipped', 'A live listing needs an authorized account and runs from the Drive page.');

        return TestResult::make($linked === 0 ? HealthStatus::EXTERNAL_SETUP_REQUIRED : HealthStatus::CONNECTED, $checks, null, null, $linked === 0 ? 'No account has connected Drive yet.' : null);
    }
}
