<?php

namespace Tests\Feature;

use App\Models\Camera;
use App\Models\CameraEvent;
use App\Models\CameraEventSource;
use App\Models\DahuaDevice;
use App\Services\CameraEvents\CameraEventIngestion;
use App\Services\CameraEvents\Images\CameraEventImageStore;
use App\Services\CameraEvents\Images\DahuaJpegNormalizer;
use App\Services\CameraEvents\IngestionResult;
use App\Services\DahuaCgi\SourceRoute;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CameraEventConcurrencyTest extends TestCase
{
    private string $schema;

    private string $storageRoot;

    private string $originalConnection;

    protected function setUp(): void
    {
        parent::setUp();

        // Each child process commits to this isolated schema on the test server.
        $this->originalConnection = DB::getDefaultConnection();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('testing', DB::connection()->getDatabaseName());
        $this->schema = 'phase3_' . bin2hex(random_bytes(6));
        $this->storageRoot = storage_path('framework/testing/' . $this->schema);
        DB::statement('CREATE SCHEMA ' . $this->schema);
        config([
            'database.connections.phase3' => array_replace(config("database.connections.{$this->originalConnection}"), [
                'search_path' => $this->schema,
            ]),
            'filesystems.disks.local.root' => $this->storageRoot,
        ]);
        DB::setDefaultConnection('phase3');
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        Http::preventStrayRequests();
        Http::fake(['http://camera.test/*' => Http::response(file_get_contents(base_path('tests/Fixtures/scene.jpg')), 200, ['Content-Type' => 'image/jpeg'])]);
    }

    protected function tearDown(): void
    {
        if (isset($this->schema)) {
            DB::purge('phase3');
            DB::setDefaultConnection($this->originalConnection);
            DB::statement('DROP SCHEMA ' . $this->schema . ' CASCADE');
            File::deleteDirectory($this->storageRoot);
        }

        parent::tearDown();
    }

    public function test_a_second_process_observes_the_reserved_request_without_dispatching(): void
    {
        $source = $this->source('netsdk');
        $at = CarbonImmutable::parse('2026-12-10T12:00:00Z');
        [$process, $stdin] = $this->startCapture($source, $at, 'request-a');

        try {
            $this->assertSame('capturing', CameraEvent::sole()->ingestion_status);
            $this->assertDatabaseEmpty('jobs');
            $this->travelTo($at);
            $this->assertSame(IngestionResult::Ignored, $this->ingest($source, $at, 'request-a'));
            $this->assertDatabaseCount('camera_event_observations', 1);
            Http::assertNothingSent();

            $stdin->close();
            $this->assertSame(0, $process->wait(), $process->getErrorOutput());
            $this->assertStringContainsString('Accepted', $process->getOutput());
            $this->assertDatabaseCount('jobs', 1);
            $this->assertSame('queued', CameraEvent::sole()->ingestion_status);
        } finally {
            $process->stop();
        }
    }

    public function test_simultaneous_reservations_wait_for_the_first_postgresql_transaction(): void
    {
        $source = $this->source('netsdk');
        $at = CarbonImmutable::parse('2026-12-10T12:00:00Z');
        [$first, $firstInput] = $this->startCapture($source, $at, 'in-flight', pause: 'transaction');

        try {
            [$second, $secondInput] = $this->startCapture($source, $at, 'in-flight', pause: 'none');
            $secondInput->close();

            try {
                $deadline = microtime(true) + 3;
                do {
                    $waiting = DB::scalar(<<<'SQL'
                        SELECT EXISTS (
                            SELECT 1 FROM pg_stat_activity
                            WHERE application_name = ?
                                AND cardinality(pg_blocking_pids(pid)) > 0
                        )
                        SQL, [$this->schema . '_none']);
                    if ($waiting) {
                        break;
                    }
                    usleep(10000);
                } while (microtime(true) < $deadline);

                $this->assertTrue($waiting, 'The independent PostgreSQL session should wait for the first reservation.');
                $this->assertDatabaseEmpty('camera_events');

                $firstInput->close();
                $this->assertSame(0, $first->wait(), $first->getErrorOutput());
                $this->assertSame(0, $second->wait(), $second->getErrorOutput());
                $this->assertStringContainsString('Accepted', $first->getOutput());
                $this->assertStringContainsString('Ignored', $second->getOutput());
                $this->assertDatabaseCount('camera_event_observations', 1);
                $this->assertDatabaseCount('jobs', 1);
            } finally {
                $second->stop();
            }
        } finally {
            $first->stop();
        }
    }

    public function test_expired_legacy_owner_cannot_release_a_newer_claim(): void
    {
        $source = $this->source('legacy_webhook');
        $at = CarbonImmutable::parse('2026-12-10T12:00:00Z');
        [$process, $stdin] = $this->startCapture($source, $at, null, fail: true);

        try {
            $this->travelTo($at->addSeconds(6));
            $this->assertSame(IngestionResult::Accepted, $this->ingest($source, $at->addSeconds(6)));
            $newOwner = CameraEvent::latest('id')->firstOrFail();

            $stdin->close();
            $this->assertSame(0, $process->wait(), $process->getErrorOutput());
            $this->assertStringContainsString('Unavailable', $process->getOutput());
            $this->assertSame($newOwner->id, DB::table('camera_event_legacy_claims')->sole()->camera_event_id);

            $this->assertSame(IngestionResult::Ignored, $this->ingest($source, $at->addSeconds(6)));
            $this->assertDatabaseCount('camera_events', 2);
            $this->assertDatabaseCount('jobs', 1);
            Storage::disk('local')->assertExists(app(CameraEventImageStore::class)->path($newOwner->id, 'fallback_snapshot'));
        } finally {
            $process->stop();
        }
    }

    public function test_recovery_revokes_an_expired_capture_before_its_late_jpeg_arrives(): void
    {
        $source = $this->source('netsdk');
        $at = CarbonImmutable::parse('2026-12-10T12:00:00Z');
        [$process, $stdin] = $this->startCapture($source, $at, 'interrupted');

        try {
            $event = CameraEvent::sole();
            $this->travelTo($at->addMinutes(2));
            $this->artisan('camera-events:reconcile')->expectsOutputToContain('Reconciled 1')->assertSuccessful();
            $stdin->close();

            $this->assertSame(0, $process->wait(), $process->getErrorOutput());
            $this->assertStringContainsString('Unavailable', $process->getOutput());
            $this->assertSame('failed', $event->fresh()->ingestion_status);
            $this->assertDatabaseEmpty('jobs');
            Storage::disk('local')->assertMissing(app(CameraEventImageStore::class)->path($event->id, 'fallback_snapshot'));
        } finally {
            $process->stop();
        }
    }

    public function test_crash_after_archive_rename_rolls_back_metadata_and_reconciliation_removes_the_jpeg(): void
    {
        $source = $this->source('netsdk');
        $at = CarbonImmutable::parse('2026-12-10T12:00:00Z');
        [$process] = $this->startCapture($source, $at, 'crashed-after-publication', pause: 'published');

        try {
            $event = CameraEvent::sole();
            $path = app(CameraEventImageStore::class)->path($event->id, 'fallback_snapshot');
            Storage::disk('local')->assertExists($path);
            $this->assertSame('capturing', $event->ingestion_status);
            $this->assertDatabaseEmpty('camera_event_images');
            $this->assertDatabaseEmpty('jobs');

            $process->stop(0, 9);
            $this->travelTo($at->addMinutes(2));
            $this->artisan('camera-events:reconcile')->expectsOutputToContain('Reconciled 1')->assertSuccessful();

            Storage::disk('local')->assertMissing($path);
            $this->assertSame('failed', $event->fresh()->ingestion_status);
            $this->assertDatabaseEmpty('camera_event_images');
            $this->assertDatabaseEmpty('jobs');
        } finally {
            $process->stop();
        }
    }

    public function test_crash_after_publishing_both_compatibility_files_is_reconciled(): void
    {
        $source = $this->source('legacy_webhook');
        $source->camera->update(['dahua_device_id' => DahuaDevice::factory()->create([
            'snapshot_base_url' => 'http://camera.test',
            'snapshot_jpeg_profile' => DahuaJpegNormalizer::COM_PADDING,
        ])->id]);
        $at = CarbonImmutable::parse('2026-12-10T12:00:00Z');
        [$process] = $this->startCapture($source, $at, null, pause: 'normalized');

        try {
            $event = CameraEvent::sole();
            $archive = app(CameraEventImageStore::class);
            $paths = [$archive->path($event->id, 'fallback_snapshot'), $archive->path($event->id, 'normalized_snapshot')];
            Storage::disk('local')->assertExists($paths);
            $this->assertDatabaseEmpty('camera_event_images');
            $this->assertDatabaseEmpty('jobs');

            $process->stop(0, 9);
            $this->travelTo($at->addMinutes(2));
            $this->artisan('camera-events:reconcile')->expectsOutputToContain('Reconciled 1')->assertSuccessful();
            Storage::disk('local')->assertMissing($paths);
            $this->assertSame('failed', $event->fresh()->ingestion_status);
            $this->assertDatabaseEmpty('jobs');
        } finally {
            $process->stop();
        }
    }

    public function test_competing_route_switches_serialize_with_one_active_source(): void
    {
        config(['services.dahua.allowed_networks' => '10.77.0.0/24', 'services.dahua.allowed_ports' => '80,443']);
        $legacy = $this->source('legacy_webhook');
        $camera = $legacy->camera;
        $settings = [
            'name' => 'CGI fixture', 'transport' => 'cgi', 'analytics_origin' => 'camera',
            'dahua_device_id' => DahuaDevice::factory()->create()->id, 'source_channel' => 1,
            'hardware_channel' => 0, 'hardware_rule_id' => 1, 'rule_code' => 'line', 'image_layout' => 'single',
            'event_code' => 'CrossLineDetection', 'action_policy' => 'object_appear', 'mode' => 'diagnostic',
        ];
        $first = $camera->eventSources()->create($settings);
        $second = $camera->eventSources()->create($settings);
        $script = <<<'PHP_CODE'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            config([
                'database.connections.pgsql.search_path' => $argv[1],
                'services.dahua.allowed_networks' => '10.77.0.0/24',
                'services.dahua.allowed_ports' => '80,443',
            ]);
            Illuminate\Support\Facades\DB::selectOne("select set_config('application_name', ?, false)", [$argv[1] . '_switch']);
            fwrite(STDOUT, "READY\n");
            fflush(STDOUT);
            $app->make(App\Services\DahuaCgi\SourceRoute::class)->activate((int) $argv[2]);
            PHP_CODE;
        $child = (new Process([PHP_BINARY, '-r', $script, $this->schema, (string) $second->id], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'testing', 'DB_URL' => '',
        ]))->setTimeout(12);

        try {
            DB::transaction(function () use ($first, $child): void {
                app(SourceRoute::class)->activate($first->id);
                $child->start();
                $this->assertTrue($child->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'READY')));
                $deadline = microtime(true) + 3;
                do {
                    $waiting = DB::scalar(<<<'SQL'
                        SELECT EXISTS (
                            SELECT 1 FROM pg_stat_activity
                            WHERE application_name = ?
                                AND cardinality(pg_blocking_pids(pid)) > 0
                        )
                        SQL, [$this->schema . '_switch']);
                    if ($waiting) {
                        break;
                    }
                    usleep(10000);
                } while (microtime(true) < $deadline);
                $this->assertTrue($waiting);
            });
            $this->assertSame(0, $child->wait(), $child->getErrorOutput());
            $this->assertSame($second->id, $camera->eventSources()->where('mode', 'active')->sole()->id);
            $this->assertSame('disabled', $first->fresh()->mode);
            $this->assertSame('disabled', $legacy->fresh()->mode);
            $this->assertDatabaseEmpty('jobs');
        } finally {
            $child->stop();
        }
    }

    public function test_retention_defers_to_a_file_lock_owned_by_an_independent_process(): void
    {
        $event = CameraEvent::factory()->create(['status' => 'completed', 'uses_image_archive' => true, 'image_cleanup' => 'history']);
        $path = app(CameraEventImageStore::class)->path($event->id, 'overview');
        Storage::disk('local')->put($path . '.part', 'interrupted archive write');

        $script = <<<'PHP_CODE'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            config(['filesystems.disks.local.root' => $argv[1], 'database.connections.pgsql.search_path' => $argv[3]]);
            $event = App\Models\CameraEvent::findOrFail((int) $argv[2]);
            $app->make(App\Services\CameraEventSnapshotStore::class)
                ->withCaptureLock($event->id, static function (): bool {
                    fwrite(STDOUT, "LOCKED\n");
                    fflush(STDOUT);
                    stream_get_contents(STDIN);

                    return true;
                });
            PHP_CODE;
        $input = new InputStream;
        $process = (new Process([PHP_BINARY, '-r', $script, $this->storageRoot, (string) $event->id, $this->schema], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'testing', 'DB_URL' => '',
        ]))->setInput($input)->setTimeout(15);
        $process->start();

        try {
            $this->assertTrue($process->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'LOCKED')));
            $this->artisan('camera-events:reconcile')->assertSuccessful();
            $this->assertModelExists($event);
            Storage::disk('local')->assertExists($path . '.part');
            $input->close();
            $this->assertSame(0, $process->wait(), $process->getErrorOutput());
            $this->artisan('camera-events:reconcile')->assertSuccessful();
            $this->assertModelMissing($event);
            Storage::disk('local')->assertMissing($path . '.part');
        } finally {
            $process->stop();
        }
    }

    private function source(string $transport): CameraEventSource
    {
        $camera = Camera::factory()->create(['channel' => 13, 'is_active' => true]);
        $camera->rules()->create(['code' => 'line', 'title' => 'Line']);

        if ($transport !== 'legacy_webhook') {
            $camera->eventSources()->where('transport', 'legacy_webhook')->update(['mode' => 'disabled']);
        }

        return $transport === 'legacy_webhook'
            ? $camera->eventSources()->sole()
            : $camera->eventSources()->create([
                'name' => 'Synthetic input', 'transport' => $transport, 'mode' => 'active', 'analytics_origin' => 'camera',
                'source_channel' => 13,
            ]);
    }

    private function ingest(CameraEventSource $source, CarbonImmutable $at, ?string $requestId = null): IngestionResult
    {
        $input = ['event_type' => 'ivs', 'source_rule_code' => 'line', 'source_channel' => 13];
        if ($requestId !== null) {
            $input['request_id'] = $requestId;
        }

        return app(CameraEventIngestion::class)->ingest($source->id, $input, $at);
    }

    /** @return array{Process, InputStream} */
    private function startCapture(
        CameraEventSource $source,
        CarbonImmutable $at,
        ?string $requestId,
        bool $fail = false,
        string $pause = 'capture',
    ): array {
        $script = <<<'PHP_CODE'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

            [$script, $schema, $root, $sourceId, $receipt, $requestId, $fail, $pause] = $argv;
            config([
                'database.connections.pgsql.search_path' => $schema,
                'filesystems.disks.local.root' => $root,
            ]);
            $time = Carbon\CarbonImmutable::parse($receipt);
            Illuminate\Support\Facades\Date::setTestNow($time);
            Illuminate\Support\Facades\DB::selectOne("select set_config('application_name', ?, false)", [$schema . '_' . $pause]);
            $wait = static function (): void {
                fwrite(STDOUT, "RESERVED\n");
                fflush(STDOUT);
                stream_get_contents(STDIN);
            };
            if ($pause === 'transaction') {
                App\Models\CameraEventObservation::created($wait);
            } elseif (in_array($pause, ['published', 'normalized'], true)) {
                App\Models\CameraEventImage::created($wait);
            } elseif ($pause === 'none') {
                fwrite(STDOUT, "STARTED\n");
                fflush(STDOUT);
            }
            Illuminate\Support\Facades\Http::preventStrayRequests();
            Illuminate\Support\Facades\Http::fake(['http://camera.test/*' => function () use ($fail, $pause, $wait) {
                if ($pause === 'capture') {
                    $wait();
                }

                $jpeg = file_get_contents(base_path('tests/Fixtures/scene.jpg'));
                if ($pause === 'normalized') {
                    require_once base_path('tests/Fixtures/synthetic-dahua-jpeg.php');
                    $jpeg = syntheticIpcGap();
                }

                return Illuminate\Support\Facades\Http::response($jpeg, (int) $fail ? 500 : 200, ['Content-Type' => 'image/jpeg']);
            }]);
            $input = ['event_type' => 'ivs', 'source_rule_code' => 'line', 'source_channel' => 13];
            if ($requestId !== '') {
                $input['request_id'] = $requestId;
            }

            echo $app->make(App\Services\CameraEvents\CameraEventIngestion::class)
                ->ingest((int) $sourceId, $input, $time)->name . PHP_EOL;
            PHP_CODE;

        $process = new Process([
            PHP_BINARY, '-r', $script, $this->schema, $this->storageRoot,
            (string) $source->id, $at->toIso8601String(), $requestId ?? '', (string) (int) $fail, $pause,
        ], base_path(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'testing', 'DB_URL' => '']);
        $stdin = new InputStream;
        $process->setInput($stdin)->setTimeout(15)->start();

        $signal = $pause === 'none' ? 'STARTED' : 'RESERVED';
        if (! $process->waitUntil(fn (string $type, string $output): bool => str_contains($output, $signal))) {
            $process->stop();
            $this->fail($process->getOutput() . $process->getErrorOutput());
        }

        return [$process, $stdin];
    }
}
