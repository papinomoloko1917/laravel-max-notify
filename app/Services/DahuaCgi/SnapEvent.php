<?php

namespace App\Services\DahuaCgi;

use App\Models\CameraEventSource;
use App\Services\CameraEvents\Images\CameraEventImages;
use App\Services\CameraEvents\Images\ImagePolicy;
use UnexpectedValueException;

final class SnapEvent
{
    public const array CODES = ['CrossLineDetection', 'CrossRegionDetection'];

    public const array ACTIONS = [
        'event_appear' => 'Action = Appear',
        'event_cross' => 'Action = Cross',
        'object_appear' => 'Object.Action = Appear',
    ];

    private const array RANGES = ['SceneImage.Offset', 'SceneImage.Length', 'Object.Image.Offset', 'Object.Image.Length'];

    private const array DIAGNOSTIC = [
        'EventBaseInfo.Code', 'EventBaseInfo.Action', 'EventBaseInfo.Index', 'Action', 'Object.Action',
        'Channel', 'EventID', 'GroupID', 'Object.ObjectID', 'RuleID', 'Object.ObjectType',
        'UTC', 'UTCMS', 'RealUTC', 'LocaleTime', 'PTS',
        'Object.BoundingBox[0]', 'Object.BoundingBox[1]', 'Object.BoundingBox[2]', 'Object.BoundingBox[3]',
    ];

    /** @return array<string, string> */
    public static function metadata(string $body): array
    {
        $fields = [];
        foreach (preg_split('/[;\r\n]+/', trim($body)) ?: [] as $line) {
            if (preg_match('/\AEvents\[0\]\.([A-Za-z0-9_.\[\]]{1,160})=(.{0,1024})\z/D', trim($line), $match) !== 1
                || isset($fields[$match[1]]) || count($fields) >= 512) {
                throw new UnexpectedValueException('cgi_metadata');
            }
            $fields[$match[1]] = trim($match[2]);
        }

        return $fields;
    }

    /**
     * @param  array<string, string>  $fields
     * @return array{array<string, mixed>, CameraEventImages}|null
     */
    public static function normalize(CameraEventSource $source, array $fields, string $binary, bool $discoverRule = false): ?array
    {
        $code = $fields['EventBaseInfo.Code'] ?? null;
        if ($code === null || ($fields['Code'] ?? $code) !== $code) {
            throw new UnexpectedValueException('cgi_code');
        }
        if ($code !== $source->event_code || ($fields['EventBaseInfo.Action'] ?? null) !== 'Start'
            || self::number($fields['Channel'] ?? '') !== $source->hardware_channel
            || (! $discoverRule && (self::number($fields['RuleID'] ?? '') !== $source->hardware_rule_id
                || ! self::allowsAction($source, $fields)))) {
            return null;
        }
        self::number($fields['RuleID'] ?? '');
        $eventId = $fields['EventID'] ?? '';
        if (($fields['CountInGroup'] ?? null) !== '1' || ! in_array($fields['IndexInGroup'] ?? '1', ['0', '1'], true)
            || preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/D', $eventId) !== 1) {
            throw new UnexpectedValueException('cgi_event_group');
        }

        $images = self::images($source, $fields, $binary);
        $metadata = [];
        foreach (self::DIAGNOSTIC as $key) {
            $value = $fields[$key] ?? null;
            if ($value !== null && preg_match('/\A[A-Za-z0-9.:_+ -]{1,128}\z/D', $value) === 1) {
                $metadata[self::diagnosticKey($key)] = $value;
            }
        }

        return [[
            'event_type' => 'ivs',
            'source_channel' => $source->source_channel,
            'source_rule_code' => $source->rule_code,
            'request_id' => hash('sha256', json_encode([$metadata, hash('sha256', $images->overview ?? ''), hash('sha256', $images->target ?? '')], JSON_THROW_ON_ERROR)),
            'external_event_id' => $eventId,
            'object_type' => match ($fields['Object.ObjectType'] ?? '') {
                'Human' => 'person',
                'Vehicle' => 'vehicle',
                default => 'unknown',
            },
            'metadata' => ['cgi' => $metadata, 'target_image_available' => $images->target !== null],
        ], $images];
    }

    /** @param array<string, string> $fields */
    public static function allowsAction(CameraEventSource $source, array $fields): bool
    {
        return match ($source->action_policy) {
            'event_appear' => ($fields['Action'] ?? null) === 'Appear',
            'event_cross' => ($fields['Action'] ?? null) === 'Cross',
            'object_appear' => ($fields['Object.Action'] ?? null) === 'Appear',
            default => false,
        };
    }

    public static function diagnosticKey(string $key): string
    {
        return str_replace('.', '_', $key);
    }

    public static function number(string $value): int
    {
        if (preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/D', $value) !== 1 || (int) $value > 2147483647) {
            throw new UnexpectedValueException('cgi_integer');
        }

        return (int) $value;
    }

    /** @param array<string, string> $fields */
    private static function images(CameraEventSource $source, array $fields, string $binary): CameraEventImages
    {
        $layout = $source->image_layout;
        $ranges = array_filter(array_keys($fields), static fn (string $key): bool => str_ends_with($key, '.Offset') || str_ends_with($key, '.Length'));
        $size = strlen($binary);
        $limit = ImagePolicy::limit('max_input_bytes');
        if ($layout === 'single' && $ranges === [] && $size > 0 && $size <= $limit) {
            return new CameraEventImages(overview: $binary);
        }
        if ($layout !== 'ranged' || count($ranges) !== 4 || array_diff(self::RANGES, $ranges) !== []) {
            throw new UnexpectedValueException('cgi_image_layout');
        }

        [$scene, $sceneLength, $object, $objectLength] = array_map(fn (string $key): int => self::number($fields[$key]), self::RANGES);
        if ($sceneLength < 1 || $sceneLength > $limit || $objectLength < 1 || $objectLength > $limit
            || $scene !== 0 || $sceneLength > $size || $object !== $sceneLength || $objectLength !== $size - $object) {
            throw new UnexpectedValueException('cgi_image_ranges');
        }

        return new CameraEventImages(substr($binary, $scene, $sceneLength), substr($binary, $object, $objectLength));
    }
}
