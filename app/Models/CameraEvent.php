<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\CameraEventFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int|null $delivery_job_id
 * @property string|null $delivery_bot
 */
class CameraEvent extends Model
{
    /** @use HasFactory<CameraEventFactory> */
    use HasFactory;

    /** @var list<string> */
    public const TERMINAL_STATUSES = ['skipped', 'completed', 'failed'];

    protected $hidden = ['delivery_bot', 'max_media_token', 'media_bot_key', 'delivery_owner'];

    /** @return HasMany<MaxDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(MaxDelivery::class);
    }

    protected $fillable = [
        'camera_id',
        'camera_name',
        'channel', 'rule', 'rule_title',
        'status',
        'recipients_total',
        'recipients_sent',
        'failure_type',
        'processed_at',
        'ingestion_status',
        'ingestion_expires_at',
        'uses_image_archive',
        'images_removed_at',
        'image_cleanup',
    ];

    protected function casts(): array
    {
        return [
            'channel' => 'integer',
            'max_media_token' => 'encrypted',
            'recipients_total' => 'integer',
            'recipients_sent' => 'integer',
            'processed_at' => 'datetime',
            'uses_image_archive' => 'boolean',
            'images_removed_at' => 'immutable_datetime',
        ];
    }

    /** @return Attribute<CarbonImmutable|null, CarbonImmutable|null> */
    protected function ingestionExpiresAt(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value): ?CarbonImmutable => $value === null ? null : CarbonImmutable::parse($value),
            set: fn (?CarbonImmutable $value): ?string => $value?->utc()->format('Y-m-d H:i:s.uP'),
        );
    }

    /** @return BelongsTo<Camera, $this> */
    public function camera(): BelongsTo
    {
        return $this->belongsTo(Camera::class);
    }

    /** @param Builder<CameraEvent> $query */
    #[Scope]
    protected function prunable(Builder $query): void
    {
        $query->whereIn('status', self::TERMINAL_STATUSES)
            ->whereNull('ingestion_expires_at');
    }

    /** @return HasMany<CameraEventObservation, $this> */
    public function observations(): HasMany
    {
        return $this->hasMany(CameraEventObservation::class);
    }

    /** @return HasMany<CameraEventImage, $this> */
    public function images(): HasMany
    {
        return $this->hasMany(CameraEventImage::class);
    }
}
