<?php

namespace App\Console\Commands;

use App\Models\CameraEvent;
use App\Services\CameraEvents\CameraEventCapture;
use App\Services\CameraEvents\Images\CameraEventImageRetention;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileCameraEventCaptures extends Command
{
    protected $signature = 'camera-events:reconcile {--dry-run : List eligible events without changing the database or storage}';

    protected $description = 'Fail expired captures and clean up their private snapshots';

    public function handle(CameraEventCapture $capture, CameraEventImageRetention $retention): int
    {
        $now = now()->utc()->format('Y-m-d H:i:s.uP');
        $dryRun = $this->option('dry-run');
        $reconciled = 0;

        CameraEvent::query()
            ->where('ingestion_expires_at', '<=', $now)
            ->select(['id', 'ingestion_status', 'ingestion_expires_at'])
            ->eachById(function (CameraEvent $event) use ($capture, $dryRun, &$reconciled): void {
                if ($dryRun) {
                    $this->line("#{$event->id} {$event->ingestion_status} {$event->ingestion_expires_at?->toIso8601String()}");
                } elseif ($capture->reconcile($event->id)) {
                    $reconciled++;
                }
            });

        CameraEvent::query()->whereNotNull('image_cleanup')->prunable()
            ->eachById(function (CameraEvent $event) use ($dryRun, $retention): void {
                if ($dryRun) {
                    $this->line("#{$event->id} cleanup {$event->image_cleanup}");
                } else {
                    $retention->remove($event->id, $event->image_cleanup === 'history');
                }
            });

        if (! $dryRun) {
            DB::table('camera_event_legacy_claims')->where('expires_at', '<=', $now)->delete();
            $this->info("Reconciled {$reconciled} camera event capture(s).");
        }

        return self::SUCCESS;
    }
}
