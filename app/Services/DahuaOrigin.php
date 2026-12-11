<?php

namespace App\Services;

final class DahuaOrigin
{
    public static function normalize(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) > 2048 || filter_var($value, FILTER_VALIDATE_URL) === false
            || preg_match('~\Ahttps?://[^/\\\\@?#]+/*\z~i', $value) !== 1) {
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
        }

        if ($port === 0) {
            return null;
        }

        $defaultPort = $scheme === 'http' ? 80 : 443;

        return $scheme . '://' . $host . ($port !== null && $port !== $defaultPort ? ':' . $port : '');
    }
}
