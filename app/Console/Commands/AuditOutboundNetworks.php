<?php

namespace App\Console\Commands;

use App\Models\Camera;
use App\Models\DahuaDevice;
use App\Services\DahuaNetworkPolicy;
use App\Services\MaxNetworkPolicy;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use UnexpectedValueException;

class AuditOutboundNetworks extends Command
{
    protected $signature = 'dahua:network-audit {--json : Output a machine-readable report} {--resolve : Resolve Dahua DNS without HTTP requests}';

    protected $description = 'Check stored Dahua destinations and MAX origin configuration without changing data';

    public function handle(DahuaNetworkPolicy $policy): int
    {
        $resolve = (bool) $this->option('resolve');
        $settings = null;
        $issues = [];
        $checked = ['device' => 0, 'legacy_snapshot' => 0];
        $dnsPending = 0;

        try {
            $settings = $policy->settings();
        } catch (UnexpectedValueException $exception) {
            $issues[] = ['scope' => 'dahua_policy', 'reason' => $exception->getMessage()];
        }

        try {
            MaxNetworkPolicy::botOrigin();
        } catch (UnexpectedValueException $exception) {
            $issues[] = ['scope' => 'max_bot_origin', 'reason' => $exception->getMessage()];
        }

        try {
            $records = [
                'device' => DahuaDevice::query()->select('id', 'snapshot_base_url')->lazyById(),
                'legacy_snapshot' => Camera::query()->select('id', 'snapshot_base_url')
                    ->where(fn ($query) => $query->whereNotNull('snapshot_base_url')->orWhereNull('dahua_device_id'))
                    ->lazyById(),
            ];
            foreach ($records as $scope => $rows) {
                foreach ($rows as $record) {
                    $checked[$scope]++;
                    try {
                        $address = $policy->check((string) $record->snapshot_base_url, $resolve && $settings !== null, $settings);
                        $dnsPending += (int) ($address === null);
                    } catch (UnexpectedValueException $exception) {
                        $issues[] = ['scope' => $scope, 'id' => $record->id, 'reason' => $exception->getMessage()];
                    }
                }
            }
        } catch (QueryException) {
            $issues[] = ['scope' => 'database', 'reason' => 'audit_records_unavailable'];
        }

        $report = [
            'checked' => $checked,
            'dns_resolution_enabled' => $resolve,
            'dns_pending' => $dnsPending,
            'issues' => $issues,
        ];

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        } else {
            $this->line("Dahua devices checked: {$checked['device']}. Legacy snapshots checked: {$checked['legacy_snapshot']}. DNS pending: {$dnsPending}.");
            $this->table(['Scope', 'ID', 'Reason'], array_map(
                fn (array $issue): array => [$issue['scope'], $issue['id'] ?? '', $issue['reason']],
                $issues,
            ));
        }

        return $issues === [] ? self::SUCCESS : self::FAILURE;
    }
}
