<?php

namespace App\Services\MaxDelivery;

use App\Models\CameraEvent;
use App\Services\MaxBotToken;
use Illuminate\Support\Facades\DB;

final class DeliveryReview
{
    public function decide(int $eventId, int $deliveryId, int $attempts, string $decision, int $operatorId): bool
    {
        return DB::transaction(function () use ($eventId, $deliveryId, $attempts, $decision, $operatorId) {
            $event = CameraEvent::lockForUpdate()->find($eventId);
            if (! $event || $event->status !== 'failed' || $event->delivery_owner || $event->image_cleanup) {
                return false;
            }

            $row = $event->deliveries()->lockForUpdate()->find($deliveryId);
            if (! $row || $row->attempts !== $attempts || ! match ($row->status) {
                'unknown' => in_array($decision, ['confirmed_sent', 'confirmed_absent'], true),
                'failed' => $decision === 'retry',
                default => false,
            }) {
                return false;
            }
            $now = now()->getTimestamp();
            $confirmed = $decision === 'confirmed_sent';
            if (! $confirmed && ($event->images_removed_at || $now >= DeliveryLedger::expiresAt($event)
                || ! $event->images()->where('validation_status', 'valid')->exists()
                || $event->delivery_bot !== app(MaxBotToken::class)->identity()
                || ! DeliveryLedger::eligible($event, $row))) {
                return false;
            }

            $row->update([
                'decisions' => [...$row->decisions, [
                    'at' => $now, 'operator_id' => $operatorId, 'decision' => $decision,
                    'status' => $row->status, 'attempts' => $attempts, 'error' => $row->error_code,
                ]],
                'status' => $confirmed ? 'sent' : 'pending',
                'delivered_at' => $confirmed ? $now : null,
                'error_code' => null,
                'cycle_attempts' => 0,
            ]);
            DeliveryLedger::finish($event);

            return true;
        });
    }
}
