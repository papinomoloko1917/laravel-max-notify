<?php

namespace App\Jobs;

use App\Models\Camera;
use App\Models\CameraEvent;
use App\Services\CameraEvents\Images\CameraEventImageComposer;
use App\Services\CameraEvents\Images\CameraEventImageValidator;
use App\Services\CameraEventSnapshotStore;
use App\Services\MaxClient;
use App\Services\MaxDelivery\DeliveryProcessor;
use App\Services\MaxNotificationMessage;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Throwable;

class ProcessCameraEvent implements ShouldQueue
{
    use Queueable;

    public int $timeout = 80;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public int $cameraId,
        public int $channel,
        public int $cameraEventId,
    ) {
        //
    }

    /**
     * Execute the job.
     */
    public function handle(
        CameraEventSnapshotStore $snapshotStore,
        MaxClient $maxClient,
        MaxNotificationMessage $notificationMessage,
    ): void {
        $cameraEvent = CameraEvent::find($this->cameraEventId);
        if ($cameraEvent?->status !== 'pending' && $cameraEvent !== null) {
            if (! $cameraEvent->uses_image_archive && $cameraEvent->camera_id === null) {
                $snapshotStore->delete($cameraEvent->id);
            }

            return;
        }
        if ($cameraEvent?->uses_image_archive) {
            try {
                app(DeliveryProcessor::class)->process($cameraEvent, $this->cameraId, $maxClient, $notificationMessage);
            } catch (\RuntimeException $error) {
                if ($error->getMessage() !== 'delivery_claim_lost' || ! CameraEvent::whereKey($cameraEvent->id)->whereNull('camera_id')->whereIn('status', CameraEvent::TERMINAL_STATUSES)->exists()) {
                    throw $error;
                }
            }

            return;
        }

        // Old snapshots are single-use. A duplicate must not delete the owner's file.
        if ($cameraEvent && ! CameraEvent::whereKey($cameraEvent->id)->where('status', 'pending')
            ->whereNull('delivery_owner')->where('recipients_total', 0)->where('recipients_sent', 0)
            ->update(['delivery_owner' => (string) Str::uuid()])) {
            return;
        }

        // Compatibility only for the pre-archive queue format.
        try {
            if ($cameraEvent === null) {
                throw (new ModelNotFoundException)->setModel(CameraEvent::class, $this->cameraEventId);
            }
            $this->process($cameraEvent, $snapshotStore, $maxClient, $notificationMessage);
        } catch (RequestException $exception) {
            // Keep the HTTP status in queue diagnostics without response contents or an upload URL.
            throw new RequestException(new Response(new PsrResponse($exception->response->status())));
        } catch (ConnectionException) {
            throw new ConnectionException('MAX connection failed.');
        } finally {
            if ($cameraEvent?->uses_image_archive !== true) {
                $snapshotStore->delete($this->cameraEventId);
            }
        }
    }

    private function process(
        CameraEvent $cameraEvent,
        CameraEventSnapshotStore $snapshotStore,
        MaxClient $maxClient,
        MaxNotificationMessage $notificationMessage,
    ): void {
        $camera = Camera::query()
            ->with(['clients' => fn ($query) => $query->where('clients.is_active', true)->where('camera_client.after_event_id', '<', $cameraEvent->id)])
            ->whereKey($this->cameraId)
            ->first();

        if ($camera === null) {
            $cameraEvent->update([
                'status' => 'skipped',
                'failure_type' => 'camera_missing',
                'processed_at' => now(),
            ]);

            return;
        }

        if ($camera->is_active === false) {
            $cameraEvent->update([
                'status' => 'skipped',
                'failure_type' => 'camera_inactive',
                'processed_at' => now(),
            ]);

            return;
        }

        $clients = $camera->clients;

        if ($clients->isEmpty()) {
            $cameraEvent->update([
                'status' => 'skipped',
                'failure_type' => 'no_recipients',
                'processed_at' => now(),
            ]);

            return;
        }

        $cameraEvent->update(['recipients_total' => $clients->count()]);

        $jpeg = $snapshotStore->get($this->cameraEventId);
        $info = app(CameraEventImageValidator::class)->validate($jpeg);
        if ($info['width'] > 7680 || $info['height'] > 7680) {
            $jpeg = app(CameraEventImageComposer::class)->compose([[
                'kind' => 'fallback_snapshot', 'width' => $info['width'], 'height' => $info['height'], 'bytes' => $jpeg,
            ]], '');
        }

        $uploadUrl = $maxClient->createImageUploadUrl();

        $mediaToken = $maxClient->uploadImage($uploadUrl, $jpeg);

        $notificationText = $notificationMessage->format($cameraEvent);

        $i = 0;

        foreach ($clients as $client) {
            if (! Camera::whereKey($camera->id)->where('is_active', true)->whereHas('clients', fn ($q) => $q->where('clients.id', $client->id)->where('clients.is_active', true)->where('clients.max_chat_id', $client->max_chat_id)->where('camera_client.id', $client->getRelation('pivot')->id))->exists()) {
                $cameraEvent->refresh();
                if ($cameraEvent->status === 'pending') {
                    $cameraEvent->update(['status' => 'skipped', 'failure_type' => 'recipient_changed', 'processed_at' => now()]);
                }

                return;
            }
            $maxClient->sendImageMessage(
                $client->max_chat_id,
                $mediaToken,
                $notificationText,
            );

            if (! CameraEvent::whereKey($cameraEvent->id)->where('status', 'pending')->update(['recipients_sent' => ++$i])) {
                return;
            }
        }

        CameraEvent::whereKey($cameraEvent->id)->where('status', 'pending')->update([
            'status' => 'completed',
            'failure_type' => null,
            'processed_at' => now(),
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        $cameraEvent = CameraEvent::find($this->cameraEventId);

        if ($cameraEvent?->uses_image_archive || ($cameraEvent && $cameraEvent->status !== 'pending')) {
            return;
        }
        if ($cameraEvent?->uses_image_archive !== true) {
            app(CameraEventSnapshotStore::class)->delete($this->cameraEventId);
        }

        if ($cameraEvent === null) {
            return;
        }

        $cameraEvent->update([
            'status' => 'failed',
            'failure_type' => $exception === null ? 'unknown' : $exception::class,
            'processed_at' => now(),
        ]);
    }
}
