<?php

namespace App\Services;

final class DahuaOrigin
{
    public static function normalize(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) > 2048 || filter_var($value, FILTER_VALIDATE_URL) === false
            || preg_match('~\Ahttps?://[^/\\\\@?#]+/?\z~i', $value) !== 1) {
            return null;
        }

        $parts = parse_url($value);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        $port = $parts['port'] ?? null;

        if (str_starts_with($host, '[')) {
            $address = inet_pton(trim($host, '[]'));
            if ($address === false) {
                return null;
            }

            $host = '[' . inet_ntop($address) . ']';
        } elseif (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
            && (preg_match('/\A(?=.{1,253}\z)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\z/', $host) !== 1
                || preg_match('/(?:\A|\.)(?:[0-9]+|0x[0-9a-f]*)\z/', $host) === 1)) {
            // Reject non-canonical numeric hosts that libcurl may interpret as IP literals.
            return null;
        }

        if ($port === 0) {
            return null;
        }

        $defaultPort = $scheme === 'http' ? 80 : 443;

        return $scheme . '://' . $host . ($port !== null && $port !== $defaultPort ? ':' . $port : '');
    }
}
