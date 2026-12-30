<?php

namespace App\Services\MaxDelivery;

use App\Jobs\ProcessCameraEvent;
use App\Models\CameraEvent;
use App\Models\MaxDelivery;
use App\Services\CameraEvents\Images\ImagePolicy;
use App\Services\MaxBotToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;

final class DeliveryLedger
{
    // Longer than both ProcessCameraEvent.timeout and the database retry_after.
    public const LEASE = 120;

    /** Called under the event row lock, in the same transaction as the first job. */
    public static function snapshot(CameraEvent $event): void
    {
        $targets = DB::table('camera_client as cc')->join('clients as c', 'c.id', '=', 'cc.client_id')
            ->where('cc.after_event_id', '<', $event->id)
            ->where('cc.camera_id', $event->camera_id)->where('c.is_active', true)
            ->selectRaw('?::bigint as camera_event_id, cc.client_id, cc.id, c.max_chat_id, c.delivery_version, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP', [$event->id]);
        $count = DB::table('max_deliveries')->insertUsing(['camera_event_id', 'client_id', 'binding_id', 'chat_id', 'client_version', 'created_at', 'updated_at'], $targets);
        $event->forceFill(['delivery_bot' => app(MaxBotToken::class)->identity(), 'recipients_total' => $count, 'delivery_check_at' => now()->getTimestamp() + self::LEASE])->save();
    }

    public static function eligible(CameraEvent $event, MaxDelivery $delivery): bool
    {
        return DB::table('camera_client as cc')->join('clients as c', 'c.id', '=', 'cc.client_id')
            ->join('cameras as cam', 'cam.id', '=', 'cc.camera_id')
            ->where('c.delivery_version', $delivery->client_version)->where('cc.id', $delivery->binding_id)->where('cc.camera_id', $event->camera_id)
            ->where('cam.is_active', true)->where('c.is_active', true)
            ->where('c.id', $delivery->client_id)->where('c.max_chat_id', $delivery->chat_id)->exists();
    }

    public static function expiresAt(CameraEvent $event): int
    {
        $days = ImagePolicy::limit('retention_days');
        if ($event->images()->where('validation_status', 'quarantined')->exists()) {
            $days = min($days, ImagePolicy::limit('quarantine_retention_days'));
        }

        return $event->created_at->copy()->addDays($days)->getTimestamp();
    }

    public function claim(int $eventId, int $cameraId): ?string
    {
        return DB::transaction(function () use ($eventId, $cameraId) {
            $event = CameraEvent::lockForUpdate()->find($eventId);
            if (! $event || $event->status !== 'pending' || $event->delivery_owner !== null || $event->ingestion_status !== 'queued'
                || ($event->camera_id !== null && $cameraId !== $event->camera_id)) {
                return null;
            }
            if ($event->delivery_check_at === null) {
                // A job queued before the upgrade must never restart a partial broadcast.
                if ($event->recipients_total || $event->recipients_sent || $event->deliveries()->exists()) {
                    $event->update(['status' => 'failed', 'processed_at' => now(), 'failure_type' => 'legacy_progress_unknown']);

                    return null;
                }
                self::snapshot($event);
            }
            if (! $event->recipients_total) {
                $event->forceFill(['status' => 'skipped', 'processed_at' => now(), 'failure_type' => 'no_recipients', 'delivery_check_at' => null])->save();

                return null;
            }
            if (! $event->deliveries()->where(fn ($q) => $q->where('status', 'pending')
                ->orWhere(fn ($q) => $q->where('status', 'retry')->where('next_attempt_at', '<=', now()->getTimestamp())))->exists()) {
                return null;
            }
            $owner = (string) Str::uuid();
            $event->forceFill(['delivery_owner' => $owner, 'delivery_check_at' => now()->getTimestamp() + self::LEASE])->save();

            return $owner;
        });
    }

    public function owned(int $eventId, string $owner): CameraEvent
    {
        $event = CameraEvent::lockForUpdate()->findOrFail($eventId);
        if ($event->delivery_owner !== $owner || $event->delivery_check_at <= now()->getTimestamp()) {
            throw new RuntimeException('delivery_claim_lost');
        }

        return $event;
    }

    public static function reject(MaxDelivery $delivery, DeliveryFailure $failure, int $expires): void
    {
        $status = $failure->status;
        $code = $failure->code;
        $next = null;
        if ($status === 'retry' && $delivery->cycle_attempts >= 5) {
            $status = 'failed';
        }
        if ($status === 'retry') {
            $base = $code === 'attachment_not_ready' ? 30 : 5;
            $wait = max($failure->retryAfter, $base * (2 ** max(0, $delivery->cycle_attempts - 1))) + random_int(0, $base);
            if ($wait >= $expires - now()->getTimestamp()) {
                $status = 'failed';
                $code = 'image_expired';
            } else {
                $next = now()->getTimestamp() + $wait;
            }
        }
        $delivery->update(['status' => $status, 'next_attempt_at' => $next, 'error_code' => $code]);
    }

    /** Caller holds the event lock. Commit the next wake-up with its database job. */
    public static function finish(CameraEvent $event, int $delay = 0): void
    {
        $counts = $event->deliveries()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $sent = (int) ($counts['sent'] ?? 0);
        $event->recipients_sent = max(0, $sent);
        $event->delivery_owner = null;
        $event->delivery_job_id = null;
        if (isset($counts['pending']) || isset($counts['retry'])) {
            $next = isset($counts['pending']) ? now()->getTimestamp() : (int) $event->deliveries()->min('next_attempt_at');
            $next = max($next, now()->getTimestamp() + $delay);
            $event->status = 'pending';
            $event->processed_at = null;
            $event->failure_type = null;
            $event->delivery_check_at = $next + self::LEASE;
            $jobId = Queue::connection('database')->later(max(0, $next - now()->getTimestamp()), (new ProcessCameraEvent(
                (int) $event->camera_id, $event->channel, $event->id
            ))->onConnection('database')->onQueue('default')->beforeCommit());
            $event->delivery_job_id = is_numeric($jobId) ? (int) $jobId : null;
            $event->save();

            return;
        }

        $event->status = match (true) {
            ! $event->recipients_total => 'skipped',
            $sent === $event->recipients_total => 'completed',
            ($counts['cancelled'] ?? 0) === $event->recipients_total => 'skipped',
            default => 'failed',
        };
        $event->failure_type = match (true) {
            isset($counts['unknown']) => 'delivery_unknown',
            isset($counts['failed']) => 'delivery_failed',
            isset($counts['cancelled']) => 'recipient_changed',
            default => null,
        };
        $event->processed_at = now();
        $event->delivery_check_at = null;
        $event->max_media_token = null;
        $event->media_expires_at = null;
        $event->media_bot_key = null;
        $event->save();
    }

    public function recover(int $eventId): void
    {
        DB::transaction(function () use ($eventId) {
            $event = CameraEvent::lockForUpdate()->where('status', 'pending')->where('delivery_check_at', '<=', now()->getTimestamp())->find($eventId);
            if (! $event) {
                return;
            }
            if (! $event->delivery_owner && $event->delivery_job_id && DB::table(config('queue.connections.database.table'))->where('id', $event->delivery_job_id)->whereNull('reserved_at')->exists()) {
                $event->delivery_check_at = now()->getTimestamp() + self::LEASE;
                $event->save();

                return;
            }
            foreach ($event->deliveries()->whereIn('status', ['preparing', 'sending'])->get() as $row) {
                $failure = $row->status === 'sending' ? new DeliveryFailure('unknown', 'worker_interrupted') : new DeliveryFailure('retry', 'preparation_interrupted');
                self::reject($row, $failure, self::expiresAt($event));
            }
            self::finish($event);
        });
    }
}
