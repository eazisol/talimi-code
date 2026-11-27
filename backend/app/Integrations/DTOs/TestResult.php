<?php

namespace App\Integrations\DTOs;

/**
 * Standard outcome of a provider connection test. A check is {name, status: ok|failed|skipped|warning,
 * message (sanitized)}. Standard check names: configuration, network, authentication, permissions,
 * resource (model / bucket / instance), availability, end_to_end.
 */
final class TestResult
{
    /** @param array<int, array{name: string, status: string, message: string}> $checks */
    public function __construct(
        public readonly string $status,
        public readonly array $checks = [],
        public readonly ?int $latencyMs = null,
        public readonly ?string $errorCategory = null,
        public readonly ?string $message = null,
    ) {
    }

    public static function make(string $status, array $checks = [], ?int $latencyMs = null, ?string $category = null, ?string $message = null): self
    {
        return new self($status, $checks, $latencyMs, $category, $message);
    }

    public function isSuccess(): bool
    {
        return $this->status === HealthStatus::CONNECTED;
    }

    /** @return array{name: string, status: string, message: string} */
    public static function check(string $name, string $status, string $message = ''): array
    {
        return ['name' => $name, 'status' => $status, 'message' => $message];
    }
}
