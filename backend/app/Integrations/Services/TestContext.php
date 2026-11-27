<?php

namespace App\Integrations\Services;

use App\Integrations\Security\EndpointGuard;

/**
 * Everything a provider test may use: the CANDIDATE values (secrets decrypted in memory only), the version
 * under test, and the network guard. A test must use these values, never the live configuration, so a
 * candidate can be verified while the current integration keeps working.
 */
final class TestContext
{
    /**
     * @param  array<string, mixed>  $values  field => value (secrets included)
     * @param  array<int, string>  $secretValues  every secret value, so errors can be scrubbed
     */
    public function __construct(
        public readonly array $values,
        public readonly array $secretValues,
        public readonly EndpointGuard $guard,
        public readonly ?int $configVersion = null,
        public readonly ?string $recipient = null,
    ) {
    }

    public function value(string $field, mixed $default = null): mixed
    {
        $value = $this->values[$field] ?? null;

        return $value === null || $value === '' ? $default : $value;
    }
}
