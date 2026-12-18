<?php

namespace App\Services\DahuaCgi;

use Illuminate\Support\Facades\Storage;
use Throwable;

final class ListenerStatus
{
    public static function store(int $sourceId, string $status): void
    {
        try {
            $path = Storage::disk('local')->path(self::path($sourceId));
            $temporary = $path . '.part';
            if (! is_link($path) && ! is_link($temporary)
                && @file_put_contents($temporary, $status, LOCK_EX) === strlen($status)) {
                @rename($temporary, $path);
            }
        } catch (Throwable) {
            // Diagnostics do not affect the subscription.
        }
    }

    public static function read(int $sourceId): ?string
    {
        $path = Storage::disk('local')->path(self::path($sourceId));
        clearstatcache(true, $path);
        $file = is_link($path) ? false : @fopen($path, 'r');
        if ($file === false) {
            return null;
        }
        try {
            // Read the timestamp and contents from the same atomic publication.
            $metadata = fstat($file);
            $status = stream_get_contents($file, 64);
        } finally {
            fclose($file);
        }
        $age = $metadata === false ? -1 : time() - $metadata['mtime'];
        if ($age < 0 || $age >= 25 || ! in_array($status, ['connecting', 'connected', 'disconnected', 'authentication_failed'], true)) {
            return null;
        }
        if (in_array($status, ['connecting', 'connected'], true) && ! self::hasOwner($sourceId)) {
            return null;
        }

        return $status;
    }

    private static function hasOwner(int $sourceId): bool
    {
        $path = Storage::disk('local')->path(self::lockPath($sourceId));
        $lock = is_link($path) ? false : @fopen($path, 'r');
        if ($lock === false) {
            return false;
        }
        try {
            // An exited process releases its exclusive lock even after SIGKILL.
            return ! flock($lock, LOCK_SH | LOCK_NB, $wouldBlock) && $wouldBlock === 1;
        } finally {
            fclose($lock);
        }
    }

    public static function lockPath(int $sourceId): string
    {
        return "dahua-listener/{$sourceId}.lock";
    }

    private static function path(int $sourceId): string
    {
        return "dahua-listener/{$sourceId}.status";
    }
}
