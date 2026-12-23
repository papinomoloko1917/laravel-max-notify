<?php

namespace App\Services\CameraEvents\Images;

use App\Models\CameraEvent;
use App\Models\CameraEventImage;
use App\Services\CameraEventSnapshotStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FileAttributes;
use Throwable;

final readonly class CameraEventImageRetention
{
    public function __construct(private CameraEventImageStore $archive, private CameraEventSnapshotStore $snapshots) {}

    public function remove(int $eventId, bool $history, bool $wait = false): bool
    {
        try {
            return $this->snapshots->withCaptureLock($eventId, function () use ($eventId, $history): bool {
                $event = CameraEvent::query()->useWritePdo()->prunable()->find($eventId);
                if ($event === null) {
                    return false;
                }

                $deleteHistory = $history || $event->image_cleanup === 'history';
                // Commit intent before touching files so even a manual deletion is recoverable.
                if (CameraEvent::query()->prunable()->whereKey($eventId)->update([
                    'image_cleanup' => $deleteHistory ? 'history' : 'images',
                ]) !== 1) {
                    return false;
                }
                if (! $this->archive->deleteEvent($eventId) || ! $this->snapshots->delete($eventId)) {
                    Log::warning('Camera event image cleanup incomplete', ['camera_event_id' => $eventId]);

                    return false;
                }

                DB::transaction(function () use ($event, $deleteHistory): void {
                    // Remove the complete image lineage before cascading to observations.
                    $event->images()->delete();
                    if ($deleteHistory) {
                        $event->delete();

                        return;
                    }

                    CameraEvent::query()->whereKey($event->id)->update([
                        'image_cleanup' => null,
                        'images_removed_at' => DB::raw('CURRENT_TIMESTAMP'),
                    ]);
                });

                return true;
            }, wait: $wait);
        } catch (Throwable $exception) {
            Log::warning('Camera event image cleanup failed', ['camera_event_id' => $eventId, 'failure_type' => $exception::class]);

            return false;
        }
    }

    /** Return the number of unreferenced files found before optional deletion. */
    public function orphans(bool $dryRun): int
    {
        $count = 0;
        $disk = Storage::disk('local');
        // Keep traversal inside the private archive and ignore foreign filenames.
        if (is_link($disk->path(CameraEventImageStore::ROOT))) {
            return 0;
        }
        foreach ($disk->getDriver()->listContents(CameraEventImageStore::ROOT, true) as $entry) {
            if (! $entry instanceof FileAttributes
                || preg_match('~\Acamera-event-images/([1-9][0-9]*)/([a-z_]+)\.jpg(\.part)?\z~', $entry->path(), $parts) !== 1
                || ! isset(CameraEventImage::LABELS[$parts[2]])) {
                continue;
            }

            $id = filter_var($parts[1], FILTER_VALIDATE_INT);
            if ($id === false) {
                continue;
            }

            $kind = $parts[2];
            $partial = isset($parts[3]);
            $orphan = fn (): bool => $this->canRemoveOrphan($id, $kind, $partial);
            if (! $orphan()) {
                continue;
            }

            $count++;
            if (! $dryRun) {
                $this->snapshots->withCaptureLock($id, function () use ($id, $kind, $partial): bool {
                    if (! $this->canRemoveOrphan($id, $kind, $partial)) {
                        return false;
                    }
                    if (! $this->archive->deleteKind($id, $kind, published: ! $partial)) {
                        Log::warning('Camera event orphan cleanup failed', ['camera_event_id' => $id, 'kind' => $kind]);
                    }

                    return true;
                }, wait: false);
            }
        }

        return $count;
    }

    private function canRemoveOrphan(int $id, string $kind, bool $partial): bool
    {
        $event = CameraEvent::query()->useWritePdo()->find($id);
        if ($event !== null && (! in_array($event->status, CameraEvent::TERMINAL_STATUSES, true)
                || $event->ingestion_expires_at !== null)) {
            return false;
        }

        return $partial || ! CameraEventImage::query()->useWritePdo()->where('camera_event_id', $id)->where('kind', $kind)->exists();
    }
}
