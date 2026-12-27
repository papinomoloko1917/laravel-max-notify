<?php

use App\Filament\Pages\Subscriptions;
use App\Jobs\ProcessCameraEvent;
use App\Models\Camera;
use App\Models\CameraEvent;
use App\Models\CameraEventSource;
use App\Models\Client;
use App\Models\DahuaDevice;
use App\Models\User;
use App\Services\CameraEvents\CameraEventIngestion;
use App\Services\CameraEvents\Images\CameraEventImageRetention;
use App\Services\CameraEvents\Images\CameraEventImageStore;
use App\Services\CameraEvents\Images\CameraEventImageValidator;
use App\Services\CameraEvents\Images\DahuaJpegNormalizer;
use App\Services\CameraEvents\IngestionResult;
use App\Services\CameraEventSnapshotStore;
use App\Services\DahuaCgi\ListenerAction;
use App\Services\DahuaCgi\ListenerControl;
use App\Services\DahuaCgi\ManagedSession;
use App\Services\DahuaCgi\SnapEvent;
use App\Services\DahuaCgi\SnapMultipart;
use App\Services\DahuaCgi\SnapSubscription;
use App\Services\DahuaCgi\SourceRoute;
use App\Services\DahuaNetworkPolicy;
use App\Services\MaxClient;
use App\Services\MaxNotificationMessage;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

require_once __DIR__ . '/../Fixtures/synthetic-jpeg.php';
require_once __DIR__ . '/../Fixtures/synthetic-dahua-jpeg.php';

function cgiTestSource(string $kind = 'ipc', string $mode = 'diagnostic'): CameraEventSource
{
    $camera = Camera::factory()->create(['channel' => 7, 'is_active' => true]);
    $camera->rules()->create(['code' => 'line', 'title' => 'Test rule']);
    $source = $camera->eventSources()->create([
        'name' => 'CGI fixture', 'transport' => 'cgi', 'analytics_origin' => $kind === 'recorder' ? 'recorder' : 'camera',
        'dahua_device_id' => DahuaDevice::factory()->create()->id, 'source_channel' => match ($kind) {
            'recorder' => 13, 'forwarded' => 7, default => 1,
        },
        'hardware_channel' => match ($kind) {
            'recorder' => 12, 'forwarded' => 6, default => 0,
        },
        'hardware_rule_id' => 0, 'rule_code' => 'line',
        'image_layout' => $kind === 'ipc' ? 'single' : 'ranged',
        'event_code' => $kind === 'recorder' ? 'CrossRegionDetection' : 'CrossLineDetection',
        'jpeg_profile' => $kind === 'recorder' ? null : DahuaJpegNormalizer::COM_PADDING,
        'action_policy' => $kind === 'recorder' ? 'event_cross' : 'object_appear',
        'mode' => 'diagnostic',
    ]);
    if ($mode === 'active') {
        app(SourceRoute::class)->activate($source->id);
    }

    return $source->fresh('dahuaDevice');
}

function cgiTestFrame(CameraEventSource $source, string $overview, ?string $target = null, array $overrides = []): ?array
{
    $fields = $overrides + [
        'EventBaseInfo.Code' => $source->event_code,
        'EventBaseInfo.Action' => 'Start', 'Channel' => (string) $source->hardware_channel,
        'RuleID' => '0', 'EventID' => '1', 'CountInGroup' => '1',
        'EventBaseInfo.Index' => '0', 'Object.ObjectType' => 'Human', 'Object.Action' => 'Appear',
        'Object.ObjectID' => '1', 'PTS' => '1.000', 'Object.BoundingBox[0]' => '4400',
    ];
    if ($source->event_code === 'CrossRegionDetection') {
        $fields += ['Action' => 'Cross'];
    }
    if ($target !== null) {
        $fields += ['SceneImage.Offset' => '0', 'SceneImage.Length' => (string) strlen($overview),
            'Object.Image.Offset' => (string) strlen($overview), 'Object.Image.Length' => (string) strlen($target)];
    }
    $text = implode("\r\n", array_map(fn ($key) => "Events[0].{$key}={$fields[$key]}", array_keys($fields)));

    return SnapEvent::normalize($source, SnapEvent::metadata($text), $overview . $target);
}

function cgiTestIngest(CameraEventSource $source, array $message): IngestionResult
{
    [$input, $images] = $message;

    return app(CameraEventIngestion::class)->ingest($source->id, $input, CarbonImmutable::now(),
        images: $images, cgiConfiguration: SourceRoute::signature($source));
}

// Run the full-size CGI fixtures in a fresh Pest process under the production JPEG budget.
pest()->group('cgi-archive');

beforeEach(function () {
    config(['services.max.base_url' => 'https://platform-api2.max.ru', 'services.max.token' => 'synthetic-token']);
    Storage::fake('local');
    Http::preventStrayRequests();
    config(['services.dahua.allowed_networks' => '10.77.0.0/24', 'services.dahua.allowed_ports' => '80,443']);
});

test('each verified CGI layout reaches a database job and exactly one MAX JPEG', function (string $kind) {
    $source = cgiTestSource($kind, 'active');
    $source->camera->clients()->attach(Client::factory()->create(['max_chat_id' => 42]));
    $overview = $kind === 'recorder' ? syntheticEventJpeg(320, 180) : syntheticIpcGap();
    $target = $kind === 'ipc' ? null : syntheticEventJpeg(480, 576, 'fixture');
    $message = cgiTestFrame($source, $overview, $target);
    expect(cgiTestIngest($source, $message))->toBe(IngestionResult::Accepted)
        ->and(cgiTestIngest($source, $message))->toBe(IngestionResult::Ignored);
    $this->assertDatabaseCount('jobs', 1);
    $event = CameraEvent::sole();
    $observation = $event->observations()->sole();
    expect($observation->bounding_box)->toBeNull()->and($observation->metadata['cgi']['Object_BoundingBox[0]'])->toBe('4400');
    $original = $event->images()->where('kind', 'overview')->sole();
    Storage::disk('local')->assertExists($original->storage_path);
    expect(hash_file('sha256', Storage::disk('local')->path($original->storage_path)))->toBe(hash('sha256', $overview));

    if ($kind !== 'recorder') {
        $derived = $event->images()->where('kind', 'normalized_overview')->sole();
        expect($derived->parent_image_id)->toBe($original->id)
            ->and($derived->camera_event_observation_id)->toBe($original->camera_event_observation_id)
            ->and($derived->sha256)->not->toBe($original->sha256)
            ->and($original->validation_status)->toBe('quarantined');
        expect(fn () => app(CameraEventImageStore::class)->read($original))->toThrow(RuntimeException::class, 'image_quarantined');
        expect(fn () => DB::transaction(fn () => $original->update(['selected_for_max' => true])))->toThrow(QueryException::class);
        $this->actingAs(User::factory()->create())->get(route('events.images.show', [$event, $original]))->assertNotFound();
        $this->get(route('events.images.show', [$event, $original, 'thumbnail' => 1]))->assertNotFound();
    }

    Http::fake([
        'https://platform-api2.max.ru/uploads*' => Http::response(['url' => 'https://iu.oneme.ru/uploadImage']),
        'https://iu.oneme.ru/uploadImage' => function (Request $request) use ($event) {
            $selected = $event->images()->where('selected_for_max', true)->sole();
            expect($selected->kind)->toBe('composite');
            expect($request->hasFile('data', app(CameraEventImageStore::class)->read($selected), 'snapshot.jpg'))->toBeTrue();

            return Http::response(['photos' => [['token' => 'mocked-media']]]);
        },
        'https://platform-api2.max.ru/messages*' => function (Request $request) {
            expect($request->data()['attachments'])->toBe([['type' => 'image', 'payload' => ['token' => 'mocked-media']]]);

            return Http::response(['message' => ['body' => ['mid' => 'fixture']]]);
        },
    ]);

    $payload = json_decode(DB::table('jobs')->sole()->payload, true, flags: JSON_THROW_ON_ERROR);
    $job = unserialize($payload['data']['command'], ['allowed_classes' => [ProcessCameraEvent::class]]);
    $job->handle(app(CameraEventSnapshotStore::class), app(MaxClient::class), new MaxNotificationMessage);
    Http::assertSentCount(3);
    if ($kind === 'forwarded') {
        Livewire\Livewire::test('pages::events.index')
            ->call('showDetails', $event->id)
            ->assertSee('Нормализованный обзор')
            ->assertSee('Оригинальный крупный план')
            ->assertSee('Композиция')
            ->assertSee('Приватный карантин')
            ->assertDontSee(route('events.images.show', [$event, $original]), false);
    }
    expect($event->fresh()->recipients_sent)->toBe(1)
        ->and($event->images()->where('kind', 'digital_crop')->exists())->toBeFalse()
        ->and($event->images()->where('kind', 'composite')->sole()->secondary_image_id === null)->toBe($target === null);
})->with(['recorder', 'forwarded', 'ipc']);

test('diagnostic sources cannot reserve and routing is atomic without changing legacy credentials', function () {
    $source = cgiTestSource();
    $legacy = $source->camera->eventSources()->where('transport', 'legacy_webhook')->sole();
    $credentials = $source->camera->only(['webhook_username', 'webhook_password', 'webhook_token']);
    $message = cgiTestFrame($source, syntheticEventJpeg(320, 180));
    expect(cgiTestIngest($source, $message))->toBe(IngestionResult::Invalid);
    expect(fn () => DB::transaction(fn () => $source->update(['mode' => 'active'])))->toThrow(QueryException::class, '23505');
    app(SourceRoute::class)->activate($source->id);
    expect($legacy->fresh()->mode)->toBe('disabled');
    $source->camera->update(['channel' => 8]);
    expect($legacy->fresh()->source_channel)->toBe(8)->and($legacy->fresh()->mode)->toBe('disabled');
    expect(cgiTestIngest($source, $message))->toBe(IngestionResult::Invalid);
    expect(cgiTestIngest($source->fresh('dahuaDevice'), $message))->toBe(IngestionResult::Accepted);
    $this->artisan('dahua:activate-source', ['source' => $legacy->id])->assertSuccessful();
    expect($source->fresh()->mode)->toBe('disabled')
        ->and($source->camera->fresh()->only(array_keys($credentials)))->toBe($credentials)
        ->and(cgiTestIngest($source->fresh('dahuaDevice'), $message))->toBe(IngestionResult::Invalid);
    $this->assertDatabaseCount('jobs', 1);
});

test('malformed structure is rejected without create-job or snapshot fallback', function () {
    $source = cgiTestSource('ipc', 'active');
    $jpeg = syntheticEventJpeg(320, 180);
    expect(cgiTestIngest($source, cgiTestFrame($source, $jpeg . $jpeg)))->toBe(IngestionResult::Unavailable);
    expect(cgiTestIngest($source, cgiTestFrame($source, substr_replace(syntheticIpcGap(), 'X', 4400, 1))))->toBe(IngestionResult::Unavailable);
    expect(cgiTestFrame($source, $jpeg, overrides: ['Object.Action' => 'Unknown']))->toBeNull();
    expect(fn () => cgiTestFrame($source, $jpeg, overrides: ['SceneImage.Offset' => '0']))->toThrow(UnexpectedValueException::class);
    $this->assertDatabaseEmpty('camera_event_images');
    $this->assertDatabaseEmpty('jobs');
    Http::assertNothingSent();
});

test('multipart accepts fragmented headers and opaque contents and rejects bad boundaries', function () {
    $body = "a\r\n--frame\r\nb";
    $stream = "--frame\r\nContent-Type: image/jpeg\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body . "\r\n\r\n--frame--\r\n";
    $parser = new SnapMultipart('multipart/x-mixed-replace; boundary=frame');
    $parts = [];
    foreach (str_split($stream) as $byte) {
        $parser->push($byte, function ($mime, $bytes) use (&$parts): void {
            $parts[] = [$mime, $bytes];
        });
    }
    expect($parts)->toBe([['image/jpeg', $body]])->and($parser->complete())->toBeTrue();
    $parser = new SnapMultipart('multipart/x-mixed-replace; boundary=frame');
    expect(fn () => $parser->push(str_replace('--frame--', '--wrong--', $stream), fn () => throw new LogicException('part must be withheld')))
        ->toThrow(UnexpectedValueException::class, 'cgi_boundary_mismatch');
});

test('real cURL Snap Manager uses Digest and bounds the multipart backlog', function (string $mode, string $reason) {
    $peer = new Process([PHP_BINARY, base_path('tests/Fixtures/snap-manager-loopback.php'), $mode]);
    $peer->setTimeout(6)->start();
    $address = '';
    try {
        expect($peer->waitUntil(function ($type, $output) use (&$address): bool {
            $address .= $output;

            return str_contains($address, "\n");
        }))->toBeTrue();
        $port = parse_url('http://' . trim($address), PHP_URL_PORT);
        $origin = "http://localhost:{$port}";
        $this->mock(DahuaNetworkPolicy::class)->shouldReceive('check')->once()->with($origin)->andReturn('127.0.0.2');
        $source = cgiTestSource();
        $source->dahuaDevice->update(['snapshot_base_url' => $origin]);
        $parts = [];
        expect(function () use ($source, &$parts): void {
            app(SnapSubscription::class)->run($source, fn () => true, function ($type, $body) use (&$parts): void {
                $parts[] = [$type, $body];
            });
        })->toThrow(UnexpectedValueException::class, $reason);
        expect($peer->wait())->toBe(0);
        if ($mode === 'normal') {
            expect($parts)->toBe([['text/plain', 'Heartbeat']]);
        }
    } finally {
        $peer->stop();
    }
})->with([['normal', 'cgi_stream_closed'], ['overflow', 'cgi_backlog_limit']]);

test('compatibility snapshot archives a private original, blocks rollback and prunes the whole image lineage', function () {
    $camera = Camera::factory()->for(DahuaDevice::factory()->state([
        'snapshot_jpeg_profile' => DahuaJpegNormalizer::COM_PADDING,
        'snapshot_base_url' => 'http://camera.test',
    ]))->create(['channel' => 7, 'is_active' => true]);
    $source = $camera->eventSources()->sole();
    Http::fake(['http://camera.test/*' => Http::response(syntheticIpcGap(), 200, ['Content-Type' => 'image/jpeg'])]);
    expect(app(CameraEventIngestion::class)->ingest($source->id, [
        'event_type' => 'ivs', 'source_channel' => 7, 'source_rule_code' => 'legacy',
    ], CarbonImmutable::now()))->toBe(IngestionResult::Accepted);
    $event = CameraEvent::sole();
    $original = $event->images()->where('kind', 'fallback_snapshot')->sole();
    $derived = $event->images()->where('kind', 'normalized_snapshot')->sole();

    expect($original->validation_status)->toBe('quarantined')
        ->and($derived->parent_image_id)->toBe($original->id);
    $other = CameraEvent::factory()->create();
    $observation = $event->observations()->sole()->replicate(['camera_event_source_id', 'request_id', 'request_fingerprint']);
    $observation->camera_event_id = $other->id;
    $observation->save();
    expect(fn () => DB::transaction(fn () => $derived->update(['camera_event_observation_id' => $observation->id])))
        ->toThrow(QueryException::class);

    $migration = require database_path('migrations/2026_12_15_100001_add_jpeg_compatibility_archive.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Remove compatibility archives');

    $event->forceFill(['status' => 'completed', 'created_at' => now()->subDays(8)])->save();
    $this->artisan('camera-events:prune')->assertSuccessful();
    $this->artisan('camera-events:prune')->assertSuccessful();
    $this->assertModelExists($event);
    $this->assertDatabaseEmpty('camera_event_images');
    Storage::disk('local')->assertMissing([$original->storage_path, $derived->storage_path]);
});

test('both Phase 5.6 migrations can roll back to the 23-migration schema and reapply', function () {
    $this->artisan('migrate:rollback', ['--step' => 5, '--force' => true])->assertSuccessful();
    expect(DB::table('migrations')->count())->toBe(23);
    $camera = Camera::factory()->for(DahuaDevice::factory())->create([
        'channel' => 7, 'webhook_password' => 'fixture-only',
    ]);
    $event = CameraEvent::factory()->for($camera)->create(['uses_image_archive' => true, 'ingestion_status' => 'queued']);
    $jpeg = syntheticEventJpeg(320, 180);
    $info = app(CameraEventImageValidator::class)->validate($jpeg);
    $store = app(CameraEventImageStore::class);
    $image = $event->images()->create($info + [
        'kind' => 'overview',
        'storage_path' => $store->publish($event->id, 'overview', $jpeg, $info),
    ]);
    Queue::connection('database')->push(new ProcessCameraEvent($camera->id, 7, $event->id));
    $queued = DB::table('jobs')->sole()->payload;
    $credentials = $camera->getRawOriginal('webhook_password');
    $key = config('app.key');
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    expect(DB::table('migrations')->count())->toBe(28)
        ->and($camera->eventSources()->sole()->mode)->toBe('active')
        ->and(config('app.key'))->toBe($key)
        ->and($camera->fresh()->getRawOriginal('webhook_password'))->toBe($credentials)
        ->and(DB::table('jobs')->sole()->payload)->toBe($queued)
        ->and($image->fresh()->validation_status)->toBe('valid')
        ->and($store->read($image->fresh()))->toBe($jpeg);
    $this->artisan('migrate:rollback', ['--step' => 5, '--force' => true])->assertSuccessful();
    expect(DB::table('migrations')->count())->toBe(23)
        ->and($store->read($image->fresh()))->toBe($jpeg)
        ->and(DB::table('jobs')->sole()->payload)->toBe($queued);
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
});

test('dry run validates a disabled source without HTTP or DNS and rejects incomplete activation', function () {
    $source = cgiTestSource();
    $source->update(['mode' => 'disabled']);
    $this->artisan('dahua:listen', ['source' => $source->id, '--dry-run' => true])
        ->expectsOutputToContain('configuration passed')->assertSuccessful();
    $source->update(['hardware_channel' => null]);
    $this->artisan('dahua:listen', ['source' => $source->id, '--dry-run' => true])->assertFailed();
    $this->artisan('dahua:activate-source', ['source' => $source->id])->assertFailed();
    $this->assertDatabaseHas('camera_event_sources', ['camera_id' => $source->camera_id, 'transport' => 'legacy_webhook', 'mode' => 'active']);
    Http::assertNothingSent();
});

test('late queue failure rolls back both archived frames of a normalized image', function () {
    $source = cgiTestSource('ipc', 'active');
    $store = app(CameraEventImageStore::class);
    Event::listen(JobQueued::class, function () use ($store): never {
        $event = CameraEvent::sole();
        Storage::disk('local')->assertExists([
            $store->path($event->id, 'overview'),
            $store->path($event->id, 'normalized_overview'),
        ]);
        if ($event->images()->count() !== 2) {
            throw new LogicException('Both image rows should exist before queue commit.');
        }
        throw new RuntimeException('fixture queue failure');
    });

    expect(cgiTestIngest($source, cgiTestFrame($source, syntheticIpcGap())))->toBe(IngestionResult::Unavailable);
    $this->assertDatabaseEmpty('camera_event_images');
    $this->assertDatabaseEmpty('jobs');
    $event = CameraEvent::sole();
    expect($event->ingestion_status)->toBe('failed')->and($event->ingestion_expires_at)->toBeNull();
    Storage::disk('local')->assertMissing([
        $store->path($event->id, 'overview'),
        $store->path($event->id, 'normalized_overview'),
    ]);
    $this->artisan('camera-events:reconcile')->assertSuccessful();
});

test('history retention removes normalized image lineage before cascading observations', function () {
    $source = cgiTestSource('ipc', 'active');
    expect(cgiTestIngest($source, cgiTestFrame($source, syntheticIpcGap())))->toBe(IngestionResult::Accepted);
    $event = CameraEvent::sole();
    $paths = $event->images()->pluck('storage_path')->all();
    $event->update(['status' => 'completed']);
    expect(app(CameraEventImageRetention::class)->remove($event->id, true))->toBeTrue();
    $this->assertModelMissing($event);
    $this->assertDatabaseEmpty('camera_event_observations');
    $this->assertDatabaseEmpty('camera_event_images');
    Storage::disk('local')->assertMissing($paths);
});

test('diagnostic command reconnects over Digest with an interleaved heartbeat and validates events without reserving or queuing', function (bool $forceDiagnostic) {
    $source = cgiTestSource(mode: $forceDiagnostic ? 'active' : 'diagnostic');
    $peer = (new Process([PHP_BINARY, base_path('tests/Fixtures/snap-manager-loopback.php'), 'reconnect']))->setTimeout(10);
    $peer->start();
    $address = '';
    try {
        expect($peer->waitUntil(function ($type, $output) use (&$address): bool {
            $address .= $output;

            return str_contains($address, "\n");
        }))->toBeTrue();
        $port = parse_url('http://' . trim($address), PHP_URL_PORT);
        $origin = "http://localhost:{$port}";
        $source->dahuaDevice->update(['snapshot_base_url' => $origin]);
        $this->mock(DahuaNetworkPolicy::class)->shouldReceive('check')->twice()->with($origin)->andReturn('127.0.0.2');
        $disconnects = [];
        Log::partialMock()->shouldReceive('warning')->andReturnUsing(
            function (string $message, array $context) use ($source, &$disconnects): void {
                $reason = $context['reason'] ?? '';
                if ($reason === 'cgi_source_disabled') {
                    return;
                }
                $disconnects[] = $reason;
                if ($reason !== 'cgi_stream_closed' || count($disconnects) >= 2) {
                    $source->update(['mode' => 'disabled']);
                }
            },
        );
        $this->artisan('dahua:listen', ['source' => $source->id, '--diagnostic' => $forceDiagnostic])
            ->expectsOutputToContain('event validated, correction=none, target=no')
            ->assertSuccessful();
        expect($disconnects)->toBe(['cgi_stream_closed', 'cgi_stream_closed'])->and($peer->wait())->toBe(0);
        $this->assertDatabaseEmpty('camera_events');
        $this->assertDatabaseEmpty('camera_event_observations');
        $this->assertDatabaseEmpty('camera_event_images');
        $this->assertDatabaseEmpty('jobs');
        Http::assertNothingSent();
    } finally {
        $peer->stop();
    }
})->with([false, true]);

test('a second listener for the same source cannot start while the shared lock is held', function () {
    $source = cgiTestSource();
    $disk = Storage::disk('local');
    $disk->makeDirectory('dahua-listener');
    $owner = fopen($disk->path("dahua-listener/{$source->id}.lock"), 'c');
    expect(flock($owner, LOCK_EX | LOCK_NB))->toBeTrue();
    try {
        $this->mock(DahuaNetworkPolicy::class)->shouldNotReceive('check');
        $this->artisan('dahua:listen', ['source' => $source->id])
            ->expectsOutputToContain('A listener already owns this source.')
            ->assertFailed();
    } finally {
        fclose($owner);
    }
});

test('a ranged recorder event fails closed if either validated slice is not a JPEG', function (bool $damageOverview) {
    $source = cgiTestSource('recorder', 'active');
    $overview = syntheticEventJpeg(320, 180);
    $target = syntheticEventJpeg(120, 120, 'target');
    $message = cgiTestFrame(
        $source,
        $damageOverview ? substr($overview, 0, -2) : $overview,
        $damageOverview ? $target : substr($target, 0, -2),
    );

    expect(cgiTestIngest($source, $message))->toBe(IngestionResult::Unavailable)
        ->and(CameraEvent::sole()->ingestion_status)->toBe('failed');
    $this->assertDatabaseEmpty('camera_event_images');
    $this->assertDatabaseEmpty('jobs');
    expect(Storage::disk('local')->allFiles('camera-event-images'))->toBe([]);
    Http::assertNothingSent();
})->with([false, true]);

test('recorder action profiles filter on event action and preserve distinct event IDs for one object', function () {
    $source = cgiTestSource('recorder', 'active');
    $overview = syntheticEventJpeg(320, 180);
    $target = syntheticEventJpeg(120, 120, 'target');
    $appear = ['Action' => 'Appear', 'Object.Action' => 'Stay', 'EventID' => '41', 'Object.ObjectID' => '99'];
    $cross = ['Action' => 'Cross'] + $appear;

    expect(cgiTestFrame($source, $overview, $target, $appear))->toBeNull()
        ->and(cgiTestIngest($source, cgiTestFrame($source, $overview, $target, $cross)))->toBe(IngestionResult::Accepted);
    $next = ['EventID' => '42'] + $cross;
    expect(cgiTestIngest($source, cgiTestFrame($source, $overview, $target, $next)))->toBe(IngestionResult::Accepted)
        ->and(cgiTestIngest($source, cgiTestFrame($source, $overview, $target, $next)))->toBe(IngestionResult::Ignored);

    $source->update(['action_policy' => 'event_appear']);
    $source->refresh();
    expect(cgiTestFrame($source, $overview, $target, $cross))->toBeNull()
        ->and(cgiTestFrame($source, $overview, $target, $appear))->not->toBeNull();
    $this->assertDatabaseCount('jobs', 2);
});

test('manager defaults to stopped and serializes stale operator commands without changing routes', function () {
    $source = cgiTestSource();
    $service = app(ListenerControl::class);
    $action = ListenerAction::class;
    expect(DB::table('listener_controls')->count())->toBe(0)
        ->and($service->request($source->id, $action::Start, 1, 0))->toBe('configuration_error')
        ->and($service->request($source->id, $action::Diagnose, 1, 0, 2))->toBe('invalid_duration')
        ->and($service->request($source->id, $action::Diagnose, 1, 0, 1))->toBe('queued')
        ->and($service->request($source->id, $action::Diagnose, 2, 0))->toBe('stale_command')
        ->and($service->request($source->id, $action::Start, 2, 1))->toBe('busy')
        ->and($service->request($source->id, $action::End, 2, 1))->toBe('queued')
        ->and(DB::table('listener_controls')->value('desired'))->toBe('stopped')
        ->and(DB::table('listener_commands')->count())->toBe(6)
        ->and($source->fresh()->mode)->toBe('diagnostic');
    app(SourceRoute::class)->activate($source->id);
    expect($service->request($source->id, $action::Start, 1, 2))->toBe('queued')
        ->and($service->request($source->id, $action::Start, 1, 3))->toBe('busy')
        ->and($service->request($source->id, $action::Diagnose, 2, 3))->toBe('busy')
        ->and($service->request($source->id, $action::Restart, 2, 3))->toBe('queued')
        ->and($service->request($source->id, $action::Stop, 1, 4))->toBe('queued')
        ->and($source->fresh()->mode)->toBe('active');
    Http::assertNothingSent();
});

test('managed session expires, fences stale writers and closes on first verified frame', function () {
    $s = cgiTestSource();
    $service = app(ListenerControl::class);
    $action = ListenerAction::class;
    $service->request($s->id, $action::Diagnose, 1, 0, 3);
    $session = new ManagedSession($s->id, 1, posix_getppid(), true);
    $hash = SourceRoute::signature($s);
    expect($session->current($hash))->toBeTrue();
    $session->headers(true);
    $session->heartbeat();
    expect($session->report(['overview' => [640, 480]]))->toBeTrue()
        ->and($session->current($hash))->toBeFalse()
        ->and(DB::table('listener_controls')->value('desired'))->toBe('stopped');
    $service->request($s->id, $action::Diagnose, 1, 1, 3);
    expect(fn () => $session->failure('cgi_authentication_failed'))->toThrow(UnexpectedValueException::class);
    DB::table('listener_controls')->update(['until_at' => time() - 1]);
    expect((new ManagedSession($s->id, 2, posix_getppid(), true))->current($hash))->toBeFalse();
});

test('subscription identity ignores display data and changes with credentials or policy', function () {
    $s = cgiTestSource();
    $hash = SourceRoute::signature($s);
    $s->update(['name' => 'Changed']);
    $s->dahuaDevice->update(['name' => 'Renamed']);
    expect(SourceRoute::signature($s->fresh('dahuaDevice')))->toBe($hash);
    $s->dahuaDevice->update(['snapshot_password' => 'synthetic-rotated']);
    $new = SourceRoute::signature($s->fresh('dahuaDevice'));
    expect($new)->not->toBe($hash);
    $s->update(['hardware_rule_id' => 9]);
    expect(SourceRoute::signature($s->fresh('dahuaDevice')))->not->toBe($new);
});

test('subscription page checks configuration without HTTP or credentials in markup', function () {
    $s = cgiTestSource();
    $this->get('/admin/subscriptions')->assertRedirect();
    $this->actingAs(User::factory()->create());
    Livewire\Livewire::test(Subscriptions::class)
        ->assertSee($s->camera->name)->assertDontSee($s->dahuaDevice->snapshot_password)
        ->call('command', $s->id, 'check', 0)->assertSee('без подключения')
        ->call('command', $s->id, 'diagnose', 0)->assertSee('Остановить диагностику');
    Http::assertNothingSent();
});

test('authentication rejection survives a manager restart but explicit operator revision clears the latch', function () {
    $s = cgiTestSource('ipc', 'active');
    $service = app(ListenerControl::class);
    $action = ListenerAction::class;
    $service->request($s->id, $action::Start, 1, 0);
    $session = new ManagedSession($s->id, 1, posix_getppid(), false);
    $signature = SourceRoute::signature($s);
    expect($session->current($signature))->toBeTrue();
    $session->failure('cgi_authentication_failed');
    expect($session->current($signature))->toBeFalse()
        ->and($session::blocked($s->id, 1, $signature))->toBeTrue()
        ->and(DB::table('listener_commands')->value('result'))->toBe('authentication_failed')
        ->and($service->request($s->id, $action::Restart, 1, 1))->toBe('queued')
        ->and($session::blocked($s->id, 2, $signature))->toBeFalse();
});

test('legacy compose service yields to the manager before opening a CGI connection', function () {
    Storage::disk('local')->makeDirectory('dahua-listener');
    $lock = fopen(Storage::disk('local')->path('dahua-listener/manager.lock'), 'ce');
    expect(flock($lock, LOCK_EX | LOCK_NB))->toBeTrue();
    try {
        $this->artisan('dahua:listen', ['source' => 1, '--standalone' => true])
            ->expectsOutput('Manager slot unavailable. Standalone service stopped.')
            ->assertSuccessful();
        $this->artisan('dahua:manage')->assertFailed();
    } finally {
        fclose($lock);
    }
});

test('managed heartbeat requires the current parent and never writes each pulse to PostgreSQL', function () {
    $source = cgiTestSource();
    $service = app(ListenerControl::class);
    $service->request($source->id, ListenerAction::Diagnose, 1, 0);
    $parent = posix_getppid();
    $session = new ManagedSession($source->id, 1, $parent, true);
    $other = new ManagedSession($source->id, 1, $parent + 1, true);
    expect($other->current(SourceRoute::signature($source)))->toBeFalse()
        ->and($session->current(SourceRoute::signature($source)))->toBeTrue();
    $session->headers(true);
    $start = hrtime(true) - 21_000_000_000;
    expect(fn () => $session->checkDeadline($start))->toThrow(UnexpectedValueException::class, 'cgi_heartbeat_timeout');
    $session->heartbeat();
    $session->checkDeadline($start);
    DB::enableQueryLog();
    try {
        $session->heartbeat();
        expect(DB::getQueryLog())->toBeEmpty();
    } finally {
        DB::disableQueryLog();
    }
    $session->headers(true);
    expect(fn () => $session->checkDeadline($start))->toThrow(UnexpectedValueException::class, 'cgi_heartbeat_timeout');
});

test('a running control prevents destructive rollback and a disabled camera blocks new diagnostics', function () {
    $source = cgiTestSource();
    $service = app(ListenerControl::class);
    $action = ListenerAction::class;
    $source->camera->update(['is_active' => false]);
    expect($service->request($source->id, $action::Diagnose, 1, 0))->toBe('configuration_error');
    $source->camera->update(['is_active' => true]);
    expect($service->request($source->id, $action::Diagnose, 1, 0))->toBe('queued');
    $migration = require database_path('migrations/2026_12_27_110000_create_listener_controls.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Stop managed listeners before rollback.')
        ->and(DB::table('listener_controls')->value('desired'))->toBe('running');
});
