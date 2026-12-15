<?php

namespace App\Services\CameraEvents\Images;

use App\Models\CameraEvent;
use App\Models\CameraEventImage;
use App\Services\CameraEventSnapshotStore;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final readonly class CameraEventImageProcessor
{
    public function __construct(
        private CameraEventImageStore $archive,
        private CameraEventImageValidator $validator,
        private CameraEventImageCropper $cropper,
        private CameraEventImageComposer $composer,
        private CameraEventSnapshotStore $snapshots,
    ) {}

    public function prepare(CameraEvent $event): string
    {
        $jpeg = null;
        $this->snapshots->withCaptureLock($event->id, function () use ($event, &$jpeg): bool {
            $jpeg = $this->prepareUnderLock($event);

            return true;
        });

        return $jpeg ?? throw new RuntimeException('event_image_unavailable');
    }

    private function prepareUnderLock(CameraEvent $event): string
    {
        $selected = $event->images()->where('selected_for_max', true)->first();
        if ($selected !== null) {
            return $this->archive->read($selected);
        }

        $frames = [];
        foreach ($event->images()->where('validation_status', 'valid')->whereIn('kind', ['overview', 'normalized_overview', 'target', 'fallback_snapshot', 'normalized_snapshot'])->with('observation')->get() as $image) {
            try {
                $frames[$image->kind] = [$image, $this->archive->read($image)];
            } catch (RuntimeException $exception) {
                $this->recordFallback($event, 'archive_read', $exception);
            }
        }

        if ($frames === []) {
            throw new RuntimeException('event_image_unavailable');
        }

        [$first, $jpeg] = $frames['normalized_overview'] ?? $frames['overview'] ?? $frames['target'] ?? $frames['normalized_snapshot'] ?? reset($frames);
        $panels = [$this->panel($first, $jpeg)];
        $second = null;
        $observation = $first->observation;
        if (in_array($first->kind, ['overview', 'normalized_overview'], true) && $observation !== null) {
            if (isset($frames['target']) && $frames['target'][0]->camera_event_observation_id === $observation->id) {
                [$second, $target] = $frames['target'];
                $panels[] = $this->panel($second, $target);
            } elseif ($first->kind === 'overview' && ! isset($frames['target'])) {
                try {
                    $crop = $this->cropper->crop($first, $observation, $jpeg);
                    if ($crop !== null) {
                        $bytes = $this->composer->encode($crop, ImagePolicy::limit('jpeg_quality'), ImagePolicy::limit('max_input_bytes'));
                        unset($crop);
                        if ($bytes !== null) {
                            $second = $this->persist($event, 'digital_crop', $bytes, $first);
                            $panels[] = $this->panel($second, $bytes);
                        }
                    }
                } catch (RuntimeException $exception) {
                    $this->recordFallback($event, 'crop', $exception);
                }
            }
        }

        $time = $observation->occurred_at ?? $observation?->received_at;
        $caption = $time === null ? '' : ($observation?->occurred_at === null ? 'Получено ' : 'Время устройства ')
            . $time->setTimezone((string) config('app.timezone'))->format('d.m.Y H:i:s');

        try {
            $result = $this->composer->compose($panels, $caption);
        } catch (RuntimeException $exception) {
            $this->recordFallback($event, 'composition', $exception);
            if ($second !== null) {
                try {
                    $result = $this->composer->compose([$panels[0]], $caption);
                    $second = null;
                } catch (RuntimeException $singleFailure) {
                    $this->recordFallback($event, 'single_composition', $singleFailure);
                }
            }
            if (! isset($result)) {
                // Check the upload bounds before choosing an original as the last resort.
                foreach ([$frames['normalized_overview'] ?? $frames['overview'] ?? null, $frames['target'] ?? null, $frames['normalized_snapshot'] ?? $frames['fallback_snapshot'] ?? null] as $candidate) {
                    if ($candidate === null) {
                        continue;
                    }
                    try {
                        $this->validator->validate($candidate[1], output: true);
                        $candidate[0]->update(['selected_for_max' => true]);

                        return $candidate[1];
                    } catch (RuntimeException) {
                        continue;
                    }
                }

                throw new RuntimeException('event_image_output_unavailable');
            }
        }

        $this->persist($event, 'composite', $result, $first, $second, selected: true);

        return $result;
    }

    /** @return array{kind: string, width: int, height: int, bytes: string} */
    private function panel(CameraEventImage $image, string $bytes): array
    {
        return ['kind' => $image->kind, 'width' => $image->width, 'height' => $image->height, 'bytes' => $bytes];
    }

    private function persist(CameraEvent $event, string $kind, string $bytes, CameraEventImage $parent, ?CameraEventImage $secondary = null, bool $selected = false): CameraEventImage
    {
        $existing = $event->images()->where('kind', $kind)->first();
        if ($existing !== null) {
            if ($existing->sha256 === hash('sha256', $bytes)) {
                return $existing;
            }

            throw new RuntimeException('image_derivative_exists');
        }

        $info = $kind === 'composite'
            ? $this->validator->inspect($bytes, output: true)
            : $this->validator->validate($bytes);
        $path = $this->archive->publish($event->id, $kind, $bytes, $info);

        return $event->images()->create($info + [
            'kind' => $kind, 'storage_path' => $path,
            'camera_event_observation_id' => $parent->camera_event_observation_id,
            'parent_image_id' => $parent->id,
            'secondary_image_id' => $secondary?->id,
            'selected_for_max' => $selected,
        ]);
    }

    private function recordFallback(CameraEvent $event, string $stage, Throwable $exception): void
    {
        Log::warning('Camera event image fallback', [
            'camera_event_id' => $event->id, 'stage' => $stage, 'failure_type' => $exception::class,
        ]);
    }
}
