<?php

namespace App\Services\CameraEvents;

use App\Jobs\ProcessCameraEvent;
use App\Models\Camera;
use App\Models\CameraEvent;
use App\Models\CameraEventObservation;
use App\Services\CameraEvents\Images\CameraEventImages;
use App\Services\CameraEvents\Images\CameraEventImageStore;
use App\Services\CameraEvents\Images\CameraEventImageValidator;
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
        private CameraEventImageStore $archive,
        private CameraEventImageValidator $validator,
    ) {}

    public function capture(Camera $camera, CameraEvent $event, CameraEventObservation $observation, CameraEventImages $images): IngestionResult
    {
        try {
            $metadata = $observation->metadata ?? [];
            $frames = [];
            foreach (['overview' => $images->overview, 'target' => $images->target] as $kind => $bytes) {
                if ($bytes === null) {
                    continue;
                }

                try {
                    $frames[$kind] = [$bytes, $this->validator->validate($bytes)];
                } catch (UnexpectedValueException $exception) {
                    $metadata['image_rejections'][$kind] = $exception->getMessage();
                    Log::warning('Camera event image rejected', [
                        'camera_event_id' => $event->id, 'kind' => $kind, 'reason' => $exception->getMessage(),
                    ]);
                }
            }

            if ($frames === []) {
                $jpeg = $this->fetchSnapshot($camera, $event->channel);
                // DahuaClient already completed strict decoding and freed the raster.
                $frames['fallback_snapshot'] = [$jpeg, $this->validator->inspect($jpeg)];
            }

            $finalized = $this->snapshots->withCaptureLock($event->id, function () use ($camera, $event, $observation, $frames, $metadata): bool {
                $current = CameraEvent::query()->useWritePdo()->find($event->id);
                if (! $this->ownsCapture($current)) {
                    return false;
                }

                $records = [];
                foreach ($frames as $kind => [$bytes, $info]) {
                    $records[] = $info + [
                        'kind' => $kind,
                        'camera_event_observation_id' => $observation->id,
                        'storage_path' => $this->archive->publish($event->id, $kind, $bytes, $info),
                    ];
                }

                return DB::transaction(function () use ($camera, $event, $observation, $records, $metadata): bool {
                    $current = CameraEvent::query()->lockForUpdate()->find($event->id);
                    if ($current === null || ! $this->ownsCapture($current)) {
                        return false;
                    }

                    $current->images()->createMany($records);
                    if ($metadata !== $observation->metadata) {
                        $observation->update(['metadata' => $metadata]);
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

                if (! $cleanup || ! $this->archive->deleteEvent($eventId) || ! $this->snapshots->delete($eventId)) {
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
