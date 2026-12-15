<?php

namespace App\Services\CameraEvents;

use App\Services\CameraEvents\Images\CameraEventImages;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class NormalizedCameraEvent
{
    /** @param array<string, mixed> $observation */
    private function __construct(
        public ?int $channel,
        public string $rule,
        public ?string $requestId,
        public CarbonImmutable $receivedAt,
        public array $observation,
    ) {}

    /** @param array<string, mixed> $input */
    public static function from(array $input, CarbonImmutable $receivedAt, bool $legacy, CameraEventImages $images): self
    {
        $opaqueId = ['nullable', 'string', 'max:128', 'regex:/\A[A-Za-z0-9._:-]+\z/'];
        $rules = [
            'event_type' => ['required', 'in:ivs'],
            'source_channel' => ['nullable', 'integer:strict', 'between:1,2147483647'],
            'source_rule_code' => ['required', 'string', 'max:100'],
        ];

        if (! $legacy) {
            $rules += [
                'request_id' => $opaqueId,
                'external_event_id' => $opaqueId,
                'object_type' => ['nullable', 'in:person,vehicle,animal,unknown'],
                'occurred_at' => ['nullable', 'string', 'max:32', 'regex:/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})\z/'],
                'bounding_box' => ['nullable', 'array:system,x,y,width,height,image_width,image_height'],
                'metadata' => ['nullable', 'array:frame_kind,target_image_available,cgi'],
            ];
        }

        if (array_diff_key($input, $rules) !== []) {
            throw ValidationException::withMessages(['event' => 'Unsupported event fields.']);
        }

        $data = Validator::make($input, $rules + [
            'metadata.frame_kind' => ['sometimes', 'in:scene,target,cgi_snapshot'],
            'metadata.target_image_available' => ['sometimes', 'boolean:strict'],
            'metadata.cgi' => ['sometimes', 'array:EventBaseInfo_Code,EventBaseInfo_Action,EventBaseInfo_Index,Action,Object_Action,Channel,EventID,GroupID,Object_ObjectID,RuleID,Object_ObjectType,UTC,UTCMS,RealUTC,LocaleTime,PTS,Object_BoundingBox[0],Object_BoundingBox[1],Object_BoundingBox[2],Object_BoundingBox[3]'],
            'metadata.cgi.*' => ['string', 'max:128', 'regex:/\A[A-Za-z0-9.:_+ -]+\z/'],
        ])->validate();
        [$occurredAt, $offset, $fraction] = self::deviceTime($data['occurred_at'] ?? null);

        $frameKind = $images->overview !== null ? 'scene' : ($images->target !== null ? 'target' : 'cgi_snapshot');
        $metadata = $data['metadata'] ?? [];
        if (($metadata['frame_kind'] ?? $frameKind) !== $frameKind) {
            throw ValidationException::withMessages(['metadata' => 'Frame kind does not match the capture mode.']);
        }
        $metadata['frame_kind'] = $frameKind;
        if ($images->boxOverviewSha256 !== null) {
            if ($images->overview === null || ! isset($data['bounding_box'])
                || preg_match('/\A[0-9a-f]{64}\z/', $images->boxOverviewSha256) !== 1) {
                throw ValidationException::withMessages(['bounding_box' => 'Invalid overview binding.']);
            }
            $metadata['box_overview_sha256'] = $images->boxOverviewSha256;
        }
        ksort($metadata);

        return new self($data['source_channel'] ?? null, $data['source_rule_code'], $data['request_id'] ?? null, $receivedAt, [
            'event_type' => $data['event_type'],
            'source_channel' => $data['source_channel'] ?? null,
            'source_rule_code' => $data['source_rule_code'],
            'object_type' => $data['object_type'] ?? null,
            'external_event_id' => $data['external_event_id'] ?? null,
            'occurred_at' => $occurredAt,
            'occurred_offset_minutes' => $offset,
            'occurred_fraction_digits' => $fraction,
            'bounding_box' => self::boundingBox($data['bounding_box'] ?? null),
            'metadata' => $metadata,
        ]);
    }

    /** @return array{?string, ?int, ?int} */
    private static function deviceTime(?string $value): array
    {
        if ($value === null) {
            return [null, null, null];
        }

        $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $value);
        $fraction = 0;
        if (preg_match('/\.(\d+)/', $value, $matches) === 1) {
            $fraction = strlen($matches[1]);
            $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.uP', $value);
        }

        $errors = DateTimeImmutable::getLastErrors();
        $offset = $time === false ? 0 : intdiv($time->getOffset(), 60);
        if ($time === false || $errors !== false || abs($offset) > 840
            || $time->format('Y-m-d\TH:i:s') !== substr($value, 0, 19)
            || (substr($value, -1) !== 'Z' && $time->format('P') !== substr($value, -6))
            || str_starts_with($value, '0000')) {
            throw ValidationException::withMessages(['occurred_at' => 'Invalid device timestamp.']);
        }

        return [CarbonImmutable::instance($time)->utc()->format('Y-m-d H:i:s.uP'), $offset, $fraction];
    }

    /**
     * @param  array<string, mixed>|null  $box
     * @return array<string, mixed>|null
     */
    private static function boundingBox(?array $box): ?array
    {
        if ($box === null) {
            return null;
        }

        $system = $box['system'] ?? null;
        $rules = match ($system) {
            'pixels' => [
                'x' => 'required|integer:strict|min:0',
                'y' => 'required|integer:strict|min:0',
                'width' => 'required|integer:strict|min:1',
                'height' => 'required|integer:strict|min:1',
                'image_width' => 'required|integer:strict|between:1,65535',
                'image_height' => 'required|integer:strict|between:1,65535',
            ],
            'normalized' => [
                'x' => 'required|numeric:strict|between:0,1',
                'y' => 'required|numeric:strict|between:0,1',
                'width' => 'required|numeric:strict|gt:0|max:1',
                'height' => 'required|numeric:strict|gt:0|max:1',
                'image_width' => 'sometimes|integer:strict|between:1,65535|required_with:image_height',
                'image_height' => 'sometimes|integer:strict|between:1,65535|required_with:image_width',
            ],
            default => throw ValidationException::withMessages(['bounding_box' => 'Unknown coordinate system.']),
        };

        $box = ['system' => $system] + Validator::make($box, $rules)->validate();
        $maxWidth = $system === 'pixels' ? $box['image_width'] : 1;
        $maxHeight = $system === 'pixels' ? $box['image_height'] : 1;
        if (isset($box['image_width']) !== isset($box['image_height'])
            || ! is_finite($box['x'] + $box['width']) || ! is_finite($box['y'] + $box['height'])
            || $maxWidth < $box['x'] + $box['width'] || $maxHeight < $box['y'] + $box['height']) {
            throw ValidationException::withMessages(['bounding_box' => 'Bounding box exceeds image bounds.']);
        }

        return $box;
    }

    public function fingerprint(CameraEventImages $images): string
    {
        $overview = $images->overview === null ? null : hash('sha256', $images->overview);
        // Keep the Phase 3 hash for requests with its original contract.
        $roles = $images->target === null
            ? $overview
            : ['overview' => $overview, 'target' => hash('sha256', $images->target)];

        return hash('sha256', json_encode([$this->observation, $roles], JSON_THROW_ON_ERROR));
    }
}
