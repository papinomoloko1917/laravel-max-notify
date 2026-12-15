<?php

use App\Models\Camera;
use App\Models\CameraEvent;
use App\Models\DahuaDevice;
use App\Services\CameraEvents\CameraEventIngestion;
use App\Services\CameraEvents\IngestionResult;
use App\Services\DahuaCgi\SnapEvent;
use App\Services\DahuaCgi\SourceRoute;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

test('CGI ingestion fails closed on a PostgreSQL connection error and queues an exact replay once after recovery', function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    config(['services.dahua.allowed_networks' => '10.77.0.0/24', 'services.dahua.allowed_ports' => '80,443']);
    $camera = Camera::factory()->create(['channel' => 1, 'is_active' => true]);
    $camera->rules()->create(['code' => 'line', 'title' => 'Line']);
    $source = $camera->eventSources()->create([
        'name' => 'CGI availability fixture',
        'transport' => 'cgi',
        'analytics_origin' => 'camera',
        'dahua_device_id' => DahuaDevice::factory()->create()->id,
        'source_channel' => 1,
        'hardware_channel' => 0,
        'hardware_rule_id' => 1,
        'rule_code' => 'line',
        'image_layout' => 'single',
        'event_code' => 'CrossLineDetection',
        'action_policy' => 'object_appear',
        'mode' => 'diagnostic',
    ]);
    app(SourceRoute::class)->activate($source->id);
    $source = $source->fresh('dahuaDevice');

    $message = SnapEvent::normalize($source, [
        'EventBaseInfo.Code' => 'CrossLineDetection',
        'EventBaseInfo.Action' => 'Start',
        'Channel' => '0',
        'RuleID' => '1',
        'EventID' => 'cgireplay',
        'CountInGroup' => '1',
        'Object.Action' => 'Appear',
    ], file_get_contents(base_path('tests/Fixtures/scene.jpg')));
    expect($message)->not->toBeNull();
    [$input, $images] = $message;
    $signature = SourceRoute::signature($source);
    $ingestion = app(CameraEventIngestion::class);
    $ingest = fn () => $ingestion->ingest(
        $source->id, $input, CarbonImmutable::now(), $camera->id, images: $images, cgiConfiguration: $signature,
    );

    $originalConnection = DB::getDefaultConnection();
    $unavailable = 'cgi_unavailable_fixture';
    config(["database.connections.{$unavailable}" => [
        'driver' => 'pgsql',
        // A missing Unix socket exercises the real connection failure without touching the test server.
        'host' => sys_get_temp_dir() . '/dahua-pg-' . bin2hex(random_bytes(16)),
        'database' => 'cgi_fixture',
        'username' => 'cgi_fixture',
    ]]);
    try {
        DB::setDefaultConnection($unavailable);
        expect($ingest())->toBe(IngestionResult::Unavailable);
    } finally {
        DB::setDefaultConnection($originalConnection);
        DB::purge($unavailable);
    }

    $this->assertDatabaseEmpty('camera_events');
    $this->assertDatabaseEmpty('jobs');
    expect(Storage::disk('local')->allFiles())->toBe([])
        ->and($ingest())->toBe(IngestionResult::Accepted)
        ->and($ingest())->toBe(IngestionResult::Ignored)
        ->and(CameraEvent::sole()->ingestion_status)->toBe('queued');

    $this->assertDatabaseCount('jobs', 1);
    $this->assertDatabaseCount('camera_event_observations', 1);
    Http::assertNothingSent();
});
