<?php

namespace App\Services\CameraEvents\Images;

use App\Models\CameraEventImage;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class CameraEventImageStore
{
    public const string ROOT = 'camera-event-images';

    public function path(int $eventId, string $kind): string
    {
        if ($eventId < 1 || ! isset(CameraEventImage::LABELS[$kind])) {
            throw new RuntimeException('image_storage_identity');
        }

        return self::ROOT . "/{$eventId}/{$kind}.jpg";
    }

    /**
     * The caller holds the event's file lock through metadata commit.
     *
     * @param  array{width: int, height: int, size_bytes: int, sha256: string}  $info
     */
    public function publish(int $eventId, string $kind, string $bytes, array $info): string
    {
        $path = $this->path($eventId, $kind);
        $disk = Storage::disk('local');
        $this->verifyDirectory($path);
        $disk->makeDirectory(dirname($path));
        $target = $disk->path($path);
        $temporary = $target . '.part';
        if (is_link($target) || is_link($temporary)) {
            throw new RuntimeException('image_storage_link');
        }

        try {
            if (@file_put_contents($temporary, $bytes) !== $info['size_bytes']
                || ! @chmod($temporary, 0600)
                || @hash_file('sha256', $temporary) !== $info['sha256']
                || ! @rename($temporary, $target)) {
                throw new RuntimeException('image_storage_write');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }

        return $path;
    }

    public function exists(CameraEventImage $image): bool
    {
        $path = $this->checkedPath($image);
        $file = Storage::disk('local')->path($path);

        return ! is_link($file) && is_file($file);
    }

    public function read(CameraEventImage $image): string
    {
        if ($image->validation_status === 'quarantined') {
            throw new RuntimeException('image_quarantined');
        }

        $path = $this->checkedPath($image);
        $file = Storage::disk('local')->path($path);
        $handle = is_link($file) ? false : @fopen($file, 'rb');
        if ($handle === false) {
            throw new RuntimeException('image_storage_missing');
        }

        try {
            $limit = max(ImagePolicy::limit('max_input_bytes'), ImagePolicy::limit('output_max_bytes'));
            $bytes = stream_get_contents($handle, $limit + 1);
            if ($bytes === false || strlen($bytes) > $limit || strlen($bytes) !== $image->size_bytes
                || hash('sha256', $bytes) !== $image->sha256) {
                throw new RuntimeException('image_storage_integrity');
            }

            return $bytes;
        } finally {
            fclose($handle);
        }
    }

    public function deleteKind(int $eventId, string $kind, bool $published = true): bool
    {
        $path = $this->path($eventId, $kind);
        $this->verifyDirectory($path);
        $disk = Storage::disk('local');
        $files = [$disk->path($path . '.part')];
        if ($published) {
            $files[] = $disk->path($path);
        }

        foreach ($files as $file) {
            if ((file_exists($file) || is_link($file)) && ! @unlink($file)) {
                return false;
            }
        }

        return true;
    }

    public function deleteEvent(int $eventId): bool
    {
        foreach (array_keys(CameraEventImage::LABELS) as $kind) {
            if (! $this->deleteKind($eventId, $kind)) {
                return false;
            }
        }

        @rmdir(Storage::disk('local')->path(self::ROOT . '/' . $eventId));

        return true;
    }

    private function checkedPath(CameraEventImage $image): string
    {
        $path = $this->path($image->camera_event_id, $image->kind);
        if ($path !== $image->storage_path) {
            throw new RuntimeException('image_storage_path');
        }
        $this->verifyDirectory($path);

        return $path;
    }

    private function verifyDirectory(string $path): void
    {
        $disk = Storage::disk('local');
        if (is_link($disk->path(self::ROOT)) || is_link($disk->path(dirname($path)))) {
            throw new RuntimeException('image_storage_directory');
        }
    }
}
