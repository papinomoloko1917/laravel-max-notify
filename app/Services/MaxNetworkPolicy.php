<?php

namespace App\Services;

use UnexpectedValueException;

final class MaxNetworkPolicy
{
    public const string BOT_ORIGIN = 'https://platform-api2.max.ru';

    private const array IMAGE_UPLOAD = ['https://iu.oneme.ru' => '/uploadImage'];

    public static function botOrigin(): string
    {
        if (DahuaOrigin::normalize(config('services.max.base_url')) !== self::BOT_ORIGIN) {
            throw new UnexpectedValueException('max_bot_origin_denied');
        }

        return self::BOT_ORIGIN;
    }

    public static function imageOrigin(#[\SensitiveParameter] mixed $url): string
    {
        // Accept an ASCII URI with an exact path and wire-ready query. Do not repair
        // invalid escapes or re-encode signed parameters.
        if (! is_string($url) || strlen($url) > 8192
            || preg_match('~\Ahttps://([A-Za-z0-9.-]+(?::443)?)(/[^?#]*)(?:\?((?:[A-Za-z0-9._\~!$&\x27()*+,;=:@/?-]|%[A-Fa-f0-9]{2})+))?\z~D', $url, $parts) !== 1) {
            throw new UnexpectedValueException('max_image_url_denied');
        }

        $origin = DahuaOrigin::normalize('https://' . $parts[1]);
        if ($origin === null || (self::IMAGE_UPLOAD[$origin] ?? null) !== $parts[2]) {
            throw new UnexpectedValueException('max_image_origin_or_path_denied');
        }

        return $origin;
    }

    public static function address(string $origin): string
    {
        $host = parse_url($origin, PHP_URL_HOST);
        if (! is_string($host)) {
            throw new UnexpectedValueException('max_origin_invalid');
        }

        $addresses = app(OutboundAddress::class)->resolve($host);
        $ipv4 = null;
        foreach ($addresses as $address) {
            if (! OutboundAddress::isPublic($address)) {
                throw new UnexpectedValueException('max_address_denied');
            }
            if (! str_contains($address, ':')) {
                $ipv4 ??= $address;
            }
        }

        // The default Compose network provides IPv4 egress.
        return $ipv4 ?? $addresses[0];
    }
}
