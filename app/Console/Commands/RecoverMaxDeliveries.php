<?php

namespace App\Console\Commands;

use App\Models\CameraEvent;
use App\Services\MaxDelivery\DeliveryLedger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

final class RecoverMaxDeliveries extends Command
{
    protected $signature = 'max:recover-deliveries {--dry-run}';

    protected $description = 'Recover overdue MAX work without replaying uncertain messages';

    public function handle(DeliveryLedger $ledger): int
    {
        if (! Schema::hasTable('max_deliveries')) {
            return self::SUCCESS;
        }
        $events = CameraEvent::query()->where('status', 'pending')->where('delivery_check_at', '<=', now()->getTimestamp())
            ->orderBy('delivery_check_at')->limit(100)->pluck('id');
        foreach ($events as $id) {
            if ($this->option('dry-run')) {
                $this->line("Event #{$id}");
            } else {
                $ledger->recover($id);
            }
        }
        $this->info('Due events: ' . $events->count());

        return self::SUCCESS;
    }
}
