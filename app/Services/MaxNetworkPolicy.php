<?php

namespace App\Services;

use UnexpectedValueException;

final class MaxNetworkPolicy
{
    public const string BOT_ORIGIN = 'https://platform-api2.max.ru';

    private const array IMAGE_UPLOAD = ['https://iu.oneme.ru' => '/uploadImage'];

    // Pin the entire PEM, including the absence of additional trust anchors.
    private const string BOT_CA_SHA256 = 'aa800ef345422d6158c6fafe1c06c429dbda21c3df4bb1ccb45a920ec1111399';

    public static function tlsVerification(string $origin): string|true
    {
        if ($origin !== self::BOT_ORIGIN) {
            return true;
        }

        $path = config('services.max.bot_ca_bundle');
        $pem = is_string($path) && is_file($path) ? @file_get_contents($path, length: 8192) : false;
        if (! is_string($pem) || hash('sha256', $pem) !== self::BOT_CA_SHA256) {
            throw new UnexpectedValueException('max_bot_ca_unavailable');
        }

        return $path;
    }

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
