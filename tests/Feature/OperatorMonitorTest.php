<?php

use App\Filament\Widgets\OverviewStats;
use App\Models\Camera;
use App\Models\CameraEvent;
use App\Models\User;
use App\Services\CameraEvents\Images\CameraEventImageStore;
use App\Services\CameraEvents\Images\CameraEventImageValidator;
use App\Services\DahuaCgi\ListenerStatus;
use App\Services\OperatorMonitor;
use App\Services\ProcessPulse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__ . '/../Fixtures/synthetic-jpeg.php';

uses(RefreshDatabase::class);

test('monitoring stays offline, does not expose secrets and refreshes the database cache', function () {
    Storage::fake('local');
    Http::fake();
    config(['cache.default' => 'database', 'services.max.token' => 'secret-for-monitor']);
    $camera = Camera::factory()->create(['is_active' => true, 'channel' => 1, 'snapshot_base_url' => 'http://192.168.10.8', 'snapshot_username' => 'hidden-user', 'snapshot_password' => 'hide-me']);
    config(['services.dahua.allowed_networks' => '192.168.10.8/32', 'services.dahua.allowed_ports' => '80']);
    $this->actingAs(User::factory()->create());
    $this->get('/admin')->assertOk()->assertSee('Нет активных получателей')->assertDontSee('Нет устройства и корректного')->assertDontSee('secret-for-monitor')->assertDontSee('hidden-user')->assertDontSee('hide-me');
    $this->get('/admin')->assertOk()->assertSee('Последняя доставка');
    $e = CameraEvent::factory()->create(['camera_id' => $camera->id]);
    foreach (['unknown', 'failed', 'retry', 'pending', 'sending', 'preparing', 'sent', 'cancelled'] as $i => $status) {
        DB::table('max_deliveries')->insert(['camera_event_id' => $e->id, 'client_id' => $i + 1, 'binding_id' => $i + 1, 'chat_id' => $i + 1, 'status' => $status, 'created_at' => now(), 'next_attempt_at' => $status === 'retry' ? time() + 100 : null, 'delivered_at' => $status === 'sent' ? time() : null]);
    }
    Livewire::test(OverviewStats::class)->call('refreshPanel')->assertSee('Сверьте с получателями · 1')->assertSee('В работе · 4')->assertSee('Запланировано повторов · 1')->assertSee('Успех · 50%')->set('period', 'month')->assertSee('Динамика');
    CameraEvent::factory()->create(['camera_name' => 'Иная камера']);
    $this->get(route('events.index', ['delivery' => 'unknown']))->assertOk()->assertSee($e->camera_name)->assertDontSee('Иная камера');
    Http::assertNothingSent();
    expect(DB::table('jobs')->count())->toBe(0);
});

test('clock windows use the application day and include the exact 24 hour boundary', function () {
    $this->travelTo(now()->startOfDay()->addHours(2));
    foreach ([now()->subDay()->subSecond(), now()->subDay(), today()->subSecond(), today()] as $time) {
        CameraEvent::factory()->create(['created_at' => $time]);
    }
    $m = app(OperatorMonitor::class);
    expect($m->totals()['events']['today'])->toBe(1)
        ->and($m->totals()['events']['recent'])->toBe(3)
        ->and(array_sum(array_column($m->history('day')['series'], 'events')))->toBe(3)
        ->and($m->history('week')['series'])->toHaveCount(7)
        ->and($m->history('month')['series'])->toHaveCount(30);
});

test('pulse expires independently of queue size and status files need an owner', function () {
    $disk = Storage::fake('local');
    expect(ProcessPulse::status('worker', 120)[0])->toBe('unknown');
    event(new Looping('database', 'default'));
    expect(ProcessPulse::status('worker', 120)[0])->toBe('ok');
    touch($disk->path('monitor-worker'), time() - 120);
    expect(ProcessPulse::status('worker', 120)[0])->toBe('stale');
    $disk->makeDirectory('dahua-listener');
    ListenerStatus::store(99, 'connected');
    ListenerStatus::metrics(99, ['accepted' => 4, 'invalid' => 2], time(), 'unsafe?token');
    expect(ListenerStatus::summary(99))->toMatchArray(['state' => 'stopped', 'error' => null, 'accepted' => 4, 'errors' => 2]);
    ListenerStatus::store(99, 'authentication_failed');
    expect(ListenerStatus::summary(99)['state'])->toBe('authentication_failed');
});

test('thumbnail requires a selected private image and an authenticated operator', function () {
    Storage::fake('local');
    $e = CameraEvent::factory()->create();
    $jpeg = syntheticEventJpeg(640, 320);
    $info = app(CameraEventImageValidator::class)->validate($jpeg);
    $path = app(CameraEventImageStore::class)->publish($e->id, 'overview', $jpeg, $info);
    $image = $e->images()->create($info + ['kind' => 'overview', 'storage_path' => $path]);
    $url = route('events.images.show', [$e, $image, 'thumbnail' => 1]);
    $this->get($url)->assertRedirect();
    $this->actingAs(User::factory()->create())->get($url)->assertNotFound();
    $image->update(['selected_for_max' => true]);
    $result = $this->get($url)->assertOk();
    expect(getimagesizefromstring($result->getContent())[0])->toBe(160);
});

test('empty configuration and old scheduler do not report a healthy deployment', function () {
    $disk = Storage::fake('local');
    config(['services.max.token' => null]);
    ProcessPulse::beat('scheduler');
    touch($disk->path('monitor-scheduler'), time() - 150);
    $report = app(OperatorMonitor::class)->read('today', true);
    expect($report['components']['Scheduler'][0])->toBe('stale')
        ->and($report['components']['MAX Bot API'][0])->toBe('disabled')
        ->and($report['components']['Dahua CGI'][0])->toBe('disabled')
        ->and($report['components']['Worker'][0])->toBe('unknown')
        ->and($report['last'])->toBeNull();
});

test('missing monitoring tables report an unavailable state without exception details', function () {
    config(['queue.failed.table' => 'private_table_absent']);
    $this->actingAs(User::factory()->create());
    DB::beginTransaction();
    try {
        $data = app(OverviewStats::class)->render()->getData();
    } finally {
        DB::rollBack();
    }
    expect($data)->toBe(['unavailable' => true]);
});
