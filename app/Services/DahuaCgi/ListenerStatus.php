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

    /** @param array<string,int> $counts */
    public static function metrics(int $id, array $counts, ?int $heartbeat, ?string $error): void
    {
        try {
            $path = Storage::disk('local')->path("dahua-listener/$id.metrics");
            $json = json_encode(compact('counts', 'heartbeat', 'error'), JSON_THROW_ON_ERROR);
            if (! is_link($path . '.part') && @file_put_contents($path . '.part', $json, LOCK_EX) === strlen($json)) {
                @rename($path . '.part', $path);
            }
        } catch (Throwable) {
        }
    }

    /** @return array{state:string,heartbeat:?int,accepted:int,reconnect:int,errors:int,error:?string} */
    public static function summary(int $id): array
    {
        $disk = Storage::disk('local');
        $file = $disk->path("dahua-listener/$id.metrics");
        $data = json_decode(is_link($file) ? '' : (string) @file_get_contents($file, false, null, 0, 2048), true);
        $counts = (array) ($data['counts'] ?? []);
        $error = $data['error'] ?? null;
        $state = self::read($id);
        if ($state === null && is_file($disk->path(self::path($id)))) {
            $state = self::hasOwner($id) ? 'stale' : 'stopped';
        }

        return ['state' => $state ?? 'unknown', 'heartbeat' => isset($data['heartbeat']) ? (int) $data['heartbeat'] : null,
            'accepted' => (int) ($counts['accepted'] ?? 0), 'reconnect' => (int) ($counts['reconnect'] ?? 0),
            'errors' => array_sum(array_map('intval', array_intersect_key($counts, array_flip(['invalid', 'conflict', 'unavailable', 'malformed', 'dropped'])))),
            'error' => is_string($error) && preg_match('/^(cgi|jpeg)_[a-z_]{1,60}$/D', $error) ? $error : null];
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
