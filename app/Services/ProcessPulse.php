<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;
use Throwable;

final class ProcessPulse
{
    public static function beat(string $name): void
    {
        try {
            $file = Storage::disk('local')->path("monitor-$name");
            clearstatcache(true, $file);
            if (! is_link($file) && (! is_file($file) || time() - (int) @filemtime($file) >= 10)) {
                @touch($file);
            }
        } catch (Throwable) {
            // Monitoring must never interrupt jobs.
        }
    }

    /** @return array{string,string} */
    public static function status(string $name, int $ttl): array
    {
        $file = Storage::disk('local')->path("monitor-$name");
        clearstatcache(true, $file);
        $at = is_link($file) ? false : @filemtime($file);
        if (! $at) {
            return ['unknown', 'Отметки нет'];
        }
        $age = time() - $at;

        return [$age >= 0 && $age < $ttl ? 'ok' : 'stale', now()->setTimestamp($at)->format('d.m H:i:s')];
    }
}
