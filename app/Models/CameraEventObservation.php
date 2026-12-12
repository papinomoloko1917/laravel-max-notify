<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property array<string, mixed>|null $metadata
 * @property array<string, mixed>|null $bounding_box
 * @property CarbonImmutable|null $occurred_at
 * @property CarbonImmutable $received_at
 */
class CameraEventObservation extends Model
{
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    protected $fillable = [
        'camera_event_source_id', 'source_name', 'transport', 'analytics_origin', 'source_channel',
        'event_type', 'source_rule_code', 'object_type', 'external_event_id', 'occurred_at',
        'occurred_offset_minutes', 'occurred_fraction_digits', 'received_at', 'bounding_box',
        'metadata', 'request_id', 'request_fingerprint',
    ];

    protected $hidden = ['request_id', 'request_fingerprint'];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'immutable_datetime',
            'received_at' => 'immutable_datetime',
            'bounding_box' => 'array',
            'metadata' => 'array',
        ];
    }

    /** @return BelongsTo<CameraEvent, $this> */
    public function cameraEvent(): BelongsTo
    {
        return $this->belongsTo(CameraEvent::class);
    }

    /** @return BelongsTo<CameraEventSource, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(CameraEventSource::class, 'camera_event_source_id');
    }

    /** @return HasMany<CameraEventImage, $this> */
    public function images(): HasMany
    {
        return $this->hasMany(CameraEventImage::class, 'camera_event_observation_id');
    }
}
