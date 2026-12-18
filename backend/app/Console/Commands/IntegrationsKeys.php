<?php

namespace App\Console\Commands;

use App\Integrations\Registry\IntegrationRegistry;
use App\Integrations\Security\SecretCipher;
use App\Models\IntegrationVersion;
use Illuminate\Console\Command;

/**
 * Server-side key management for the encrypted credential store. The keys themselves are never stored by
 * this application: `generate` prints a new key ONCE for the administrator to put in the server environment,
 * `rotate` re-encrypts every retained secret with the current key.
 */
class IntegrationsKeys extends Command
{
    protected $signature = 'integrations:keys {action : generate | status | rotate} {--id=v1 : Key id used by generate} {--force}';

    protected $description = 'Generate an integration encryption key, show key status, or re-encrypt stored secrets with the current key.';

    public function handle(SecretCipher $cipher, IntegrationRegistry $registry): int
    {
        return match ($this->argument('action')) {
            'generate' => $this->generate(),
            'status' => $this->status($cipher),
            'rotate' => $this->rotate($cipher),
            default => $this->usage(),
        };
    }

    private function usage(): int
    {
        $this->error('Use: generate, status or rotate.');

        return self::FAILURE;
    }

    private function generate(): int
    {
        $id = (string) $this->option('id');
        $this->line('Add these to the SERVER environment (not the database, not git). Keep every older key listed until `integrations:keys rotate` has run:');
        $this->newLine();
        $this->line('INTEGRATIONS_ENCRYPTION_KEYS="'.$id.':'.SecretCipher::generateKey().'"');
        $this->line('INTEGRATIONS_ENCRYPTION_CURRENT='.$id);

        return self::SUCCESS;
    }

    private function status(SecretCipher $cipher): int
    {
        $this->info('Current key id: '.($cipher->currentKeyVersion() ?? '(none: credentials cannot be stored)'));
        $this->line('Keys able to decrypt: '.implode(', ', $cipher->knownKeyVersions()));
        $counts = IntegrationVersion::whereNotNull('secrets_encrypted')->get(['encryption_key_version'])->groupBy('encryption_key_version')->map->count();
        $this->table(['Key id', 'Versions encrypted with it'], $counts->map(fn ($c, $k) => [$k ?: '?', $c])->values()->all());

        return self::SUCCESS;
    }

    private function rotate(SecretCipher $cipher): int
    {
        $current = $cipher->currentKeyVersion();
        if ($current === null) {
            $this->error('The current key is not configured.');

            return self::FAILURE;
        }
        $done = 0;
        foreach (IntegrationVersion::whereNotNull('secrets_encrypted')->where(fn ($q) => $q->where('encryption_key_version', '!=', $current)->orWhereNull('encryption_key_version'))->cursor() as $version) {
            $envelopes = json_decode($version->secrets_encrypted, true) ?: [];
            $rewritten = [];
            foreach ($envelopes as $field => $envelope) {
                $context = $version->environment.':'.$version->integration_key.':'.$field.':'.$version->version;
                $rewritten[$field] = $cipher->encrypt($cipher->decrypt($envelope, $context), $context);
            }
            $version->forceFill(['secrets_encrypted' => json_encode($rewritten), 'encryption_key_version' => $current])->save();
            $done++;
        }
        $this->info("Re-encrypted {$done} version(s) with key {$current}. Older keys can be removed from the environment once this reports 0.");

        return self::SUCCESS;
    }
}
