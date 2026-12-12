<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CameraEventImage extends Model
{
    public const array LABELS = [
        'overview' => 'Общая сцена',
        'target' => 'Оригинальный крупный план',
        'digital_crop' => 'Цифровое увеличение',
        'fallback_snapshot' => 'Снимок CGI',
        'composite' => 'Композиция',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    protected $fillable = [
        'camera_event_observation_id', 'parent_image_id', 'secondary_image_id', 'kind',
        'storage_path', 'width', 'height', 'size_bytes', 'sha256', 'selected_for_max',
    ];

    protected $hidden = ['storage_path', 'sha256'];

    protected function casts(): array
    {
        return ['selected_for_max' => 'boolean'];
    }

    /** @return BelongsTo<CameraEvent, $this> */
    public function cameraEvent(): BelongsTo
    {
        return $this->belongsTo(CameraEvent::class);
    }

    /** @return BelongsTo<CameraEventObservation, $this> */
    public function observation(): BelongsTo
    {
        return $this->belongsTo(CameraEventObservation::class, 'camera_event_observation_id');
    }

    /** @return BelongsTo<CameraEventImage, $this> */
    public function parentImage(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_image_id');
    }

    /** @return BelongsTo<CameraEventImage, $this> */
    public function secondaryImage(): BelongsTo
    {
        return $this->belongsTo(self::class, 'secondary_image_id');
    }
}
