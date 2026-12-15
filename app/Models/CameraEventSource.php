<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CameraEventSource extends Model
{
    public const array TRANSPORTS = [
        'legacy_webhook' => 'HTTP GET',
        'cgi' => 'CGI',
        'netsdk' => 'NetSDK',
    ];

    public const array ANALYTICS_ORIGINS = [
        'recorder' => 'Регистратор',
        'camera' => 'IP-камера',
        'unknown' => 'Неизвестно',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    protected $fillable = ['name', 'transport', 'analytics_origin', 'source_channel', 'dahua_device_id', 'is_active',
        'mode', 'hardware_channel', 'image_layout', 'jpeg_profile', 'event_code', 'hardware_rule_id', 'rule_code', 'action_policy'];

    protected function casts(): array
    {
        return ['source_channel' => 'integer', 'is_active' => 'boolean', 'hardware_channel' => 'integer', 'hardware_rule_id' => 'integer'];
    }

    /** @return BelongsTo<Camera, $this> */
    public function camera(): BelongsTo
    {
        return $this->belongsTo(Camera::class);
    }

    /** @return BelongsTo<DahuaDevice, $this> */
    public function dahuaDevice(): BelongsTo
    {
        return $this->belongsTo(DahuaDevice::class);
    }

    /** @return HasOne<CameraEventObservation, $this> */
    public function latestObservation(): HasOne
    {
        return $this->hasOne(CameraEventObservation::class)->latestOfMany();
    }

    /** @return HasMany<CameraEventObservation, $this> */
    public function observations(): HasMany
    {
        return $this->hasMany(CameraEventObservation::class, 'camera_event_source_id');
    }
}
