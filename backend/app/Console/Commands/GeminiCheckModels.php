<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Read-only check of the configured Gemini model ids.
 *
 * Without --live it only prints what is configured (safe anywhere, no network).
 * With --live it calls Google's models list (GET, no generation, no billing) to
 * confirm each id exists for the configured key. It refuses to run when no key is set.
 * The key is sent as a header and is never printed.
 */
class GeminiCheckModels extends Command
{
    protected $signature = 'gemini:check-models {--live : Call the provider models-list endpoint to confirm the ids exist}';

    protected $description = 'List configured Gemini model ids; with --live confirm they exist (read-only, needs GEMINI_API_KEY)';

    public function handle(): int
    {
        $groups = [
            'summary' => $this->ids(config('services.gemini.summary_model'), config('services.gemini.summary_fallback_models')),
            'transcribe' => $this->ids(config('services.gemini.transcribe_model'), config('services.gemini.transcribe_fallback_models')),
        ];

        foreach ($groups as $label => $ids) {
            $this->line(sprintf('%s: %s', $label, implode(', ', $ids) ?: '(none configured)'));
        }

        $this->line('transcribe general-model fallback: '.(config('services.gemini.transcribe_allow_general_fallback') ? 'ON (billed per token)' : 'OFF'));

        if (! $this->option('live')) {
            $this->info('Offline listing only. Re-run with --live on an approved host to confirm the ids with Google.');

            return self::SUCCESS;
        }

        $key = trim((string) config('services.gemini.api_key'));

        if ($key === '') {
            $this->error('GEMINI_API_KEY is not set; refusing to call the provider.');

            return self::FAILURE;
        }

        $available = $this->listAvailable($key);

        if ($available === null) {
            $this->error('Could not read the models list from the provider (request failed).');

            return self::FAILURE;
        }

        $missing = 0;

        foreach ($groups as $label => $ids) {
            foreach ($ids as $id) {
                if (in_array($id, $available, true)) {
                    $this->line("OK       [{$label}] {$id}");
                } elseif ($label === 'transcribe' && str_contains($id, 'transcribe')) {
                    // Dedicated transcription models use another API and may not appear in this list.
                    $this->warn("UNLISTED [{$label}] {$id} (not in models list; confirm in AI Studio)");
                } else {
                    $missing++;
                    $this->error("MISSING  [{$label}] {$id}");
                }
            }
        }

        return $missing === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return array<int, string> */
    private function ids(mixed $primary, mixed $fallbacks): array
    {
        $list = array_merge([$primary], is_string($fallbacks) ? explode(',', $fallbacks) : (array) $fallbacks);

        return array_values(array_unique(array_filter(array_map(fn ($m) => trim((string) $m), $list), fn ($m) => $m !== '')));
    }

    /** @return array<int, string>|null */
    private function listAvailable(string $key): ?array
    {
        $base = rtrim((string) config('services.gemini.base_url', 'https://generativelanguage.googleapis.com'), '/');
        $names = [];
        $pageToken = null;

        for ($page = 0; $page < 20; $page++) {
            try {
                $response = Http::timeout(30)
                    ->withHeaders(['x-goog-api-key' => $key])
                    ->get($base.'/v1beta/models', array_filter(['pageSize' => 1000, 'pageToken' => $pageToken]));
            } catch (\Throwable) {
                return null;
            }

            if ($response->failed()) {
                return null;
            }

            foreach ((array) $response->json('models', []) as $model) {
                if (is_string($model['name'] ?? null)) {
                    $names[] = preg_replace('#^models/#', '', $model['name']);
                }
            }

            $pageToken = $response->json('nextPageToken');

            if (! is_string($pageToken) || $pageToken === '') {
                break;
            }
        }

        return $names;
    }
}
