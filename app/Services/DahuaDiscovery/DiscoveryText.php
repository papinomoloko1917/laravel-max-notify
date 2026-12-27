<?php

namespace App\Services\DahuaDiscovery;

final class DiscoveryText
{
    public const MAX_BYTES = 262144;

    /** @return array<string,string>|DiscoveryStatus */
    public static function fields(#[\SensitiveParameter] string $body): array|DiscoveryStatus
    {
        if (strlen($body) > self::MAX_BYTES || substr_count($body, "\n") > 2048 || str_contains($body, "\0")) {
            return DiscoveryStatus::Invalid;
        }
        $fields = [];
        foreach (explode("\n", $body) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (! str_contains($line, '=') || strlen($line) > 4096) {
                return DiscoveryStatus::Invalid;
            }
            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            if ($key === '' || isset($fields[$key])) {
                return DiscoveryStatus::Invalid;
            }
            $fields[$key] = trim($value);
        }

        return $fields ?: DiscoveryStatus::Unknown;
    }

    public static function label(string $value): ?string
    {
        return preg_match('~\A[\p{L}\p{M}\p{N} .,_()№#\-]{1,100}\z~u', $value) ? $value : null;
    }
}
