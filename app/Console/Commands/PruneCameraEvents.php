<?php

namespace App\Console\Commands;

use App\Models\CameraEvent;
use App\Services\CameraEvents\Images\CameraEventImageRetention;
use App\Services\CameraEvents\Images\ImagePolicy;
use Illuminate\Console\Command;
use InvalidArgumentException;

class PruneCameraEvents extends Command
{
    protected $signature = 'camera-events:prune {--dry-run : Report retention candidates without deleting}';

    protected $description = 'Prune processed camera history, expired JPEGs and orphaned archive files';

    public function handle(CameraEventImageRetention $retention): int
    {
        $historyDays = (int) config('camera_events.retention_days');
        if ($historyDays < 1) {
            $this->error('Camera event retention must be at least one day.');

            return self::FAILURE;
        }
        try {
            $imageDays = ImagePolicy::limit('retention_days');
            $quarantineDays = min($imageDays, ImagePolicy::limit('quarantine_retention_days'));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $historyBefore = now()->subDays($historyDays);
        $imagesBefore = now()->subDays($imageDays);
        $quarantineBefore = now()->subDays($quarantineDays);
        $dryRun = (bool) $this->option('dry-run');
        $deleted = $imagesRemoved = 0;

        CameraEvent::query()->prunable()
            ->where(function ($query) use ($historyBefore, $imagesBefore, $quarantineBefore): void {
                $query->where('created_at', '<', $historyBefore)
                    ->orWhere(fn ($query) => $query->where('created_at', '<', $imagesBefore)->whereHas('images'))
                    ->orWhere(fn ($query) => $query->where('created_at', '<', $quarantineBefore)
                        ->whereHas('images', fn ($images) => $images->where('validation_status', 'quarantined')));
            })
            ->eachById(function (CameraEvent $event) use ($historyBefore, $dryRun, $retention, &$deleted, &$imagesRemoved): void {
                $history = $event->created_at->lt($historyBefore) || $event->image_cleanup === 'history';
                if ($dryRun || $retention->remove($event->id, $history)) {
                    $history ? $deleted++ : $imagesRemoved++;
                }
            });

        $orphans = $retention->orphans($dryRun);
        $this->info($dryRun ? "Eligible processed camera event(s): {$deleted}." : "Deleted {$deleted} processed camera event(s).");
        $this->info(($dryRun ? 'Image retention candidates: ' : 'Removed image archives: ') . $imagesRemoved);
        $this->info("Unreferenced archive files detected: {$orphans}");

        return self::SUCCESS;
    }
}
