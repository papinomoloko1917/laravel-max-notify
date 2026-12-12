<?php

namespace App\Services;

use Symfony\Component\HttpFoundation\IpUtils;
use UnexpectedValueException;

class OutboundAddress
{
    /** @return non-empty-list<string> */
    public function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return [$host];
        }

        // A terminal dot avoids resolver search domains. cURL receives the original host.
        $records = @dns_get_record($host . '.', DNS_A | DNS_AAAA);
        $addresses = [];
        foreach ($records ?: [] as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($address)) {
                $addresses[] = $address;
            }
        }

        if ($addresses === []) {
            throw new UnexpectedValueException('destination_dns_unavailable');
        }

        return array_values(array_unique($addresses));
    }

    public static function isDeviceIpv4(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && ! IpUtils::checkIp($address, [
                '0.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '168.63.129.16',
                '169.254.0.0/16', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24',
                '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/3',
            ]);
    }

    public static function isPublic(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }

        if (str_contains($address, ':')) {
            return IpUtils::checkIp($address, '2000::/3')
                && ! IpUtils::checkIp($address, ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20']);
        }

        return self::isDeviceIpv4($address);
    }
}
