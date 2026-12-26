<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $client_version
 * @property array<int,array<string,mixed>> $decisions
 */
final class MaxDelivery extends Model
{
    public const LABELS = [
        'pending' => 'Ожидает отправки', 'preparing' => 'Подготовка', 'sending' => 'Отправляется',
        'retry' => 'Ожидает повтора', 'sent' => 'Доставлено', 'failed' => 'Ошибка',
        'unknown' => 'Результат неизвестен', 'cancelled' => 'Отменено',
    ];

    protected $fillable = ['status', 'attempts', 'cycle_attempts', 'next_attempt_at', 'delivered_at', 'message_id', 'error_code', 'decisions'];

    protected $hidden = ['chat_id', 'message_id'];

    protected function casts(): array
    {
        return ['decisions' => 'array', 'chat_id' => 'integer', 'next_attempt_at' => 'integer', 'delivered_at' => 'integer'];
    }

    /** @return BelongsTo<CameraEvent, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(CameraEvent::class, 'camera_event_id');
    }
}
