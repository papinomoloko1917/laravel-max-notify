<?php

use App\Jobs\ProcessCameraEvent;
use App\Models\Camera;
use App\Models\CameraEvent;
use App\Models\CameraEventImage;
use App\Models\CameraEventSource;
use App\Models\Client;
use App\Models\User;
use App\Services\CameraEvents\CameraEventIngestion;
use App\Services\CameraEvents\Images\CameraEventImageProcessor;
use App\Services\CameraEvents\Images\CameraEventImages;
use App\Services\CameraEvents\Images\CameraEventImageStore;
use App\Services\CameraEvents\Images\CameraEventImageValidator;
use App\Services\CameraEvents\IngestionResult;
use App\Services\CameraEventSnapshotStore;
use App\Services\MaxClient;
use App\Services\MaxNotificationMessage;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__ . '/../Fixtures/synthetic-jpeg.php';

function phaseFourSource(): CameraEventSource
{
    $camera = Camera::factory()->create(['channel' => 13, 'is_active' => true]);
    $camera->rules()->create(['code' => 'line', 'title' => 'Линия']);

    $camera->eventSources()->where('transport', 'legacy_webhook')->update(['mode' => 'disabled']);

    return $camera->eventSources()->create([
        'name' => 'Synthetic', 'transport' => 'netsdk', 'analytics_origin' => 'camera', 'source_channel' => 1, 'mode' => 'active',
    ]);
}

function phaseFourIngest(CameraEventSource $source, CameraEventImages $images, array $metadata = []): IngestionResult
{
    return app(CameraEventIngestion::class)->ingest(
        $source->id,
        $metadata + ['event_type' => 'ivs', 'source_channel' => 1, 'source_rule_code' => 'line'],
        CarbonImmutable::now(),
        images: $images,
    );
}

// Create metadata and bytes without involving an external request.
function phaseFourArchived(CameraEvent $event, string $kind = 'overview'): CameraEventImage
{
    $jpeg = syntheticEventJpeg(120, 80);
    $info = app(CameraEventImageValidator::class)->validate($jpeg);
    $path = app(CameraEventImageStore::class)->publish($event->id, $kind, $jpeg, $info);

    return $event->images()->create($info + ['kind' => $kind, 'storage_path' => $path]);
}

beforeEach(function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    Http::fake(['http://camera.test/*' => fn () => Http::response(syntheticEventJpeg(160, 120), 200, ['Content-Type' => 'image/jpeg'])]);
});

test('two original bytes are preserved and the request ID binds their roles and digests', function () {
    $source = phaseFourSource();
    $overview = syntheticEventJpeg(320, 180);
    $target = syntheticEventJpeg(120, 100, 'target');
    $images = new CameraEventImages($overview, $target);
    $request = ['request_id' => 'operation-a'];

    expect(phaseFourIngest($source, $images, $request))->toBe(IngestionResult::Accepted)
        ->and(phaseFourIngest($source, $images, $request))->toBe(IngestionResult::Ignored)
        ->and(phaseFourIngest($source, new CameraEventImages($target, $overview), $request))->toBe(IngestionResult::Conflict)
        ->and(phaseFourIngest($source, new CameraEventImages($overview, syntheticEventJpeg(121, 100, 'target')), $request))->toBe(IngestionResult::Conflict);
    $event = CameraEvent::sole();
    $observation = $event->observations()->sole();

    foreach (['overview' => $overview, 'target' => $target] as $kind => $bytes) {
        $image = $event->images()->where('kind', $kind)->sole();
        expect($image->sha256)->toBe(hash('sha256', $bytes))
            ->and($image->camera_event_observation_id)->toBe($observation->id)
            ->and(app(CameraEventImageStore::class)->read($image))->toBe($bytes);
    }
    $this->assertDatabaseCount('jobs', 1);
    expect(DB::table('jobs')->value('payload'))->not->toContain(base64_encode($overview), base64_encode($target));
    Http::assertNothingSent();
});

test('a stored Phase 3 fingerprint still recognizes the original single JPEG and metadata', function () {
    $source = phaseFourSource();
    $jpeg = syntheticEventJpeg(120, 60);
    $event = CameraEvent::factory()->for($source->camera)->create(['ingestion_status' => 'queued']);
    $oldObservation = [
        'event_type' => 'ivs', 'source_channel' => 1, 'source_rule_code' => 'line', 'object_type' => null,
        'external_event_id' => null, 'occurred_at' => null, 'occurred_offset_minutes' => null,
        'occurred_fraction_digits' => null, 'bounding_box' => null, 'metadata' => ['frame_kind' => 'scene'],
    ];
    $event->observations()->create($oldObservation + [
        'camera_event_source_id' => $source->id, 'source_name' => $source->name, 'transport' => $source->transport,
        'analytics_origin' => 'camera', 'received_at' => now(), 'request_id' => 'old-a',
        'request_fingerprint' => hash('sha256', json_encode([$oldObservation, hash('sha256', $jpeg)], JSON_THROW_ON_ERROR)),
    ]);

    expect(phaseFourIngest($source, new CameraEventImages(overview: $jpeg), ['request_id' => 'old-a']))->toBe(IngestionResult::Ignored);
    $this->assertDatabaseEmpty('camera_event_images');
    $this->assertDatabaseEmpty('jobs');
});

test('single inputs and damaged inputs follow the image selection policy', function (?string $overview, ?string $target, string $kind) {
    $jpeg = syntheticEventJpeg(160, 120);
    expect(phaseFourIngest(phaseFourSource(), new CameraEventImages(
        $overview === 'valid' ? $jpeg : $overview,
        $target === 'valid' ? $jpeg : $target,
    )))->toBe(IngestionResult::Accepted);
    $event = CameraEvent::sole();
    $original = $event->images()->sole();
    expect($original->kind)->toBe($kind);
    if ($overview === 'broken' || $target === 'broken') {
        expect($event->observations()->sole()->metadata['image_rejections'])->not->toBeEmpty();
    }

    $jpeg = app(CameraEventImageProcessor::class)->prepare($event);
    expect(imagecreatefromstring($jpeg))->toBeInstanceOf(GdImage::class)
        ->and($event->images()->where('selected_for_max', true)->sole()->parent_image_id)->toBe($original->id);
})->with([
    'overview alone' => ['valid', null, 'overview'],
    'target alone' => [null, 'valid', 'target'],
    'broken overview' => ['broken', 'valid', 'target'],
    'broken target' => ['valid', 'broken', 'overview'],
    'CGI fallback' => ['broken', 'broken', 'fallback_snapshot'],
    'metadata only' => [null, null, 'fallback_snapshot'],
]);

test('the combined limit rejects input before reserving an event', function () {
    config(['camera_event_images.max_total_input_bytes' => 200]);
    $jpeg = syntheticEventJpeg(80, 60);
    expect(phaseFourIngest(phaseFourSource(), new CameraEventImages($jpeg, $jpeg)))->toBe(IngestionResult::Invalid);
    $this->assertDatabaseEmpty('camera_events');
    $this->assertDatabaseEmpty('jobs');
    Http::assertNothingSent();
});

test('only an explicitly bound overview yields a crop and the composite retains both inputs', function (bool $bound) {
    $jpeg = syntheticEventJpeg(320, 180);
    $images = new CameraEventImages(overview: $jpeg, boxOverviewSha256: $bound ? hash('sha256', $jpeg) : null);
    expect(phaseFourIngest(phaseFourSource(), $images, [
        'bounding_box' => ['system' => 'normalized', 'x' => .3, 'y' => .3, 'width' => .4, 'height' => .4],
    ]))->toBe(IngestionResult::Accepted);
    $event = CameraEvent::sole();
    app(CameraEventImageProcessor::class)->prepare($event);
    $overview = $event->images()->where('kind', 'overview')->sole();
    $composite = $event->images()->where('kind', 'composite')->sole();
    expect($composite->parent_image_id)->toBe($overview->id);
    if ($bound) {
        $crop = $event->images()->where('kind', 'digital_crop')->sole();
        expect($crop->parent_image_id)->toBe($overview->id)
            ->and($composite->secondary_image_id)->toBe($crop->id);
    } else {
        expect($composite->secondary_image_id)->toBeNull();
        $this->assertDatabaseCount('camera_event_images', 2);
    }
})->with([true, false]);

test('a composition error falls back to one validated unmodified original', function () {
    $overview = syntheticEventJpeg(300, 180);
    expect(phaseFourIngest(phaseFourSource(), new CameraEventImages($overview, syntheticEventJpeg(120, 60, 'target'))))->toBe(IngestionResult::Accepted);
    $event = CameraEvent::sole();
    config(['camera_event_images.font' => '/missing/test-font.ttf']);

    expect(app(CameraEventImageProcessor::class)->prepare($event))->toBe($overview)
        ->and($event->images()->where('selected_for_max', true)->sole()->kind)->toBe('overview');
});

test('database rejects cross-event observation, parent and storage paths', function () {
    $source = phaseFourSource();
    $src2 = Camera::factory()->create(['channel' => 14]);
    $event1 = CameraEvent::factory()->for($source->camera)->create();
    $event2 = CameraEvent::factory()->for($src2)->create();
    $image = phaseFourArchived($event1);
    $other = phaseFourArchived($event2);
    $observation = $event2->observations()->create([
        'source_name' => 'Other', 'transport' => 'cgi', 'analytics_origin' => 'camera', 'event_type' => 'ivs',
        'source_rule_code' => 'line', 'received_at' => now(),
    ]);

    foreach ([
        fn () => $image->update(['storage_path' => '../.env']),
        fn () => $image->update(['camera_event_observation_id' => $observation->id]),
        fn () => $image->update(['kind' => 'digital_crop', 'parent_image_id' => $other->id, 'storage_path' => app(CameraEventImageStore::class)->path($event1->id, 'digital_crop')]),
    ] as $invalid) {
        expect(fn () => DB::transaction($invalid))->toThrow(QueryException::class);
    }
});

test('the worker sends one composite upload even with multiple recipients and preserves originals after a partial error', function (bool $failSecond) {
    $source = phaseFourSource();
    $source->camera->clients()->attach(Client::factory()->count(2)->sequence(['max_chat_id' => 42], ['max_chat_id' => 43])->create());
    expect(phaseFourIngest($source, new CameraEventImages(syntheticEventJpeg(320, 180), syntheticEventJpeg(120, 120, 'target'))))->toBe(IngestionResult::Accepted);
    $event = CameraEvent::sole();
    config(['services.max.base_url' => 'https://platform-api2.max.ru', 'services.max.token' => 'synthetic-token']);
    $sent = $uploads = 0;
    Http::fake([
        'https://platform-api2.max.ru/uploads*' => Http::response(['url' => 'https://iu.oneme.ru/uploadImage']),
        'https://iu.oneme.ru/uploadImage' => function (Request $request) use (&$uploads, $event) {
            $uploads++;
            $composite = $event->images()->where('kind', 'composite')->sole();
            expect($request->hasFile('data', app(CameraEventImageStore::class)->read($composite), 'snapshot.jpg'))->toBeTrue();

            return Http::response(['photos' => [['token' => 'mocked-media']]]);
        },
        'https://platform-api2.max.ru/messages*' => function (Request $request) use (&$sent, $failSecond) {
            $sent++;
            expect($request->data()['attachments'])->toBe([['type' => 'image', 'payload' => ['token' => 'mocked-media']]]);

            return $sent === 2 && $failSecond ? Http::response(['echo' => 'secret-in-error-response'], 500) : Http::response(['message' => ['body' => ['mid' => 'mocked-message']]]);
        },
    ]);

    $payload = json_decode(DB::table('jobs')->sole()->payload, true, flags: JSON_THROW_ON_ERROR);
    $job = unserialize($payload['data']['command'], ['allowed_classes' => [ProcessCameraEvent::class]]);
    expect($job->tries)->toBe(1);
    $handle = fn () => $job->handle(app(CameraEventSnapshotStore::class), app(MaxClient::class), new MaxNotificationMessage);
    if ($failSecond) {
        try {
            $handle();
            $this->fail('A failed send must interrupt delivery.');
        } catch (RequestException $exception) {
            expect($exception->response->status())->toBe(500)
                ->and($exception->getMessage())->not->toContain('secret-in-error-response', 'synthetic-token');
        }
        $job->failed(new RuntimeException('simulated error'));
    } else {
        $handle();
    }

    expect($uploads)->toBe(1)->and($sent)->toBe(2)
        ->and($event->fresh()->recipients_sent)->toBe($failSecond ? 1 : 2);
    $this->assertDatabaseCount('camera_event_images', 3);
    foreach ($event->images()->get() as $image) {
        Storage::disk('local')->assertExists($image->storage_path);
    }
})->with([false, true]);

test('archive retention is independent of history and protects queued and capturing JPEGs', function () {
    config(['camera_event_images.retention_days' => 5]);
    $states = [
        'expired' => ['status' => 'completed', 'created_at' => now()->subDays(7)],
        'fresh' => ['status' => 'completed', 'created_at' => now()->subDays(2)],
        'queued' => ['status' => 'pending', 'ingestion_status' => 'queued', 'created_at' => now()->subDays(40)],
        'capturing' => ['status' => 'pending', 'ingestion_status' => 'capturing', 'ingestion_expires_at' => now()->addMinute(), 'created_at' => now()->subDays(40)],
    ];
    $images = [];
    foreach ($states as $name => $attributes) {
        $images[$name] = phaseFourArchived(CameraEvent::factory()->create($attributes + ['uses_image_archive' => true]));
    }
    $orphan = 'camera-event-images/999999/digital_crop.jpg.part';
    Storage::disk('local')->put($orphan, 'partial output');
    Storage::disk('local')->put('camera-event-images/999999/foreign.bin', 'untouched');
    $this->artisan('camera-event-images:stats')->expectsOutput('Unreferenced archive files: 1')->assertSuccessful();
    $this->artisan('camera-events:prune', ['--dry-run' => true])->assertSuccessful();
    Storage::disk('local')->assertExists([$orphan, $images['expired']->storage_path]);
    $this->artisan('camera-events:prune')->assertSuccessful();
    Storage::disk('local')->assertMissing([$orphan, $images['expired']->storage_path]);
    Storage::disk('local')->assertExists([$images['fresh']->storage_path, $images['queued']->storage_path, $images['capturing']->storage_path, 'camera-event-images/999999/foreign.bin']);
    expect($images['expired']->cameraEvent->fresh()->images_removed_at)->not->toBeNull();
});

test('manual history cleanup retries a failed deletion and tolerates missing JPEGs', function () {
    $event = CameraEvent::factory()->create(['status' => 'completed', 'uses_image_archive' => true]);
    $image = phaseFourArchived($event);
    $real = app(CameraEventImageStore::class);
    $mock = Mockery::mock(CameraEventImageStore::class)->makePartial();
    $mock->shouldReceive('deleteEvent')->once()->with($event->id)->andReturnFalse();
    app()->instance(CameraEventImageStore::class, $mock);
    $this->actingAs(User::factory()->create());
    Livewire::test('pages::events.index')->call('clearProcessedHistory');
    expect($event->fresh()->image_cleanup)->toBe('history');
    $this->assertModelExists($image);
    app()->instance(CameraEventImageStore::class, $real);
    Storage::disk('local')->delete($image->storage_path);
    $this->artisan('camera-events:reconcile')->assertSuccessful();
    $this->artisan('camera-events:reconcile')->assertSuccessful();
    $this->assertModelMissing($event);
    $this->assertModelMissing($image);
});

test('private JPEG delivery authorizes the panel session and scopes binding to the event', function () {
    $event = CameraEvent::factory()->create(['uses_image_archive' => true]);
    $image = phaseFourArchived($event);
    $other = CameraEvent::factory()->create();
    $url = route('events.images.show', [$event, $image]);
    $this->get($url)->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create());
    $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg')
        ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Cache-Control', 'no-store, private')
        ->assertContent(app(CameraEventImageStore::class)->read($image));
    $this->get(route('events.images.show', [$other, $image]))->assertNotFound();
    $this->get(route('events.images.show', [$event, 999999]))->assertNotFound();
    $this->get(route('events.images.show', [$event, '999999999999999999999']))->assertNotFound();
    $this->get("/events/{$event->id}/images/../../.env")->assertNotFound();
    $this->get('/storage/' . $image->storage_path)->assertNotFound();
    $this->get(route('events.index'))->assertDontSee($image->storage_path, false);
    Livewire::test('pages::events.index')->call('showDetails', $event->id)
        ->assertSee('Общая сцена')->assertDontSee($image->sha256, false)->assertDontSee($image->storage_path, false);
    Storage::disk('local')->delete($image->storage_path);
    $this->get($url)->assertNotFound();
});

test('a new event never falls back to a legacy file after losing its archive', function () {
    $source = phaseFourSource();
    $source->camera->clients()->attach(Client::factory()->create());
    expect(phaseFourIngest($source, new CameraEventImages(overview: syntheticEventJpeg(120, 80))))->toBe(IngestionResult::Accepted);
    $event = CameraEvent::sole();
    Storage::disk('local')->delete($event->images()->sole()->storage_path);
    $legacy = app(CameraEventSnapshotStore::class);
    $legacy->put($event->id, syntheticEventJpeg(80, 60));

    $job = new ProcessCameraEvent($source->camera_id, 13, $event->id);
    expect(fn () => $job->handle($legacy, app(MaxClient::class), new MaxNotificationMessage))
        ->toThrow(RuntimeException::class, 'event_image_unavailable');
    Storage::disk('local')->assertExists($legacy->path($event->id));
    Http::assertNothingSent();
});
