<?php

namespace App\Console\Commands;

use App\Models\CameraEventImage;
use App\Services\CameraEvents\Images\CameraEventImageRetention;
use App\Services\CameraEvents\Images\CameraEventImageStore;
use App\Services\CameraEvents\Images\ImagePolicy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class CameraEventImageStats extends Command
{
    protected $signature = 'camera-event-images:stats';

    protected $description = 'Report private JPEG archive counts and available space';

    public function handle(CameraEventImageStore $store, CameraEventImageRetention $retention): int
    {
        $counts = array_fill_keys(array_keys(CameraEventImage::LABELS), 0);
        $bytes = $missing = $quarantined = $quarantineBytes = 0;
        CameraEventImage::query()->eachById(function (CameraEventImage $image) use ($store, &$counts, &$bytes, &$missing, &$quarantined, &$quarantineBytes): void {
            $counts[$image->kind]++;
            $bytes += $image->size_bytes;
            if ($image->validation_status === 'quarantined') {
                $quarantined++;
                $quarantineBytes += $image->size_bytes;
            }
            if (! $store->exists($image)) {
                $missing++;
            }
        });

        $this->table(['Kind', 'Images'], collect($counts)->map(fn (int $count, string $kind): array => [$kind, $count])->values()->all());
        $this->line('Events with images: ' . CameraEventImage::query()->distinct()->count('camera_event_id'));
        $this->line("Total bytes: {$bytes}");
        $this->line("Quarantined images: {$quarantined}, bytes: {$quarantineBytes}");
        $this->line("Missing files: {$missing}");
        $this->line('Unreferenced archive files: ' . $retention->orphans(dryRun: true));
        $this->line('Image retention days: ' . ImagePolicy::limit('retention_days'));
        $free = @disk_free_space(Storage::disk('local')->path(''));
        if ($free !== false) {
            $this->line('Available filesystem bytes: ' . (int) $free);
        }

        return self::SUCCESS;
    }
}
