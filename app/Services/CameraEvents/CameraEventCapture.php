<?php

namespace App\Services\CameraEvents;

use App\Jobs\ProcessCameraEvent;
use App\Models\Camera;
use App\Models\CameraEvent;
use App\Services\CameraEventSnapshotStore;
use App\Services\DahuaClient;
use App\Services\DahuaOrigin;
use Carbon\CarbonImmutable;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

final readonly class CameraEventCapture
{
    public function __construct(
        private DahuaClient $dahua,
        private CameraEventSnapshotStore $snapshots,
    ) {}

    public function capture(Camera $camera, CameraEvent $event, ?string $jpeg): IngestionResult
    {
        try {
            $jpeg ??= $this->fetchSnapshot($camera, $event->channel);

            $finalized = $this->snapshots->withCaptureLock($event->id, function () use ($camera, $event, $jpeg): bool {
                $current = CameraEvent::find($event->id);
                if (! $this->ownsCapture($current)) {
                    return false;
                }

                $this->snapshots->put($event->id, $jpeg);

                return DB::transaction(function () use ($camera, $event): bool {
                    $current = CameraEvent::query()->lockForUpdate()->find($event->id);
                    if ($current === null || ! $this->ownsCapture($current)) {
                        return false;
                    }

                    $current->update(['ingestion_status' => 'queued', 'ingestion_expires_at' => null]);

                    $queue = Queue::connection('database');
                    $supported = $queue instanceof DatabaseQueue && $queue->getDatabase() === DB::connection();
                    if (! $supported && ! ($queue instanceof QueueFake && app()->runningUnitTests())) {
                        throw new RuntimeException('Camera events require a database queue on the journal connection.');
                    }

                    $queue->push((new ProcessCameraEvent($camera->id, $event->channel, $event->id))
                        ->onConnection('database')
                        ->onQueue('default')
                        ->beforeCommit());

                    return true;
                });
            });

            if ($finalized) {
                return IngestionResult::Accepted;
            }

            $this->fail($event->id, 'capture_expired');
        } catch (Throwable $exception) {
            $this->fail($event->id, $exception::class);
            Log::error('Dahua webhook snapshot capture failed', [
                'camera_event_id' => $event->id,
                'camera_id' => $camera->id,
                'failure_type' => $exception::class,
            ]);
        }

        return IngestionResult::Unavailable;
    }

    public function reconcile(int $eventId): bool
    {
        return $this->fail($eventId, 'capture_expired', expiredOnly: true);
    }

    private function fail(int $eventId, string $failureType, bool $expiredOnly = false): bool
    {
        try {
            return $this->snapshots->withCaptureLock($eventId, function () use ($eventId, $failureType, $expiredOnly): bool {
                $cleanup = DB::transaction(function () use ($eventId, $failureType, $expiredOnly): bool {
                    $event = CameraEvent::query()->lockForUpdate()->find($eventId);
                    if ($event === null || $event->ingestion_expires_at === null
                        || ($expiredOnly && $event->ingestion_expires_at->isFuture())) {
                        return false;
                    }

                    if ($event->ingestion_status === 'capturing') {
                        $event->update([
                            'ingestion_status' => 'failed',
                            'status' => 'failed',
                            'failure_type' => $failureType,
                            'processed_at' => now(),
                            'ingestion_expires_at' => CarbonImmutable::now(),
                        ]);

                        DB::table('camera_event_legacy_claims')->where('camera_event_id', $eventId)->delete();
                    }

                    return $event->ingestion_status === 'failed';
                });

                if (! $cleanup || ! $this->snapshots->delete($eventId)) {
                    return false;
                }

                CameraEvent::query()->whereKey($eventId)->update(['ingestion_expires_at' => null]);

                return true;
            }, wait: ! $expiredOnly);
        } catch (Throwable $exception) {
            Log::warning('Camera event capture reconciliation failed', [
                'camera_event_id' => $eventId,
                'failure_type' => $exception::class,
            ]);

            return false;
        }
    }

    private function ownsCapture(?CameraEvent $event): bool
    {
        return $event?->ingestion_status === 'capturing' && $event->ingestion_expires_at?->isFuture() === true;
    }

    private function fetchSnapshot(Camera $camera, int $channel): string
    {
        $connection = $camera;
        if ($camera->dahua_device_id !== null) {
            $device = $camera->dahuaDevice;
            if ($device === null || ! $device->is_active || DahuaOrigin::normalize($device->snapshot_base_url) === null) {
                throw new UnexpectedValueException('Linked Dahua device is unavailable.');
            }

            $connection = $device;
        }

        $origin = $connection->snapshot_base_url;
        $username = $connection->snapshot_username;
        $password = $connection->snapshot_password;
        if ($origin === null || $origin === '' || $username === null || $username === '' || $password === null || $password === '') {
            throw new UnexpectedValueException('Camera snapshot connection is not configured.');
        }

        return $this->dahua->snapshot($origin, $username, $password, $channel);
    }
}
