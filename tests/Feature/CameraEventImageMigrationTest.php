<?php

use App\Jobs\ProcessCameraEvent;
use App\Models\Camera;
use App\Models\CameraEvent;
use App\Models\DahuaDevice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

test('phase 3 history, credentials, observations and a queued job survive upgrade, rollback and reapplication', function () {
    $this->artisan('migrate:rollback', ['--step' => 4, '--force' => true])->assertSuccessful();
    expect(DB::table('migrations')->count())->toBe(22);
    $camera = Camera::factory()->for(DahuaDevice::factory())->create([
        'channel' => 13, 'webhook_username' => 'rollback-check', 'webhook_password' => 'test-only-secret',
    ]);
    $event = CameraEvent::factory()->for($camera)->create(['ingestion_status' => 'queued']);
    $event->observations()->create([
        'camera_event_source_id' => $camera->eventSources()->sole()->id,
        'source_name' => 'System', 'transport' => 'legacy_webhook', 'analytics_origin' => 'unknown',
        'source_channel' => 13, 'event_type' => 'ivs', 'source_rule_code' => 'line', 'received_at' => now(),
    ]);
    Queue::connection('database')->push(new ProcessCameraEvent($camera->id, 13, $event->id));
    $snapshot = fn () => collect(['cameras', 'camera_events', 'dahua_devices', 'camera_event_sources', 'camera_event_observations', 'jobs'])
        ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->map(function ($row): array {
            $data = (array) $row;
            unset($data['uses_image_archive'], $data['images_removed_at'], $data['image_cleanup']);

            return $data;
        })->all()])->all();
    $before = $snapshot();
    $key = config('app.key');

    $this->artisan('migrate', ['--force' => true, '--path' => 'database/migrations/2026_12_12_130000_create_camera_event_images_table.php'])->assertSuccessful();
    expect(DB::table('migrations')->count())->toBe(23)
        ->and($snapshot())->toBe($before)
        ->and($event->fresh()->uses_image_archive)->toBeFalse();
    $this->assertDatabaseEmpty('camera_event_images');

    $this->artisan('migrate:rollback', ['--step' => 1, '--force' => true])->assertSuccessful();
    expect(Schema::hasTable('camera_event_images'))->toBeFalse()->and($snapshot())->toBe($before);
    $this->artisan('migrate', ['--force' => true, '--path' => 'database/migrations/2026_12_12_130000_create_camera_event_images_table.php'])->assertSuccessful();
    expect(DB::table('migrations')->count())->toBe(23)
        ->and($snapshot())->toBe($before)
        ->and(config('app.key'))->toBe($key);
});
