<?php

namespace App\Console\Commands;

use App\Services\LegacyDahuaDevices;
use Illuminate\Console\Command;

class AuditDahuaDevices extends Command
{
    protected $signature = 'dahua:devices-audit {--json : Output a machine-readable report}';

    protected $description = 'Audit legacy Dahua camera configuration without modifying data';

    public function handle(LegacyDahuaDevices $devices): int
    {
        $report = $devices->audit();

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $problems = $report['problems'];
        unset($report['problems']);
        $this->table(['Показатель', 'Количество'], collect($report)
            ->map(fn (int $count, string $key): array => [$key, $count])->values()->all());

        if ($problems !== []) {
            $rows = [];
            foreach ($problems as $reason => $groups) {
                foreach ($groups as $ids) {
                    $rows[] = [$reason, implode(', ', $ids)];
                }
            }
            $this->table(['Причина', 'ID камер'], $rows);
        }

        return self::SUCCESS;
    }
}
