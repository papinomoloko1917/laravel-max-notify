<?php

namespace App\Services\CameraEvents;

use App\Jobs\ProcessCameraEvent;
use App\Models\Camera;
use App\Models\CameraEvent;
use App\Models\CameraEventObservation;
use App\Models\CameraEventSource;
use App\Models\DahuaDevice;
use App\Services\CameraEvents\Images\CameraEventImages;
use App\Services\CameraEvents\Images\CameraEventImageStore;
use App\Services\CameraEvents\Images\CameraEventImageValidator;
use App\Services\CameraEvents\Images\DahuaJpegNormalizer;
use App\Services\CameraEvents\Images\VerifiedDahuaJpeg;
use App\Services\CameraEventSnapshotStore;
use App\Services\DahuaClient;
use App\Services\DahuaOrigin;
use App\Services\MaxDelivery\DeliveryLedger;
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
        private DahuaJpegNormalizer $normalizer,
    ) {}

    public function capture(Camera $camera, CameraEvent $event, CameraEventObservation $observation, CameraEventImages $images, CameraEventSource $source): IngestionResult
    {
        try {
            $metadata = $observation->metadata ?? [];
            $frames = [];
            foreach (['overview' => $images->overview, 'target' => $images->target] as $kind => $bytes) {
                if ($bytes === null) {
                    continue;
                }

                try {
                    $frames[$kind] = $this->normalizer->verify($bytes, $kind === 'overview' ? $source->jpeg_profile : null, requireStructure: $source->transport === 'cgi');
                } catch (UnexpectedValueException $exception) {
                    if ($source->transport === 'cgi') {
                        throw $exception;
                    }

                    $metadata['image_rejections'][$kind] = $exception->getMessage();
                    Log::warning('Camera event image rejected', [
                        'camera_event_id' => $event->id, 'kind' => $kind, 'reason' => $exception->getMessage(),
                    ]);
                }
            }

            if ($frames === []) {
                $frames['fallback_snapshot'] = $this->fetchSnapshot($camera, $event->channel);
            }

            if ($source->transport === 'cgi') {
                $metadata['cgi_images'] = [
                    'overview_correction' => ($frames['overview'] ?? null)?->correctionProfile,
                    'original_target' => isset($frames['target']),
                ];
            }

            $finalized = $this->snapshots->withCaptureLock($event->id, function () use ($camera, $event, $observation, $frames, $metadata): bool {
                $current = CameraEvent::query()->useWritePdo()->find($event->id);
                if (! $this->ownsCapture($current)) {
                    return false;
                }

                $records = [];
                foreach ($frames as $kind => $frame) {
                    $original = $frame->correctionProfile === null ? $frame->info : $this->validator->inspect($frame->original);
                    $records[$kind] = $original + [
                        'kind' => $kind,
                        'camera_event_observation_id' => $observation->id,
                        'validation_status' => $frame->correctionProfile === null ? 'valid' : 'quarantined',
                        'correction_profile' => $frame->correctionProfile,
                        'storage_path' => $this->archive->publish($event->id, $kind, $frame->original, $original),
                    ];
                    if ($frame->correctionProfile !== null) {
                        $derived = $kind === 'overview' ? 'normalized_overview' : 'normalized_snapshot';
                        $records[$derived] = $frame->info + [
                            'kind' => $derived,
                            'camera_event_observation_id' => $observation->id,
                            'correction_profile' => $frame->correctionProfile,
                            'storage_path' => $this->archive->publish($event->id, $derived, $frame->bytes, $frame->info),
                        ];
                    }
                }

                return DB::transaction(function () use ($camera, $event, $observation, $records, $metadata): bool {
                    $current = CameraEvent::query()->lockForUpdate()->find($event->id);
                    if ($current === null || ! $this->ownsCapture($current)) {
                        return false;
                    }

                    $ids = [];
                    foreach ($records as $kind => $record) {
                        $parent = match ($kind) {
                            'normalized_overview' => $ids['overview'] ?? throw new RuntimeException('overview_parent_missing'),
                            'normalized_snapshot' => $ids['fallback_snapshot'] ?? throw new RuntimeException('snapshot_parent_missing'),
                            default => null,
                        };
                        $ids[$kind] = $current->images()->create($record + ['parent_image_id' => $parent])->id;
                    }
                    if ($metadata !== $observation->metadata) {
                        $observation->update(['metadata' => $metadata]);
                    }
                    DeliveryLedger::snapshot($current);
                    $current->update(['ingestion_status' => 'queued', 'ingestion_expires_at' => null]);

                    $queue = Queue::connection('database');
                    $supported = $queue instanceof DatabaseQueue && $queue->getDatabase() === DB::connection();
                    if (! $supported && ! ($queue instanceof QueueFake && app()->runningUnitTests())) {
                        throw new RuntimeException('Camera events require a database queue on the journal connection.');
                    }

                    $jobId = $queue->push((new ProcessCameraEvent($camera->id, $event->channel, $event->id))
                        ->onConnection('database')
                        ->onQueue('default')
                        ->beforeCommit());
                    if (is_numeric($jobId)) {
                        $current->forceFill(['delivery_job_id' => (int) $jobId])->save();
                    }

                    return true;
                });
            });

            if ($finalized) {
                return IngestionResult::Accepted;
            }

            $this->fail($event->id, 'capture_expired');
        } catch (Throwable $exception) {
            $this->fail($event->id, $exception::class);
            Log::error($source->transport === 'cgi' ? 'Dahua CGI event image capture failed' : 'Dahua webhook snapshot capture failed', [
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

    private function fetchSnapshot(Camera $camera, int $channel): VerifiedDahuaJpeg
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

        return $this->dahua->snapshotResult($origin, $username, $password, $channel, $connection instanceof DahuaDevice ? $connection->snapshot_jpeg_profile : null);
    }
}
