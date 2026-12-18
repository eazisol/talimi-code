<?php

namespace App\Integrations\Security;

use App\Integrations\Exceptions\IntegrationException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * SSRF guard for everything an integration test sends over the network.
 *
 *  - The destination host must match the provider's allowlist (exact host or "*.suffix"); an admin can never
 *    supply a base URL, so a test cannot be aimed at an internal address.
 *  - https and the declared ports only. Redirects are never followed.
 *  - The host is resolved once and every resolved address must be public (no loopback, private, link-local
 *    or cloud-metadata ranges). The connection is then pinned to that address, which closes the DNS
 *    rebinding gap between "check" and "connect".
 *  - Bounded timeouts and response size.
 *
 * Infrastructure-controlled exceptions (the local Reverb server, an approved SMTP host) are declared by the
 * provider with allowPrivate and are checked against server configuration, never against admin input.
 */
class EndpointGuard
{
    /** @var array<int, string> */
    private const BLOCKED_CIDRS = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.168.0.0/16', '198.18.0.0/15', '224.0.0.0/4', '240.0.0.0/4',
        '::1/128', 'fc00::/7', 'fe80::/10', '::ffff:0:0/96',
    ];

    /** Tests replace DNS resolution with this closure (host => list of IPs). */
    public static ?\Closure $resolver = null;

    /**
     * @param  array<int, string>  $allowedHosts  exact hosts or "*.example.com"
     * @param  array<int, int>  $ports
     * @return array{host: string, port: int, ip: string}
     */
    public function assertAllowed(string $url, array $allowedHosts, array $ports = [443], bool $allowPrivate = false, bool $httpsOnly = true): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        if ($host === '' || ! in_array($scheme, $httpsOnly ? ['https'] : ['https', 'http'], true)) {
            throw new IntegrationException('The destination is not allowed.', 'ssrf_blocked', 422);
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new IntegrationException('The destination is not allowed.', 'ssrf_blocked', 422);
        }
        if (! in_array($port, $ports, true)) {
            throw new IntegrationException('The destination port is not allowed.', 'ssrf_blocked', 422);
        }
        if (! $this->hostMatches($host, $allowedHosts)) {
            throw new IntegrationException('The destination is not on the provider allowlist.', 'ssrf_blocked', 422);
        }

        $ip = $this->resolvePublicAddress($host, $allowPrivate || (bool) config('integrations.egress.allow_private_hosts'));

        return ['host' => $host, 'port' => $port, 'ip' => $ip];
    }

    /** A pending HTTP request already constrained for a test (no redirects, bounded, TLS verified, pinned). */
    public function client(string $url, array $allowedHosts, array $ports = [443], bool $allowPrivate = false): PendingRequest
    {
        $target = $this->assertAllowed($url, $allowedHosts, $ports, $allowPrivate, httpsOnly: ! $allowPrivate);

        $options = [
            'allow_redirects' => false,
            'verify' => $this->trustedRoots(),
            'curl' => [CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$target['ip']}"]],
        ];
        if ($allowPrivate) {
            $options['verify'] = (bool) filter_var(config('integrations.egress.verify_private_tls', true), FILTER_VALIDATE_BOOLEAN);
        }

        return Http::withOptions($options)
            ->timeout((int) config('integrations.egress.timeout_seconds', 10))
            ->connectTimeout(5)
            ->withHeaders(['User-Agent' => 'Talimi-Integration-Check'])
            ->withoutRedirecting();
    }

    /** TLS verification is never disabled: `true` (system roots) or the path of a configured CA bundle that exists. */
    private function trustedRoots(): bool|string
    {
        $bundle = trim((string) config('integrations.egress.ca_bundle', ''));

        return $bundle !== '' && is_file($bundle) && is_readable($bundle) ? $bundle : true;
    }

    public function hostMatches(string $host, array $allowedHosts): bool
    {
        foreach ($allowedHosts as $allowed) {
            $allowed = strtolower($allowed);
            if ($allowed === $host) {
                return true;
            }
            if (str_starts_with($allowed, '*.') && str_ends_with($host, substr($allowed, 1)) && $host !== substr($allowed, 2)) {
                return true;
            }
        }

        return false;
    }

    public function isPublicAddress(string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        foreach (self::BLOCKED_CIDRS as $cidr) {
            if ($this->inCidr($ip, $cidr)) {
                return false;
            }
        }

        return true;
    }

    private function resolvePublicAddress(string $host, bool $allowPrivate): string
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $addresses = [$host];
        } elseif (self::$resolver !== null) {
            $addresses = (self::$resolver)($host);
        } else {
            $records = @dns_get_record($host, DNS_A + DNS_AAAA) ?: [];
            $addresses = array_values(array_filter(array_map(
                fn ($r) => $r['ip'] ?? $r['ipv6'] ?? null,
                $records,
            )));
            if ($addresses === []) {
                $fallback = gethostbyname($host);
                if ($fallback !== $host) {
                    $addresses = [$fallback];
                }
            }
        }

        if ($addresses === []) {
            throw new IntegrationException('The destination could not be resolved.', 'network_error', 422);
        }

        foreach ($addresses as $address) {
            if (! $allowPrivate && ! $this->isPublicAddress($address)) {
                throw new IntegrationException('The destination resolves to a private address and is blocked.', 'ssrf_blocked', 422);
            }
        }

        return $addresses[0];
    }

    private function inCidr(string $ip, string $cidr): bool
    {
        [$subnet, $bits] = explode('/', $cidr);
        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) {
            return false;
        }
        $remainder = $bits % 8;
        if ($remainder === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (ord($ipBin[$bytes]) & $mask) === (ord($subnetBin[$bytes]) & $mask);
    }
}
