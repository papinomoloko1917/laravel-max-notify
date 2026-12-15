<?php

namespace App\Models;

use Database\Factories\DahuaDeviceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** @property string|null $snapshot_jpeg_profile */
class DahuaDevice extends Model
{
    /** @use HasFactory<DahuaDeviceFactory> */
    use HasFactory;

    public const array TYPES = [
        'nvr' => 'Регистратор',
        'ipc' => 'IP-камера',
        'unknown' => 'Тип не указан',
    ];

    protected $fillable = [
        'name',
        'device_type',
        'model',
        'firmware_version',
        'snapshot_base_url',
        'snapshot_jpeg_profile',
        'snapshot_username',
        'snapshot_password',
        'is_active',
    ];

    protected $hidden = ['snapshot_password'];

    protected function casts(): array
    {
        return [
            'snapshot_password' => 'encrypted',
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<Camera, $this> */
    public function cameras(): HasMany
    {
        return $this->hasMany(Camera::class);
    }

    public function isInUse(): bool
    {
        return $this->cameras()->exists() || $this->eventSources()->exists();
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->device_type];
    }

    /** @return HasMany<CameraEventSource, $this> */
    public function eventSources(): HasMany
    {
        return $this->hasMany(CameraEventSource::class);
    }
}
