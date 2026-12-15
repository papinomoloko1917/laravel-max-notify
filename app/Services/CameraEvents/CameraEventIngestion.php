<?php

namespace App\Services\CameraEvents;

use App\Models\Camera;
use App\Models\CameraEvent;
use App\Models\CameraEventObservation;
use App\Models\CameraEventSource;
use App\Services\CameraEvents\Images\CameraEventImages;
use App\Services\CameraEvents\Images\ImagePolicy;
use App\Services\DahuaCgi\SourceRoute;
use App\Services\NotificationWindow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final readonly class CameraEventIngestion
{
    public function __construct(private CameraEventCapture $capture) {}

    /**
     * The caller resolves the registered source and supplies a server-side receipt time.
     *
     * @param  array<string, mixed>  $input
     */
    public function ingest(
        int $sourceId,
        array $input,
        CarbonImmutable $receivedAt,
        ?int $expectedCameraId = null,
        ?string $jpeg = null,
        ?CameraEventImages $images = null,
        ?string $cgiConfiguration = null,
    ): IngestionResult {
        if ($jpeg !== null && $images !== null) {
            return IngestionResult::Invalid;
        }
        $images ??= new CameraEventImages(overview: $jpeg);

        try {
            if (strlen($images->overview ?? '') + strlen($images->target ?? '') > ImagePolicy::limit('max_total_input_bytes')) {
                return IngestionResult::Invalid;
            }

            $reservation = DB::transaction(
                fn () => $this->reserve($sourceId, $input, $receivedAt, $expectedCameraId, $images, $cgiConfiguration),
            );
        } catch (ValidationException) {
            return IngestionResult::Invalid;
        } catch (Throwable $exception) {
            Log::error('Camera event reservation failed', [
                'camera_event_source_id' => $sourceId,
                'failure_type' => $exception::class,
            ]);

            return IngestionResult::Unavailable;
        }

        if ($reservation instanceof IngestionResult) {
            return $reservation;
        }

        [$camera, $event, $observation, $source] = $reservation;

        return $this->capture->capture($camera, $event, $observation, $images, $source);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{Camera, CameraEvent, CameraEventObservation, CameraEventSource}|IngestionResult
     */
    private function reserve(
        int $sourceId,
        array $input,
        CarbonImmutable $receivedAt,
        ?int $expectedCameraId,
        CameraEventImages $images,
        ?string $cgiConfiguration,
    ): array|IngestionResult {
        $cameraId = CameraEventSource::query()->whereKey($sourceId)->first(['camera_id'])?->camera_id;
        if ($cameraId === null || ($expectedCameraId !== null && $cameraId !== $expectedCameraId)) {
            return IngestionResult::Invalid;
        }

        // Lock in camera → source order, matching the channel synchronization trigger.
        $camera = Camera::query()->lockForUpdate()->find($cameraId);
        $source = CameraEventSource::query()->where('camera_id', $cameraId)->sharedLock()->find($sourceId);
        if ($camera === null || $source === null) {
            return IngestionResult::Invalid;
        }

        if (! $camera->is_active || ! $source->is_active || $source->mode !== 'active') {
            return IngestionResult::Invalid;
        }

        if ($source->transport === 'cgi') {
            $source->setRelation('dahuaDevice', $source->dahuaDevice()->sharedLock()->first());
            if ($cgiConfiguration === null || ! hash_equals(SourceRoute::signature($source), $cgiConfiguration)
                || ! $source->dahuaDevice?->is_active || $images->overview === null
                || ($source->image_layout === 'ranged') !== ($images->target !== null)
                || ($input['source_rule_code'] ?? null) !== $source->rule_code
                || isset($input['bounding_box']) || $images->boxOverviewSha256 !== null) {
                return IngestionResult::Invalid;
            }
        }

        $legacy = $source->transport === 'legacy_webhook';
        if ($legacy && ($images->overview !== null || $images->target !== null || $images->boxOverviewSha256 !== null)) {
            return IngestionResult::Invalid;
        }
        $normalized = NormalizedCameraEvent::from($input, $receivedAt, $legacy, $images);

        $fingerprint = null;
        if ($normalized->requestId !== null) {
            $fingerprint = $normalized->fingerprint($images);
            $previous = $source->observations()->with('cameraEvent')->where('request_id', $normalized->requestId)->first();
            if ($previous !== null) {
                if ($previous->request_fingerprint !== $fingerprint) {
                    return IngestionResult::Conflict;
                }

                return $previous->cameraEvent?->ingestion_status === 'failed'
                    ? IngestionResult::Unavailable : IngestionResult::Ignored;
            }
        }

        if ($source->dahua_device_id !== null && ! $source->dahuaDevice()->where('is_active', true)->exists()) {
            return IngestionResult::Invalid;
        }

        $sourceChannel = $legacy ? $camera->channel : $source->source_channel;
        if (($sourceChannel !== null && $sourceChannel !== $normalized->channel) || ($legacy && $normalized->channel === null)) {
            return IngestionResult::Invalid;
        }

        $snapshotChannel = $legacy ? $normalized->channel : $camera->channel;
        if ($snapshotChannel === null || $snapshotChannel < 1) {
            return IngestionResult::Invalid;
        }

        $rule = $camera->rules()->where('code', $normalized->rule)->first();
        if (! $legacy && $rule === null) {
            return IngestionResult::Invalid;
        }

        $window = new NotificationWindow($camera->notify_from, $camera->notify_until);
        if (! $window->allows($normalized->receivedAt->setTimezone((string) config('app.timezone')))) {
            return IngestionResult::Ignored;
        }

        if ($legacy && ! $this->claimLegacy($sourceId, $snapshotChannel, $normalized->rule)) {
            return IngestionResult::Ignored;
        }

        // A request replay is handled above. A new observation gets its own event
        // until a transport provides an explicit, verified correlation contract.
        $event = CameraEvent::create([
            'camera_id' => $camera->id,
            'camera_name' => $camera->name,
            'channel' => $snapshotChannel,
            'rule' => $normalized->rule,
            'rule_title' => $rule->title ?? $normalized->rule,
            'ingestion_status' => 'capturing',
            'uses_image_archive' => true,
            'ingestion_expires_at' => CarbonImmutable::now()->addSeconds(max(60, (int) config('services.dahua.timeout') + 30)),
        ]);

        $observation = $event->observations()->create($normalized->observation + [
            'camera_event_source_id' => $source->id,
            'source_name' => $source->name,
            'transport' => $source->transport,
            'analytics_origin' => $source->analytics_origin,
            'received_at' => $normalized->receivedAt->utc(),
            'request_id' => $normalized->requestId,
            'request_fingerprint' => $fingerprint,
        ]);

        if ($legacy) {
            DB::table('camera_event_legacy_claims')->where([
                'camera_event_source_id' => $source->id,
                'channel' => $snapshotChannel,
                'rule' => $normalized->rule,
            ])->update(['camera_event_id' => $event->id]);
        }

        return [$camera, $event, $observation, $source];
    }

    private function claimLegacy(int $sourceId, int $channel, string $rule): bool
    {
        $now = CarbonImmutable::now()->utc();

        return DB::affectingStatement(<<<'SQL'
            INSERT INTO camera_event_legacy_claims (camera_event_source_id, channel, rule, expires_at)
            VALUES (?, ?, ?, ?)
            ON CONFLICT (camera_event_source_id, channel, rule) DO UPDATE
                SET expires_at = EXCLUDED.expires_at, camera_event_id = NULL
                WHERE camera_event_legacy_claims.expires_at <= ?
            SQL, [$sourceId, $channel, $rule, $now->addSeconds(5)->format('Y-m-d H:i:s.uP'), $now->format('Y-m-d H:i:s.uP')]) === 1;
    }
}
