<?php

use App\Models\Camera;
use App\Models\CameraEvent;
use App\Models\Client;
use App\Models\DahuaDevice;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('the 17-migration schema upgrades conservatively and rolls back without losing legacy data', function () {
    $this->artisan('migrate:rollback', ['--step' => 10, '--force' => true])->assertSuccessful();
    $this->artisan('migrate:rollback', ['--step' => 2, '--force' => true])->assertSuccessful();
    expect(DB::table('migrations')->count())->toBe(17)
        ->and(Schema::hasColumn('cameras', 'dahua_device_id'))->toBeFalse()
        ->and(Schema::hasTable('dahua_devices'))->toBeFalse();

    $installKey = config('app.key');
    $makeCamera = fn (string $origin, int $channel, ?string $password = 'test-digest-secret'): Camera => Camera::factory()->create([
        'snapshot_base_url' => $origin, 'channel' => $channel, 'snapshot_password' => $password,
    ]);
    $first = $makeCamera('http://nvr-a.test', 1);
    $second = $makeCamera('HTTP://NVR-A.TEST:80/', 2);
    $third = $makeCamera('http://nvr-b.test', 1);
    $ipcA = $makeCamera('http://ipc-a.test', 1);
    $ipcB = $makeCamera('http://ipc-b.test', 1);
    $differentA = $makeCamera('http://mixed.test', 1, 'test-first-secret');
    $differentB = $makeCamera('http://mixed.test', 2, 'test-other-secret');
    $conflictA = $makeCamera('http://conflict.test', 1);
    $conflictB = $makeCamera('http://conflict.test:80/', 1);
    $corrupt = $makeCamera('http://corrupt.test', 1);
    $corruptPeer = $makeCamera('http://corrupt.test', 2);
    $missing = $makeCamera('http://missing.test', 1, null);
    $invalid = $makeCamera('http://invalid.test/path', 1);
    DB::table('cameras')->where('id', $corrupt->id)->update(['snapshot_password' => 'broken-test-ciphertext']);

    $first->update([
        'webhook_username' => 'legacy-webhook',
        'webhook_password' => 'test-basic-secret',
        'notify_from' => '21:00',
        'notify_until' => '06:00',
        'is_active' => false,
    ]);
    $first->clients()->attach(Client::factory()->create(['max_chat_id' => -9007199254740993]));
    $first->rules()->create(['code' => 'perimeter', 'title' => 'Периметр']);
    CameraEvent::factory()->for($first)->create(['channel' => 1, 'rule' => 'perimeter']);

    $snapshot = fn (): array => collect(['cameras', 'clients', 'camera_client', 'camera_rules', 'camera_events'])
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->map(function ($record): array {
            $data = (array) $record;
            unset($data['dahua_device_id']);

            return $data;
        })->all()])->all();
    $before = $snapshot();

    expect(Artisan::call('dahua:devices-audit', ['--json' => true]))->toBe(0);
    $reportJson = Artisan::output();
    expect(Artisan::call('dahua:devices-audit', ['--json' => true]))->toBe(0)
        ->and(Artisan::output())->toBe($reportJson)
        ->and($snapshot())->toBe($before);
    $report = json_decode($reportJson, true, flags: JSON_THROW_ON_ERROR);
    expect($report)->toMatchArray([
        'cameras' => 13,
        'complete_configurations' => 10,
        'potential_devices' => 8,
        'eligible_devices' => 4,
        'eligible_cameras' => 5,
        'incomplete_configurations' => 3,
        'ambiguous_origins' => 1,
        'channel_conflicts' => 1,
        'undecryptable_ciphertexts' => 1,
    ]);
    expect($report['problems']['different_credentials'])->toBe([[$differentA->id, $differentB->id]])
        ->and($reportJson)->not->toContain('broken-test-ciphertext', 'test-digest-secret', 'test-basic-secret', $first->webhook_token, $first->getRawOriginal('snapshot_password'));

    $this->artisan('migrate', ['--force' => true, '--path' => [
        'database/migrations/2026_12_11_180000_create_dahua_devices_table.php',
        'database/migrations/2026_12_11_180001_add_dahua_device_id_to_cameras_table.php',
    ]])->assertSuccessful();

    $first->refresh();
    expect(DB::table('migrations')->count())->toBe(19)
        ->and(DahuaDevice::count())->toBe(4)
        ->and($snapshot())->toBe($before)
        ->and(config('app.key'))->toBe($installKey)
        ->and($first->dahuaDevice->is($second->fresh()->dahuaDevice))->toBeTrue()
        ->and($first->dahuaDevice->getRawOriginal('snapshot_password'))->toBe($first->getRawOriginal('snapshot_password'))
        ->and($first->dahuaDevice->getRawOriginal('snapshot_password'))->not->toBe($second->getRawOriginal('snapshot_password'))
        ->and(Crypt::decryptString($first->dahuaDevice->getRawOriginal('snapshot_password')))->toBe('test-digest-secret')
        ->and($first->dahuaDevice->device_type)->toBe('unknown')
        ->and($third->fresh()->dahua_device_id)->not->toBe($first->dahua_device_id)
        ->and($ipcA->fresh()->dahua_device_id)->not->toBe($ipcB->fresh()->dahua_device_id);

    foreach ([$differentA, $differentB, $conflictA, $conflictB, $corrupt, $corruptPeer, $missing, $invalid] as $camera) {
        expect($camera->fresh()->dahua_device_id)->toBeNull();
    }

    expect(Artisan::call('dahua:devices-audit', ['--json' => true]))->toBe(0);
    $afterReport = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($afterReport)->toMatchArray(['linked_cameras' => 5, 'eligible_cameras' => 0]);

    $this->artisan('migrate:rollback', ['--step' => 2, '--force' => true])->assertSuccessful();
    expect(Schema::hasTable('dahua_devices'))->toBeFalse()
        ->and(Schema::hasColumn('cameras', 'dahua_device_id'))->toBeFalse()
        ->and($snapshot())->toBe($before)
        ->and(config('app.key'))->toBe($installKey);
});
