<?php

use App\Jobs\ProcessCameraEvent;
use App\Models\Camera;
use App\Models\CameraEvent;
use App\Models\CameraEventObservation;
use App\Models\CameraEventSource;
use App\Models\DahuaDevice;
use App\Services\CameraEvents\CameraEventIngestion;
use App\Services\CameraEvents\Images\CameraEventImageStore;
use App\Services\CameraEvents\IngestionResult;
use App\Services\CameraEventSnapshotStore;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

function phaseThreeSource(): CameraEventSource
{
    $camera = Camera::factory()->create(['is_active' => true, 'channel' => 13]);
    $camera->rules()->create(['code' => 'line', 'title' => 'Пересечение']);

    $camera->eventSources()->where('transport', 'legacy_webhook')->update(['mode' => 'disabled']);

    return $camera->eventSources()->create([
        'name' => 'Recorder input', 'transport' => 'netsdk', 'analytics_origin' => 'recorder',
        'source_channel' => 1, 'is_active' => true, 'mode' => 'active',
    ]);
}

/** @param array<string, mixed> $changes */
function phaseThreeEvent(CameraEventSource $source, array $changes = [], ?int $camera = null, ?string $jpeg = null): IngestionResult
{
    return app(CameraEventIngestion::class)->ingest(
        $source->id,
        $changes + ['event_type' => 'ivs', 'source_rule_code' => 'line', 'source_channel' => 1],
        CarbonImmutable::now(),
        expectedCameraId: $camera,
        jpeg: $jpeg,
    );
}

beforeEach(function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    Http::fake(['http://camera.test/*' => Http::response(file_get_contents(base_path('tests/Fixtures/scene.jpg')), 200, ['Content-Type' => 'image/jpeg'])]);
});

test('structured observations preserve source attributes, UTC time and distinct channels through a real queue', function () {
    $source = phaseThreeSource();
    $sourceDevice = DahuaDevice::factory()->create(['device_type' => 'nvr', 'is_active' => true]);
    $source->update(['dahua_device_id' => $sourceDevice->id]);
    config(['queue.connections.database.after_commit' => true]);

    $data = [
        'request_id' => 'request-1', 'external_event_id' => 'event-1', 'object_type' => 'vehicle',
        'occurred_at' => '2026-12-10T12:15:30.12345+05:30',
        'bounding_box' => ['system' => 'normalized', 'x' => 0.1, 'y' => 0.2, 'width' => 0.4, 'height' => 0.5],
        'metadata' => ['frame_kind' => 'cgi_snapshot', 'target_image_available' => false],
    ];

    expect(phaseThreeEvent($source, $data))->toBe(IngestionResult::Accepted);
    $event = CameraEvent::sole();
    $observation = $event->observations()->sole();

    expect($event->channel)->toBe(13)
        ->and($event->status)->toBe('pending')
        ->and($event->ingestion_status)->toBe('queued')
        ->and($event->ingestion_expires_at)->toBeNull()
        ->and($observation->source_channel)->toBe(1)
        ->and($observation->object_type)->toBe('vehicle')
        ->and($observation->occurred_at->utc()->format('H:i:s.u'))->toBe('06:45:30.123450')
        ->and($observation->occurred_offset_minutes)->toBe(330)
        ->and($observation->occurred_fraction_digits)->toBe(5)
        ->and($observation->received_at->getTimestamp())->toBeGreaterThan($observation->occurred_at->getTimestamp())
        ->and($observation->bounding_box['width'])->toBe(0.4);
    Http::assertSent(fn ($request) => $request->url() === 'http://camera.test/cgi-bin/snapshot.cgi?channel=13');
    Storage::disk('local')->assertExists(app(CameraEventImageStore::class)->path($event->id, 'fallback_snapshot'));
    $payload = json_decode(DB::table('jobs')->sole()->payload, true, flags: JSON_THROW_ON_ERROR);
    $job = unserialize($payload['data']['command'], ['allowed_classes' => [ProcessCameraEvent::class]]);
    expect([$job->cameraId, $job->channel, $job->cameraEventId])->toBe([$source->camera_id, 13, $event->id]);

    expect(phaseThreeEvent($source, $data))->toBe(IngestionResult::Ignored)
        ->and(phaseThreeEvent($source, ['object_type' => 'person'] + $data))->toBe(IngestionResult::Conflict);
    $this->assertDatabaseCount('jobs', 1);
    $this->assertDatabaseCount('camera_event_observations', 1);
    $duplicate = $observation->getAttributes();
    unset($duplicate['id']);
    expect(fn () => DB::transaction(fn () => DB::table('camera_event_observations')->insert($duplicate)))
        ->toThrow(QueryException::class, '23505');

    $source->update(['name' => 'Renamed', 'source_channel' => 2]);
    $source->delete();
    $event->camera->delete();
    expect($event->fresh()->camera_id)->toBeNull()
        ->and($observation->fresh()->source_name)->toBe('Recorder input')
        ->and($observation->fresh()->source_channel)->toBe(1)
        ->and($observation->fresh()->camera_event_source_id)->toBeNull();
    $event->delete();
    $this->assertDatabaseEmpty('camera_event_observations');
});

test('nearby device observations stay independent across and within sources', function () {
    $recorder = phaseThreeSource();
    $ipc = DahuaDevice::factory()->create(['device_type' => 'ipc', 'is_active' => true]);
    $second = $recorder->camera->eventSources()->create([
        'name' => 'Direct IPC', 'transport' => 'netsdk', 'analytics_origin' => 'camera',
        'dahua_device_id' => $ipc->id, 'source_channel' => 1, 'is_active' => true,
    ]);

    $data = ['external_event_id' => 'shared-id', 'request_id' => 'same-request'];
    expect(phaseThreeEvent($recorder, $data))->toBe(IngestionResult::Accepted)
        ->and(phaseThreeEvent($second, $data))->toBe(IngestionResult::Invalid);
    $recorder->update(['mode' => 'disabled']);
    $second->update(['mode' => 'active']);
    expect(phaseThreeEvent($second, $data))->toBe(IngestionResult::Accepted);
    $second->update(['mode' => 'disabled']);
    $recorder->update(['mode' => 'active']);
    expect(phaseThreeEvent($recorder, ['request_id' => 'next-request', 'object_type' => 'unknown'] + $data))->toBe(IngestionResult::Accepted)
        ->and(phaseThreeEvent($recorder))->toBe(IngestionResult::Accepted);
    $this->assertDatabaseCount('jobs', 4);
    $this->assertDatabaseCount('camera_events', 4);
    $last = CameraEventObservation::latest('id')->firstOrFail();
    expect($last->external_event_id)->toBeNull()
        ->and($last->occurred_at)->toBeNull()
        ->and($last->bounding_box)->toBeNull();
});

test('invalid structured data never enters the journal', function (array $invalid) {
    expect(phaseThreeEvent(phaseThreeSource(), $invalid))->toBe(IngestionResult::Invalid);
    $this->assertDatabaseEmpty('camera_events');
    $this->assertDatabaseEmpty('jobs');
    Http::assertNothingSent();
})->with([
    'mismatched channel' => [['source_channel' => 99]],
    'string channel' => [['source_channel' => '1']],
    'unmapped rule' => [['source_rule_code' => 'unmapped']],
    'non-contract object' => [['object_type' => 'alien']],
    'invalid timestamp' => [['occurred_at' => '2026-02-31T12:30:00Z']],
    'unknown offset' => [['occurred_at' => '2026-12-10T12:30:00-00:00']],
    'oversized metadata' => [['metadata' => ['frame_kind' => str_repeat('x', 3000)]]],
    'secret metadata key' => [['metadata' => ['Authorization' => 'synthetic-secret']]],
    'unsupported coordinate system' => [['bounding_box' => ['system' => 'dahua8191']]],
    'out of bounds' => [['bounding_box' => ['system' => 'pixels', 'x' => 2, 'y' => 2, 'width' => 11, 'height' => 3, 'image_width' => 10, 'image_height' => 10]]],
    'coordinate string' => [['bounding_box' => ['system' => 'normalized', 'x' => '0.1', 'y' => 0, 'width' => 0.4, 'height' => 0.5]]],
    'unknown field' => [['camera_id' => 999]],
]);

test('ingestion rejects unknown ownership and disabled configuration and respects the Moscow window', function () {
    $source = phaseThreeSource();
    expect(app(CameraEventIngestion::class)->ingest(-1, [], CarbonImmutable::now()))->toBe(IngestionResult::Invalid)
        ->and(phaseThreeEvent($source, camera: -1))->toBe(IngestionResult::Invalid);
    $source->update(['is_active' => false]);
    expect(phaseThreeEvent($source))->toBe(IngestionResult::Invalid);
    $source->update(['is_active' => true, 'dahua_device_id' => DahuaDevice::factory()->create(['is_active' => false])->id]);
    expect(phaseThreeEvent($source))->toBe(IngestionResult::Invalid);
    $source->update(['dahua_device_id' => null]);
    $source->camera->update(['is_active' => false]);
    expect(phaseThreeEvent($source))->toBe(IngestionResult::Invalid);
    $source->camera->update(['is_active' => true, 'notify_from' => '23:00', 'notify_until' => '06:00']);
    $this->travelTo(CarbonImmutable::parse('2026-12-10T09:00:00Z'));
    expect(phaseThreeEvent($source))->toBe(IngestionResult::Ignored);
    $this->assertDatabaseEmpty('camera_events');
});

test('a late finalization exception rolls back an already inserted database job', function () {
    $source = phaseThreeSource();
    $jobCountAtFailure = null;
    Event::listen(JobQueued::class, function () use (&$jobCountAtFailure): never {
        $jobCountAtFailure = DB::table('jobs')->count();

        throw new RuntimeException('simulated failure after INSERT into jobs');
    });

    expect(phaseThreeEvent($source, ['request_id' => 'failed-request']))->toBe(IngestionResult::Unavailable)
        ->and($jobCountAtFailure)->toBe(1);
    $event = CameraEvent::sole();
    expect($event->status)->toBe('failed')
        ->and($event->ingestion_status)->toBe('failed')
        ->and($event->ingestion_expires_at)->toBeNull()
        ->and(phaseThreeEvent($source, ['request_id' => 'failed-request']))->toBe(IngestionResult::Unavailable);
    $this->assertDatabaseCount('camera_event_observations', 1);
    $this->assertDatabaseEmpty('jobs');
    Storage::disk('local')->assertMissing(app(CameraEventImageStore::class)->path($event->id, 'fallback_snapshot'));
});

test('a failed observation insert rolls back the logical event before any snapshot request', function () {
    $source = phaseThreeSource();
    DB::statement('ALTER TABLE camera_event_observations ADD CHECK (false)');

    expect(phaseThreeEvent($source))->toBe(IngestionResult::Unavailable);

    $this->assertDatabaseEmpty('camera_events');
    $this->assertDatabaseEmpty('camera_event_observations');
    $this->assertDatabaseEmpty('jobs');
    Http::assertNothingSent();
});

test('reconciliation diagnoses expired captures and protects active and queued snapshots', function () {
    $expired = CameraEvent::factory()->create(['ingestion_status' => 'capturing', 'ingestion_expires_at' => CarbonImmutable::now()->subMinute()]);
    $active = CameraEvent::factory()->create(['ingestion_status' => 'capturing', 'ingestion_expires_at' => CarbonImmutable::now()->addMinute()]);
    $queued = CameraEvent::factory()->create(['ingestion_status' => 'queued']);
    $store = app(CameraEventSnapshotStore::class);
    foreach ([$expired, $active, $queued] as $event) {
        $store->put($event->id, 'test-frame');
    }

    $this->artisan('camera-events:reconcile', ['--dry-run' => true])
        ->expectsOutputToContain("#{$expired->id} capturing")->assertSuccessful();
    Storage::disk('local')->assertExists($store->path($expired->id));
    expect($expired->fresh()->ingestion_status)->toBe('capturing');

    $this->artisan('camera-events:reconcile')->expectsOutputToContain('Reconciled 1')->assertSuccessful();
    expect($expired->fresh()->ingestion_status)->toBe('failed')
        ->and($expired->fresh()->failure_type)->toBe('capture_expired');
    Storage::disk('local')->assertMissing($store->path($expired->id));
    Storage::disk('local')->assertExists([$store->path($active->id), $store->path($queued->id)]);
    $this->assertDatabaseEmpty('jobs');
});

test('a validated synthetic scene JPEG is stored without invoking the snapshot device', function () {
    $source = phaseThreeSource();
    $jpeg = file_get_contents(base_path('tests/Fixtures/scene.jpg'));

    expect(phaseThreeEvent($source, [
        'metadata' => ['frame_kind' => 'scene', 'target_image_available' => false],
        'bounding_box' => ['system' => 'pixels', 'x' => 0, 'y' => 0, 'width' => 1, 'height' => 1, 'image_width' => 1, 'image_height' => 1],
    ], jpeg: $jpeg))->toBe(IngestionResult::Accepted);
    $this->assertDatabaseCount('jobs', 1);
    expect(app(CameraEventImageStore::class)->read(CameraEvent::sole()->images()->sole()))->toBe($jpeg);
    Http::assertNothingSent();
});

test('a snapshot write failure creates no job and an orphaned partial file is cleaned by reconciliation', function () {
    $source = phaseThreeSource();
    $store = app(CameraEventImageStore::class);
    $mock = Mockery::mock(CameraEventImageStore::class)->makePartial();
    $mock->shouldReceive('publish')->once()->andReturnUsing(function (int $id, string $kind, string $jpeg, array $info) use ($store): never {
        $store->publish($id, $kind, $jpeg, $info);

        throw new RuntimeException('simulated file write failure');
    });
    $mock->shouldReceive('deleteEvent')->once()->andReturn(false);
    app()->instance(CameraEventImageStore::class, $mock);

    expect(phaseThreeEvent($source))->toBe(IngestionResult::Unavailable);
    $event = CameraEvent::sole();
    expect($event->ingestion_status)->toBe('failed')
        ->and($event->ingestion_expires_at)->not->toBeNull()
        ->and(CameraEvent::query()->prunable()->exists())->toBeFalse();
    $this->assertDatabaseEmpty('jobs');
    Storage::disk('local')->assertExists($store->path($event->id, 'fallback_snapshot'));

    app()->instance(CameraEventImageStore::class, $store);
    $this->artisan('camera-events:reconcile')->expectsOutputToContain('Reconciled 1')->assertSuccessful();

    Storage::disk('local')->assertMissing($store->path($event->id, 'fallback_snapshot'));
    expect($event->fresh()->ingestion_expires_at)->toBeNull();
    $this->assertDatabaseEmpty('jobs');
});

test('a separate connection for the database queue is rejected before pushing a job', function () {
    $source = phaseThreeSource();
    config([
        'database.connections.separate_queue' => config('database.connections.' . DB::getDefaultConnection()),
        'queue.connections.database.connection' => 'separate_queue',
    ]);

    expect(phaseThreeEvent($source))->toBe(IngestionResult::Unavailable)
        ->and(CameraEvent::sole()->ingestion_status)->toBe('failed');
    $this->assertDatabaseEmpty('jobs');
});
