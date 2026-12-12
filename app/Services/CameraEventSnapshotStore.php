<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class CameraEventSnapshotStore
{
    public function put(int $cameraEventId, string $jpeg): void
    {
        $stored = Storage::disk('local')->put($this->path($cameraEventId), $jpeg);

        if ($stored === false) {
            throw new RuntimeException('Unable to store the Camera event snapshot.');
        }
    }

    public function get(int $cameraEventId): string
    {
        $jpeg = Storage::disk('local')->get($this->path($cameraEventId));

        if (! is_string($jpeg)) {
            throw new RuntimeException('The Camera event snapshot is unavailable.');
        }

        return $jpeg;
    }

    public function delete(int $cameraEventId): bool
    {
        $path = $this->path($cameraEventId);
        $disk = Storage::disk('local');

        if ($disk->exists($path) && $disk->delete($path) === false) {
            Log::warning('Camera event snapshot cleanup failed', [
                'camera_event_id' => $cameraEventId,
            ]);

            return false;
        }

        return true;
    }

    /** @param Closure(): bool $callback */
    public function withCaptureLock(int $eventId, Closure $callback, bool $wait = true): bool
    {
        // Keep the lock files on the same shared local volume as the JPEGs.
        // Fixed slots bound the number of lock files and are never unlinked.
        $disk = Storage::disk('local');
        $directory = 'camera-event-capture-locks';
        $disk->makeDirectory($directory);
        $lock = @fopen($disk->path($directory . '/' . ($eventId % 64) . '.lock'), 'c');
        if ($lock === false) {
            throw new RuntimeException('Unable to open the camera event capture lock.');
        }

        try {
            if (! flock($lock, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
                if ($wait) {
                    throw new RuntimeException('Unable to acquire the camera event capture lock.');
                }

                return false;
            }

            return $callback();
        } finally {
            fclose($lock);
        }
    }

    public function path(int $cameraEventId): string
    {
        return "camera-event-snapshots/{$cameraEventId}.jpg";
    }
}
