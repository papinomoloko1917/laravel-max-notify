<?php

namespace App\Services\MaxDelivery;

use App\Models\CameraEvent;
use App\Models\MaxDelivery;
use App\Services\CameraEvents\Images\CameraEventImageProcessor;
use App\Services\MaxClient;
use App\Services\MaxNotificationMessage;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

final readonly class DeliveryProcessor
{
    public function __construct(private DeliveryLedger $ledger, private CameraEventImageProcessor $images) {}

    public function process(CameraEvent $event, int $cameraId, MaxClient $client, MaxNotificationMessage $messages): void
    {
        $id = $event->id;
        $owner = $this->ledger->claim($id, $cameraId);
        if ($owner === null) {
            return;
        }
        $event->refresh();
        $expires = DeliveryLedger::expiresAt($event);
        $deadline = hrtime(true) + 45_000_000_000;
        $text = $messages->format($event);
        $media = null;
        $rows = $event->deliveries()->whereIn('status', ['pending', 'retry'])
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()->getTimestamp()))
            ->orderBy('id')->limit(20)->get();
        foreach ($rows as $row) {
            if (hrtime(true) >= $deadline) {
                break;
            }
            if (! $this->transition($event, $owner, $row, 'preparing', $expires)) {
                continue;
            }

            if ($media === null) {
                try {
                    $client = $client->forDelivery($event->delivery_bot);
                    $jpeg = $this->images->prepare($event);
                    $key = $client->botKey();
                    $cached = $event->media_expires_at > now()->getTimestamp() && $event->media_bot_key === $key;
                    $media = $cached ? $event->max_media_token : null;
                    $media ??= $client->uploadImage($client->createImageUploadUrl(), $jpeg);
                } catch (QueryException $error) {
                    throw $error;
                } catch (Throwable $error) {
                    if ($error->getMessage() === 'max_local_rate_limit') {
                        $this->defer($id, $owner, $row);

                        return;
                    }
                    $this->preparationFailed($id, $owner, DeliveryFailure::classify($error, false), $expires);

                    return;
                }
                if (! $cached) {
                    DB::transaction(function () use ($id, $owner, $media, $key, $expires) {
                        $this->ledger->owned($id, $owner)->forceFill([
                            'max_media_token' => $media, 'media_bot_key' => $key,
                            'media_expires_at' => min($expires, now()->getTimestamp() + 900),
                        ])->save();
                    });
                }
            }

            // This commit is the uncertainty boundary. No HTTP inside a DB transaction.
            if (! $this->transition($event, $owner, $row, 'sending', $expires)) {
                continue;
            }
            try {
                $mid = $client->sendImageMessage($row->chat_id, $media, $text);
            } catch (Throwable $error) {
                if ($error->getMessage() === 'max_local_rate_limit') {
                    $this->defer($id, $owner, $row);

                    return;
                }
                $failure = DeliveryFailure::classify($error, true);
                DB::transaction(function () use ($id, $owner, $row, $failure, $expires) {
                    $this->ledger->owned($id, $owner);
                    DeliveryLedger::reject($row, $failure, $expires);
                });

                continue;
            }
            // Never catch a failed commit as a failed HTTP request.
            DB::transaction(function () use ($id, $owner, $row, $mid) {
                $current = $this->ledger->owned($id, $owner);
                $row->update(['status' => 'sent', 'message_id' => $mid, 'delivered_at' => now()->getTimestamp(), 'error_code' => null]);
                $current->increment('recipients_sent');
            });
        }
        DB::transaction(fn () => DeliveryLedger::finish($this->ledger->owned($id, $owner)));
    }

    private function defer(int $id, string $owner, MaxDelivery $row): void
    {
        DB::transaction(function () use ($id, $owner, $row) {
            $event = $this->ledger->owned($id, $owner);
            $row->update(['status' => 'retry', 'error_code' => 'max_local_rate_limit', 'next_attempt_at' => now()->getTimestamp() + 2, 'attempts' => $row->attempts - 1, 'cycle_attempts' => $row->cycle_attempts - 1]);
            DeliveryLedger::finish($event, 2);
        });
    }

    private function transition(CameraEvent $event, string $owner, MaxDelivery $row, string $stage, int $expires): bool
    {
        return DB::transaction(function () use ($event, $owner, $row, $stage, $expires) {
            $current = $this->ledger->owned($event->id, $owner);
            if (! DeliveryLedger::eligible($current, $row)) {
                $row->update(['status' => 'cancelled', 'error_code' => 'recipient_changed', 'next_attempt_at' => null]);

                return false;
            }
            if (now()->getTimestamp() >= $expires || $current->images_removed_at || $current->image_cleanup) {
                $row->update(['status' => 'failed', 'error_code' => 'image_expired', 'next_attempt_at' => null]);

                return false;
            }
            if ($stage === 'preparing') {
                $row->attempts++;
                $row->cycle_attempts++;
            }
            $row->update(['status' => $stage, 'next_attempt_at' => null]);

            return true;
        });
    }

    private function preparationFailed(int $id, string $owner, DeliveryFailure $failure, int $expires): void
    {
        DB::transaction(function () use ($id, $owner, $failure, $expires) {
            $current = $this->ledger->owned($id, $owner);
            // Shared upload failed. Do not retry the same upload for each client.
            $current->deliveries()->whereIn('status', ['pending', 'preparing', 'retry'])
                ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()->getTimestamp()))
                ->eachById(function (MaxDelivery $delivery) use ($failure, $expires) {
                    if ($delivery->status !== 'preparing') {
                        $delivery->attempts++;
                        $delivery->cycle_attempts++;
                    }
                    DeliveryLedger::reject($delivery, $failure, $expires);
                });
            DeliveryLedger::finish($current);
        });
    }
}
