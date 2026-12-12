<?php

namespace App\Services;

use Symfony\Component\HttpFoundation\IpUtils;
use UnexpectedValueException;

class DahuaNetworkPolicy
{
    public function __construct(private readonly OutboundAddress $dns) {}

    /** @return array{allowed: list<string>, denied: list<string>, ports: list<int>} */
    public function settings(): array
    {
        $allowed = $this->networks('allowed_networks');
        $denied = $this->networks('denied_networks');
        $ports = [];
        foreach ($this->entries('allowed_ports') as $value) {
            if (preg_match('/\A[1-9][0-9]{0,4}\z/', $value) !== 1 || (int) $value > 65535) {
                throw new UnexpectedValueException('dahua_invalid_allowed_ports');
            }
            $ports[] = (int) $value;
        }

        if ($ports === [] || $allowed === []) {
            throw new UnexpectedValueException('dahua_empty_allowlist');
        }

        if (config('services.dahua.block_local_subnets')) {
            $denied = [...$denied, ...$this->directlyAttachedNetworks()];
        }

        return compact('allowed', 'denied', 'ports');
    }

    /** @param array{allowed: list<string>, denied: list<string>, ports: list<int>}|null $settings */
    public function check(#[\SensitiveParameter] string $origin, bool $resolve = true, ?array $settings = null): ?string
    {
        $parts = parse_url(DahuaOrigin::normalize($origin) ?? '');
        if ($parts === false || ! isset($parts['host'], $parts['scheme'])) {
            throw new UnexpectedValueException('dahua_invalid_origin');
        }

        $host = $parts['host'];
        if (str_starts_with($host, '[')) {
            throw new UnexpectedValueException('dahua_ipv6_unsupported');
        }

        $settings ??= $this->settings();
        $port = $parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80);
        if (! in_array($port, $settings['ports'], true)) {
            throw new UnexpectedValueException('dahua_port_denied');
        }

        $protected = $this->infrastructureHosts();
        if (in_array($host, $protected, true)) {
            throw new UnexpectedValueException('dahua_infrastructure_denied');
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $addresses = [$host];
        } elseif ($resolve) {
            $addresses = $this->dns->resolve($host);
        } else {
            return null;
        }

        foreach ($addresses as $address) {
            if (str_contains($address, ':')) {
                throw new UnexpectedValueException('dahua_ipv6_unsupported');
            }
            if (! OutboundAddress::isDeviceIpv4($address) || in_array($address, $protected, true)
                || IpUtils::checkIp($address, $settings['denied']) || ! IpUtils::checkIp($address, $settings['allowed'])
                || $this->isSubnetBoundary($address, $settings['allowed'])) {
                throw new UnexpectedValueException('dahua_address_denied');
            }
        }

        // Validate the entire answer before selecting a single address.
        return $addresses[0];
    }

    /** @return list<string> */
    private function infrastructureHosts(): array
    {
        $connection = config('database.default');
        $database = (array) config('database.connections.' . $connection, []);
        $hosts = [];
        foreach (['app.url', 'services.dahua.webhook_base_url', 'database.connections.' . $connection . '.url'] as $setting) {
            $url = config($setting);
            if (is_string($url)) {
                $hosts[] = parse_url($url, PHP_URL_HOST);
            }
        }

        return array_values(collect([...$hosts, ...(array) ($database['host'] ?? []),
            ...(array) ($database['read']['host'] ?? []), ...(array) ($database['write']['host'] ?? []),
        ])->filter(fn (mixed $host): bool => is_string($host) && $host !== '')
            ->map(fn (string $host): string => strtolower(rtrim($host, '.')))->all());
    }

    /** @return list<string> */
    private function networks(string $key): array
    {
        $networks = $this->entries($key);
        foreach ($networks as $value) {
            $parts = explode('/', $value, 2);
            if (filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
                || (isset($parts[1]) && preg_match('/\A(?:[0-9]|[12][0-9]|3[0-2])\z/', $parts[1]) !== 1)) {
                throw new UnexpectedValueException('dahua_invalid_' . $key);
            }
        }

        return $networks;
    }

    /** @return list<string> */
    private function entries(string $key): array
    {
        $value = config('services.dahua.' . $key);
        if (! is_string($value)) {
            throw new UnexpectedValueException('dahua_invalid_' . $key);
        }

        return trim($value) === '' ? [] : array_map(trim(...), explode(',', $value));
    }

    /** @param list<string> $networks */
    private function isSubnetBoundary(string $address, array $networks): bool
    {
        $ip = (int) ip2long($address);
        foreach ($networks as $network) {
            [$base, $bits] = array_pad(explode('/', $network, 2), 2, '32');
            if ((int) $bits > 30) {
                continue;
            }

            $hosts = (1 << (32 - (int) $bits)) - 1;
            $first = (int) ip2long($base) & ~$hosts;
            if ($ip === $first || $ip === ($first | $hosts)) {
                return true;
            }
        }

        return false;
    }

    /** @return non-empty-list<string> */
    private function directlyAttachedNetworks(): array
    {
        $lines = @file('/proc/net/route', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $networks = [];
        foreach (array_slice($lines ?: [], 1) as $line) {
            $fields = preg_split('/\s+/', trim($line));
            if (! isset($fields[7]) || $fields[2] !== '00000000' || $fields[7] === '00000000'
                || preg_match('/\A[0-9A-F]{8}\z/', $fields[1]) !== 1
                || preg_match('/\A[0-9A-F]{8}\z/', $fields[7]) !== 1) {
                continue;
            }

            // Linux prints these IPv4 route fields as host-order hexadecimal.
            $bytes = pack('L', (int) hexdec($fields[1]));
            $mask = pack('L', (int) hexdec($fields[7]));
            $bits = substr_count(decbin((int) hexdec(bin2hex($mask))), '1');
            $networks[] = inet_ntop($bytes) . '/' . $bits;
        }

        if ($networks === []) {
            throw new UnexpectedValueException('dahua_infrastructure_routes_unavailable');
        }

        return $networks;
    }
}
