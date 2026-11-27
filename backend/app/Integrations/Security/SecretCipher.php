<?php

namespace App\Integrations\Security;

use App\Integrations\Exceptions\IntegrationException;
use Illuminate\Encryption\Encrypter;
use Throwable;

/**
 * Authenticated encryption (AES-256-GCM through Laravel's Encrypter) for integration secrets.
 *
 *  - Uses its OWN master keys (config integrations.encryption), never APP_KEY, and they live outside the
 *    database and the Admin UI. Several keys can coexist so a key can be rotated: new secrets are written
 *    with the current key, older ones stay readable until `integrations:rotate-key` re-encrypts them.
 *  - Each envelope is "<keyVersion>:<ciphertext>". The plaintext is bound to a context string
 *    ("integration:field:version") that is checked on decrypt, so a stored ciphertext cannot be moved to
 *    another field or version.
 *  - Without a usable key every operation throws (fail secure); nothing falls back to plaintext.
 */
class SecretCipher
{
    /** @var array<string, string>|null */
    private ?array $keys = null;

    public function isAvailable(): bool
    {
        return $this->currentKeyVersion() !== null;
    }

    public function currentKeyVersion(): ?string
    {
        $keys = $this->keys();
        $current = (string) config('integrations.encryption.current', '');

        return $current !== '' && isset($keys[$current]) ? $current : null;
    }

    /** @return array<int, string> key versions that can decrypt */
    public function knownKeyVersions(): array
    {
        return array_keys($this->keys());
    }

    public function encrypt(string $plain, string $context): string
    {
        $version = $this->currentKeyVersion();
        if ($version === null) {
            throw new IntegrationException('The integration encryption key is not configured on the server, so credentials cannot be stored.', 'encryption_unavailable', 503);
        }

        $payload = json_encode(['c' => $context, 'v' => $plain], JSON_THROW_ON_ERROR);

        return $version.':'.$this->encrypter($this->keys()[$version])->encryptString($payload);
    }

    public function decrypt(string $envelope, string $context): string
    {
        [$version, $cipherText] = array_pad(explode(':', $envelope, 2), 2, null);
        $keys = $this->keys();
        if ($version === null || $cipherText === null || ! isset($keys[$version])) {
            throw new IntegrationException('A stored credential cannot be decrypted with the configured keys.', 'decrypt_failed', 500);
        }

        try {
            $decoded = json_decode($this->encrypter($keys[$version])->decryptString($cipherText), true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            // Never include the underlying message: it can describe the payload.
            throw new IntegrationException('A stored credential cannot be decrypted with the configured keys.', 'decrypt_failed', 500);
        }

        if (! is_array($decoded) || ($decoded['c'] ?? null) !== $context || ! is_string($decoded['v'] ?? null)) {
            throw new IntegrationException('A stored credential failed its integrity check.', 'decrypt_failed', 500);
        }

        return $decoded['v'];
    }

    /** The key version an envelope was written with. */
    public function envelopeKeyVersion(string $envelope): ?string
    {
        $version = explode(':', $envelope, 2)[0] ?? null;

        return $version !== '' ? $version : null;
    }

    /** Generates a new key in the exact format the environment variable expects. */
    public static function generateKey(): string
    {
        return 'base64:'.base64_encode(random_bytes(32));
    }

    private function encrypter(string $rawKey): Encrypter
    {
        return new Encrypter($rawKey, (string) config('integrations.encryption.cipher', 'aes-256-gcm'));
    }

    /** @return array<string, string> version => raw 32-byte key */
    private function keys(): array
    {
        if ($this->keys !== null) {
            return $this->keys;
        }

        $keys = [];
        foreach (array_filter(array_map('trim', explode(',', (string) config('integrations.encryption.keys', '')))) as $entry) {
            $parts = explode(':', $entry, 2);
            if (count($parts) !== 2 || $parts[0] === '') {
                continue;
            }
            $material = $parts[1];
            $raw = str_starts_with($material, 'base64:') ? base64_decode(substr($material, 7), true) : $material;
            if (is_string($raw) && strlen($raw) === 32) {
                $keys[$parts[0]] = $raw;
            }
        }

        return $this->keys = $keys;
    }

    /** Forget the parsed keys (used by tests that change the configuration). */
    public function flush(): void
    {
        $this->keys = null;
    }
}
