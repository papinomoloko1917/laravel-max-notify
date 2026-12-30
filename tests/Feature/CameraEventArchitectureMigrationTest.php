<?php

use App\Models\Camera;
use App\Models\CameraEvent;
use App\Models\Client;
use App\Models\DahuaDevice;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('phase 2 data survives the upgrade and rollback without fabricated observations', function () {
    $this->artisan('migrate:rollback', ['--step' => 10, '--force' => true])->assertSuccessful();
    expect(DB::table('migrations')->count())->toBe(19);

    $device = DahuaDevice::factory()->create(['snapshot_password' => 'test-device-secret']);
    $camera = Camera::factory()->for($device)->create([
        'channel' => 13, 'webhook_username' => 'migration-user', 'webhook_password' => 'test-webhook-secret',
        'snapshot_password' => 'test-fallback-secret', 'notify_from' => '21:00', 'notify_until' => '07:00',
    ]);
    $withoutChannel = Camera::factory()->create(['channel' => null]);
    $camera->rules()->create(['code' => 'test-ivs', 'title' => 'IVS']);
    $camera->clients()->attach(Client::factory()->create(['max_chat_id' => -9007199254740993]));
    CameraEvent::factory()->for($camera)->create();

    $tables = ['cameras', 'camera_rules', 'clients', 'camera_client', 'dahua_devices', 'camera_events'];
    $snapshot = fn () => collect($tables)->mapWithKeys(fn (string $table) => [
        $table => DB::table($table)->orderBy('id')->get()->map(function ($record): array {
            $row = (array) $record;
            unset($row['ingestion_status'], $row['ingestion_expires_at']);

            return $row;
        })->all(),
    ])->all();
    $before = $snapshot();
    $key = config('app.key');

    $this->artisan('migrate', ['--force' => true, '--path' => [
        'database/migrations/2026_12_12_120000_create_camera_event_sources_table.php',
        'database/migrations/2026_12_12_120001_create_camera_event_observations_table.php',
        'database/migrations/2026_12_12_120002_add_camera_event_ingestion_state.php',
    ]])->assertSuccessful();

    expect(DB::table('migrations')->count())->toBe(22)
        ->and($snapshot())->toBe($before)
        ->and(config('app.key'))->toBe($key)
        ->and($device->fresh()->snapshot_password)->toBe('test-device-secret')
        ->and($camera->fresh()->snapshot_password)->toBe('test-fallback-secret');
    $this->assertDatabaseCount('camera_event_sources', 2);
    $this->assertDatabaseEmpty('camera_event_observations');
    $this->assertDatabaseHas('camera_event_sources', [
        'camera_id' => $camera->id, 'dahua_device_id' => null, 'transport' => 'legacy_webhook',
        'analytics_origin' => 'unknown', 'source_channel' => 13,
    ]);
    expect($withoutChannel->eventSources()->sole()->source_channel)->toBeNull();

    $this->artisan('migrate:rollback', ['--step' => 3, '--force' => true])->assertSuccessful();
    expect(DB::table('migrations')->count())->toBe(19)
        ->and(Schema::hasTable('camera_event_sources'))->toBeFalse()
        ->and(Schema::hasTable('camera_event_observations'))->toBeFalse()
        ->and(Schema::hasTable('camera_event_legacy_claims'))->toBeFalse()
        ->and(Schema::hasColumn('camera_events', 'ingestion_status'))->toBeFalse()
        ->and($snapshot())->toBe($before);
});

test('PostgreSQL enforces source bindings and synchronizes the single system source', function () {
    $camera = Camera::factory()->create(['channel' => 13]);
    $legacy = $camera->eventSources()->sole();
    $camera->update(['channel' => 5]);
    expect($legacy->fresh()->source_channel)->toBe(5);

    $device = DahuaDevice::factory()->create(['device_type' => 'nvr']);
    $explicit = [
        'name' => 'NVR', 'transport' => 'netsdk', 'analytics_origin' => 'camera',
        'source_channel' => 1, 'dahua_device_id' => $device->id,
    ];
    $source = $camera->eventSources()->create($explicit);
    $camera->eventSources()->create($explicit + ['is_active' => false]);
    expect($camera->eventSources()->count())->toBe(3)
        ->and($source->dahuaDevice->is($device))->toBeTrue();

    foreach ([
        fn () => $device->delete(),
        fn () => $source->update(['source_channel' => 0]),
        fn () => $source->update(['dahua_device_id' => -1]),
        fn () => $source->update(['analytics_origin' => 'guessed']),
        fn () => $legacy->update(['is_active' => false]),
        fn () => $camera->eventSources()->create([
            'name' => 'Duplicate', 'transport' => 'legacy_webhook', 'analytics_origin' => 'unknown',
        ]),
    ] as $invalidWrite) {
        expect(fn () => DB::transaction($invalidWrite))->toThrow(QueryException::class);
    }
});
