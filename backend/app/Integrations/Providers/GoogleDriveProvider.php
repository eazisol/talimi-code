<?php

namespace App\Integrations\Providers;

use App\Integrations\Security\Redactor;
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
            array_values(array_unique(array_merge(
                FileService::lectureAudioMimes(),
                ['video/mp4', 'video/webm', 'application/ogg', 'application/pdf', 'text/plain', 'text/markdown'],
            ))),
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

    public function functionalTests(array $values = []): array
    {
        return [
            [
                'id' => 'list_files', 'title' => 'List files the authorized account can see', 'kind' => 'server', 'writes' => false, 'trigger' => 'func:drive',
                'targets' => ['active'], 'limit' => ['attempts' => 10, 'minutes' => 10],
                'description' => 'Uses YOUR connected Google account and lists up to 10 file names with their ids so you can pick a test file. Nothing is downloaded or imported.',
                'inputs' => [],
            ],
            [
                'id' => 'read_file', 'title' => 'Verify access to and read one authorized file', 'kind' => 'server', 'writes' => false, 'trigger' => 'func:drive',
                'targets' => ['active'], 'limit' => ['attempts' => 6, 'minutes' => 10],
                'description' => 'Reads the file metadata and downloads the file into a temporary location (max 5 MB), checks its size and type, then deletes the temporary copy. Nothing is saved as a lecture or study record.',
                'inputs' => [['name' => 'file_id', 'label' => 'Drive file id', 'type' => 'text', 'required' => true, 'max' => 120]],
            ],
            [
                'id' => 'import_file', 'title' => 'Test-import one authorized file (temporary, nothing is saved)', 'kind' => 'server', 'writes' => false, 'proves_end_to_end' => true, 'trigger' => 'func:drive',
                'targets' => ['active'], 'limit' => ['attempts' => 5, 'minutes' => 10],
                'description' => 'Runs the real Drive import checks (type allow-list, extension, size, download, real content type, valid audio) on a temporary copy that is deleted afterwards. No lecture, summary, course or allowance is created or used.',
                'inputs' => [['name' => 'file_id', 'label' => 'Drive file id', 'type' => 'text', 'required' => true, 'max' => 120]],
            ],
        ];
    }

    public function runFunctional(string $id, TestContext $context, array $input, \App\Models\User $admin): TestResult
    {
        $google = app(\App\Services\GoogleService::class);
        if (! in_array($id, ['list_files', 'read_file', 'import_file'], true)) {
            return parent::runFunctional($id, $context, $input, $admin);
        }
        if (! $google->hasDriveAccess($admin)) {
            return TestResult::make(HealthStatus::EXTERNAL_SETUP_REQUIRED, [TestResult::check('authorization', 'failed', 'Your Google account is not connected to Drive: connect it from the Drive page first.')], null, null, 'No authorized account.');
        }
        if ($id === 'import_file') {
            return $this->importDryRun($google, $admin, (string) $input['file_id']);
        }
        $checks = [TestResult::check('authorization', 'ok', 'Your Google account has Drive access.')];
        $t = microtime(true);
        try {
            if ($id === 'list_files') {
                $files = array_slice($google->listFiles($admin, null, null, 10), 0, 10);
                $lines = array_map(fn ($f) => ($f['name'] ?? '?').' ('.($f['id'] ?? '?').')', $files);
                $checks[] = TestResult::check('drive_list', 'ok', count($files).' file(s): '.mb_substr(implode(', ', $lines), 0, 700));

                return TestResult::make(HealthStatus::CONNECTED, $checks, (int) round((microtime(true) - $t) * 1000));
            }
            $meta = $google->getDriveFileMeta($admin, (string) $input['file_id']);
            $checks[] = TestResult::check('drive_meta', 'ok', 'File "'.mb_substr((string) $meta['name'], 0, 80).'" ('.($meta['mimeType'] ?? 'unknown type').', '.($meta['size'] ?? '?').' bytes) is accessible.');
            if (($meta['size'] ?? 0) > 5 * 1024 * 1024) {
                $checks[] = TestResult::check('drive_read', 'failed', 'The file is larger than 5 MB: choose a smaller test file.');

                return TestResult::make(HealthStatus::DEGRADED, $checks, (int) round((microtime(true) - $t) * 1000), ErrorCategory::INVALID_CONFIGURATION, 'The test file is too large.');
            }
            $tmp = tempnam(sys_get_temp_dir(), 'talimi-drive-');
            try {
                $bytes = $google->downloadDriveFile($admin, (string) $input['file_id'], $tmp);
            } finally {
                @unlink($tmp);
            }
            $checks[] = TestResult::check('drive_read', 'ok', 'The file was read ('.$bytes.' bytes) and the temporary copy was deleted. Nothing was imported.');
        } catch (\Throwable $e) {
            $checks[] = TestResult::check('drive_read', 'failed', Redactor::clean($e->getMessage(), $context->secretValues, 160));

            return TestResult::make(HealthStatus::DEGRADED, $checks, (int) round((microtime(true) - $t) * 1000), ErrorCategory::UNKNOWN_ERROR, 'The file could not be read.');
        }

        return TestResult::make(HealthStatus::CONNECTED, $checks, (int) round((microtime(true) - $t) * 1000));
    }

    /**
     * The Drive import checks of GoogleDriveController::importLocked (allow-list, extension, size, download, real content type,
     * transcribable audio), executed on a temporary copy that is deleted afterwards. No lecture, summary, quota use or course is created.
     */
    private function importDryRun(\App\Services\GoogleService $google, \App\Models\User $admin, string $fileId): TestResult
    {
        $intake = app(\App\Services\LectureIntake::class);
        $checks = [TestResult::check('authorization', 'ok', 'Your Google account has Drive access.')];
        $t = microtime(true);
        $ms = fn () => (int) round((microtime(true) - $t) * 1000);
        $destination = null;
        try {
            $meta = $google->getDriveFileMeta($admin, $fileId);
            $mime = (string) ($meta['mimeType'] ?? '');
            $allow = config('services.google.drive.import_mime_allowlist', \App\Services\FileService::lectureAudioMimes());
            if (! in_array($mime, $allow, true)) {
                $checks[] = TestResult::check('drive_import', 'failed', 'That Drive file type cannot be imported (only lecture audio/video, PDF and text files).');

                return TestResult::make(HealthStatus::DEGRADED, $checks, $ms(), ErrorCategory::INVALID_CONFIGURATION, 'The file type is not importable.');
            }
            $kind = $mime === 'application/pdf' ? 'pdf' : (in_array($mime, ['text/plain', 'text/markdown'], true) ? 'text' : 'audio');
            $extension = strtolower(pathinfo((string) $meta['name'], PATHINFO_EXTENSION));
            $allowedExt = match ($kind) {
                'pdf' => ['pdf'], 'text' => ['txt', 'md', 'markdown'], default => \App\Services\FileService::lectureAudioExtensions(),
            };
            $max = match ($kind) {
                'pdf' => 50 * 1024 * 1024, 'text' => 2 * 1024 * 1024, default => (int) config('services.google.drive.import_max_bytes', config('services.lectures.max_upload_size')),
            };
            $testCap = 25 * 1024 * 1024;
            if ($extension === '' || ! in_array($extension, $allowedExt, true)) {
                $checks[] = TestResult::check('drive_import', 'failed', 'That Drive file needs a lecture-compatible extension.');

                return TestResult::make(HealthStatus::DEGRADED, $checks, $ms(), ErrorCategory::INVALID_CONFIGURATION, 'The file extension is not importable.');
            }
            if (($meta['size'] ?? 0) > min($max, $testCap)) {
                $checks[] = TestResult::check('drive_import', 'failed', 'The file is larger than the import test allows (max '.(int) (min($max, $testCap) / 1048576).' MB): choose a smaller test file.');

                return TestResult::make(HealthStatus::DEGRADED, $checks, $ms(), ErrorCategory::INVALID_CONFIGURATION, 'The test file is too large.');
            }
            $checks[] = TestResult::check('drive_meta', 'ok', 'The file passed the import rules for its type ('.($mime ?: 'unknown').').');

            $temp = tempnam(sys_get_temp_dir(), 'talimi-drive-');
            $destination = $temp.'.'.$extension;
            @unlink($temp);
            $bytes = $google->downloadDriveFile($admin, $fileId, $destination);
            $detected = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($destination);
            if ($kind === 'pdf' && $detected !== 'application/pdf') {
                $checks[] = TestResult::check('drive_import', 'failed', 'The downloaded file is not really a PDF.');

                return TestResult::make(HealthStatus::DEGRADED, $checks, $ms(), ErrorCategory::INVALID_CONFIGURATION, 'The file content is not valid.');
            }
            if ($kind === 'text' && ! str_starts_with($detected, 'text/')) {
                $checks[] = TestResult::check('drive_import', 'failed', 'The downloaded file is not really plain text.');

                return TestResult::make(HealthStatus::DEGRADED, $checks, $ms(), ErrorCategory::INVALID_CONFIGURATION, 'The file content is not valid.');
            }
            if ($kind === 'audio') {
                $intake->assertSizeIsTranscribable($bytes);
                $intake->assertValidAudio(new \Illuminate\Http\UploadedFile($destination, (string) $meta['name'], $mime, null, true));
            }
            $checks[] = TestResult::check('drive_import', 'ok', 'The file was downloaded and passed the same content checks as a real import ('.$bytes.' bytes, detected type '.($detected ?: 'unknown').'). It was imported into a temporary location only: no lecture, summary or study record was created and the copy was deleted.');
        } catch (\Throwable $e) {
            $checks[] = TestResult::check('drive_import', 'failed', Redactor::clean($e->getMessage(), [], 160));

            return TestResult::make(HealthStatus::DEGRADED, $checks, $ms(), ErrorCategory::UNKNOWN_ERROR, 'The test import failed.');
        } finally {
            if ($destination) {
                @unlink($destination);
            }
        }

        return TestResult::make(HealthStatus::CONNECTED, $checks, $ms());
    }
}
