<?php

namespace App\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * @phpstan-type Report array{cameras: int, complete_configurations: int, linked_cameras: int, potential_devices: int, eligible_devices: int, eligible_cameras: int, incomplete_configurations: int, ambiguous_origins: int, channel_conflicts: int, undecryptable_ciphertexts: int, problems: array<string, list<list<int>>>}
 * @phpstan-type Group array{ids: list<int>, pending: list<int>, credentials: array<string, true>, channels: array<int, true>, incomplete: bool, channel_conflict: bool}
 */
class LegacyDahuaDevices
{
    /** @return Report */
    public function audit(): array
    {
        return $this->scan()['report'];
    }

    public function backfill(): void
    {
        foreach ($this->scan()['eligible'] as $origin => $ids) {
            $time = now();
            $source = DB::table('cameras')->where('id', $ids[0])
                ->selectRaw('?, ?, ?, snapshot_username, snapshot_password, ?, ?', [
                    'Устройство Dahua ' . $ids[0], 'unknown', $origin, $time, $time,
                ]);

            // Copy ciphertext inside PostgreSQL without passing it as a write binding.
            DB::table('dahua_devices')->insertUsing([
                'name', 'device_type', 'snapshot_base_url', 'snapshot_username', 'snapshot_password', 'created_at', 'updated_at',
            ], $source);

            $deviceId = DB::table('dahua_devices')->where('snapshot_base_url', $origin)->value('id');
            DB::table('cameras')->whereIntegerInRaw('id', $ids)->update(['dahua_device_id' => $deviceId]);
        }
    }

    /** @return array{report: Report, eligible: array<string, non-empty-list<int>>} */
    private function scan(): array
    {
        $hasLink = Schema::hasColumn('cameras', 'dahua_device_id');
        $existing = Schema::hasTable('dahua_devices')
            ? DB::table('dahua_devices')->pluck('snapshot_base_url')->flip()
            : collect();
        $query = DB::table('cameras')->select('id', 'channel', 'snapshot_base_url', 'snapshot_username', 'snapshot_password');
        if ($hasLink) {
            $query->addSelect('dahua_device_id');
        }

        $report = [
            'cameras' => 0,
            'complete_configurations' => 0,
            'linked_cameras' => 0,
            'potential_devices' => 0,
            'eligible_devices' => 0,
            'eligible_cameras' => 0,
            'incomplete_configurations' => 0,
            'ambiguous_origins' => 0,
            'channel_conflicts' => 0,
            'undecryptable_ciphertexts' => 0,
            'problems' => [],
        ];
        /** @var array<string, Group> $groups */
        $groups = [];
        $fingerprintKey = random_bytes(32);

        foreach ($query->lazyById() as $camera) {
            $report['cameras']++;
            $id = (int) $camera->id;
            $linked = ($camera->dahua_device_id ?? null) !== null;
            $report['linked_cameras'] += (int) $linked;
            $origin = DahuaOrigin::normalize($camera->snapshot_base_url);
            $channel = (int) $camera->channel;
            $credentials = null;

            if (is_string($camera->snapshot_password) && $camera->snapshot_password !== '') {
                try {
                    $password = Crypt::decryptString($camera->snapshot_password);
                    if (is_string($camera->snapshot_username) && trim($camera->snapshot_username) !== '' && $password !== '') {
                        $credentials = hash_hmac('sha256', serialize([$camera->snapshot_username, $password]), $fingerprintKey);
                    }
                    unset($password);
                } catch (DecryptException) {
                    $report['undecryptable_ciphertexts']++;
                    $report['problems']['undecryptable_ciphertext'][] = [$id];
                }
            }

            $complete = $origin !== null && $channel > 0 && $credentials !== null;
            $report['complete_configurations'] += (int) $complete;
            $report['incomplete_configurations'] += (int) ! $complete;
            if (! $complete) {
                $report['problems']['incomplete_configuration'][] = [$id];
            }
            if ($origin === null) {
                $report['problems']['invalid_origin'][] = [$id];

                continue;
            }

            $groups[$origin] ??= ['ids' => [], 'pending' => [], 'credentials' => [], 'channels' => [], 'incomplete' => false, 'channel_conflict' => false];
            $group = &$groups[$origin];
            $group['ids'][] = $id;
            if (! $linked) {
                $group['pending'][] = $id;
            }
            if ($credentials !== null) {
                $group['credentials'][$credentials] = true;
            }
            $group['incomplete'] = $group['incomplete'] || ! $complete;
            if ($channel > 0) {
                $group['channel_conflict'] = $group['channel_conflict'] || isset($group['channels'][$channel]);
                $group['channels'][$channel] = true;
            }
            unset($group);
        }

        $eligible = [];
        $report['potential_devices'] = count($groups);
        foreach ($groups as $origin => $group) {
            $ambiguous = count($group['credentials']) > 1;
            if ($ambiguous) {
                $report['ambiguous_origins']++;
                $report['problems']['different_credentials'][] = $group['ids'];
            }
            if ($group['channel_conflict']) {
                $report['channel_conflicts']++;
                $report['problems']['duplicate_channel'][] = $group['ids'];
            }
            if ($group['pending'] === []) {
                continue;
            }
            if ($existing->has($origin) || count($group['pending']) !== count($group['ids'])) {
                $report['problems']['existing_device'][] = $group['pending'];

                continue;
            }
            if ($group['incomplete'] || $ambiguous || $group['channel_conflict']) {
                $report['problems']['blocked_origin'][] = $group['pending'];

                continue;
            }

            $eligible[$origin] = $group['pending'];
            $report['eligible_cameras'] += count($group['pending']);
        }
        $report['eligible_devices'] = count($eligible);

        return ['report' => $report, 'eligible' => $eligible];
    }
}
