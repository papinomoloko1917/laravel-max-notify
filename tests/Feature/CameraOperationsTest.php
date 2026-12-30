<?php

use App\Filament\Resources\Cameras\Pages\ListCameras;
use App\Models\Camera;
use App\Models\CameraEvent;
use App\Models\Client;
use App\Models\DahuaDevice;
use App\Models\User;
use App\Services\CameraOperations;
use App\Services\MaxDelivery\DeliveryLedger;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('refuses guest bulk requests', function () {
    $ids = [Camera::factory()->create()->id];
    expect(fn () => app(CameraOperations::class)->apply('delete', $ids, CameraOperations::stamp($ids), [], true))->toThrow(HttpException::class);
    $this->assertDatabaseCount('cameras', 1);
});

it('only touches selected cameras and keeps retained binding IDs while fencing past events', function () {
    $this->actingAs(User::factory()->create());
    $ids = Camera::factory(2)->create()->modelKeys();
    $outside = Camera::factory()->create();
    [$a,$b] = Client::factory(2)->create();
    $outside->clients()->attach($a);
    $old = CameraEvent::factory()->create(['camera_id' => $ids[0]]);
    $apply = fn ($op, $clients) => app(CameraOperations::class)->apply($op, $ids, CameraOperations::stamp($ids), $clients);
    $apply('add', [$a->id, $b->id]);
    $links = DB::table('camera_client')->where('client_id', $a->id)->orderBy('id')->pluck('id')->all();
    $apply('add', [$a->id]);
    $apply('remove', [$b->id]);
    $apply('replace', [$a->id]);
    DeliveryLedger::snapshot($old);
    expect($old->deliveries()->count())->toBe(0)->and(DB::table('camera_client')->orderBy('id')->pluck('id')->all())->toBe($links);
    $this->assertDatabaseCount('clients', 2);
    $this->assertDatabaseCount('camera_operations', 4);
});

it('requires a new confirmation after a concurrent edit and explicitly confirms the last camera', function () {
    $this->actingAs(User::factory()->create());
    $camera = Camera::factory()->create();
    $ids = [$camera->id];
    $stamp = CameraOperations::stamp($ids);
    $camera->clients()->attach(Client::factory()->create());
    $service = app(CameraOperations::class);
    expect(fn () => $service->apply('delete', $ids, $stamp, [], true))->toThrow(DomainException::class, 'Список изменился')
        ->and(fn () => $service->apply('delete', $ids, CameraOperations::stamp($ids)))->toThrow(DomainException::class, 'Подтвердите');
    $this->assertDatabaseCount('cameras', 1);
});

it('can delete filtered cameras across pages, cancel, and add the channel again', function () {
    $this->actingAs(User::factory()->create());
    $device = DahuaDevice::factory()->create();
    $rows = Camera::factory(14)->for($device)->sequence(fn ($s) => ['channel' => $s->index + 1])->create();
    $outside = Camera::factory()->create();
    $page = Livewire::test(ListCameras::class)->filterTable('dahua_device_id', $device->id)
        ->assertCountTableRecords(14)->assertCanNotSeeTableRecords([$outside])
        ->mountTableBulkAction('deleteSelected', $rows)->call('unmountAction');
    $this->assertDatabaseCount('cameras', 15);
    $page->callTableBulkAction('deleteSelected', $rows);
    expect(Camera::sole()->is($outside))->toBeTrue();
    $new = Camera::factory()->for($device)->create(['channel' => 1]);
    expect($rows->contains($new))->toBeFalse();
});

it('refuses incomplete cameras and preserves the active route on enable and disable', function () {
    config(['services.max.token' => 'fake', 'services.dahua.allowed_networks' => '10.77.0.0/24', 'services.dahua.allowed_ports' => '80']);
    $this->actingAs(User::factory()->create());
    $camera = Camera::factory()->create(['channel' => 7, 'snapshot_base_url' => 'http://10.77.0.3', 'is_active' => false]);
    $ids = [$camera->id];
    $apply = fn ($op) => app(CameraOperations::class)->apply($op, $ids, CameraOperations::stamp($ids));
    expect(fn () => $apply('enable'))->toThrow(DomainException::class, 'получателей');
    $camera->clients()->attach(Client::factory()->create());
    $apply('enable');
    expect($camera->refresh()->is_active)->toBeTrue();
    $apply('disable');
    expect($camera->refresh()->is_active)->toBeFalse()->and($camera->eventSources()->sole()->mode)->toBe('active');
});

it('requires explicit confirmation to delete the entire application list', function () {
    $this->actingAs(User::factory()->create());
    $rows = Camera::factory(11)->create();
    Livewire::test(ListCameras::class)->callTableBulkAction('deleteSelected', $rows, ['all' => false]);
    $this->assertDatabaseCount('cameras', 11);
    Livewire::test(ListCameras::class)->callTableBulkAction('deleteSelected', $rows, ['all' => true]);
    $this->assertDatabaseCount('cameras', 0);
});

it('stops managed processes when disabling or deleting a camera', function () {
    $this->actingAs(User::factory()->create());
    $camera = Camera::factory()->create();
    $source = $camera->eventSources()->create(['transport' => 'cgi', 'analytics_origin' => 'camera', 'name' => 'Fixture']);
    $controls = DB::table('listener_controls');
    $controls->insert(['source_id' => $source->id, 'desired' => 'running', 'state' => 'connected', 'revision' => 2]);
    $ids = [$camera->id];
    app(CameraOperations::class)->apply('disable', $ids, CameraOperations::stamp($ids));
    expect($controls->first()->desired)->toBe('stopped')->and($controls->first()->revision)->toBe(3);
    app(CameraOperations::class)->apply('delete', $ids, CameraOperations::stamp($ids), [], true);
    $this->assertDatabaseCount('listener_controls', 0);
});

it('filters by recipient presence and incomplete setup', function () {
    $this->actingAs(User::factory()->create());
    $ready = Camera::factory()->create(['is_active' => true]);
    $ready->clients()->attach(Client::factory()->create());
    $empty = Camera::factory()->create(['is_active' => false]);
    Livewire::test(ListCameras::class)->filterTable('recipients', true)->assertCanSeeTableRecords([$ready])->assertCanNotSeeTableRecords([$empty]);
    Livewire::test(ListCameras::class)->filterTable('incomplete')->assertCanSeeTableRecords([$empty])->assertCanNotSeeTableRecords([$ready]);
});

it('prevents dropping the audit or the binding fence during rollback', function () {
    $this->actingAs(User::factory()->create());
    $ids = [Camera::factory()->create()->id];
    app(CameraOperations::class)->apply('disable', $ids, CameraOperations::stamp($ids));
    $migration = require database_path('migrations/2026_12_30_120000_camera_operations.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Rollback would discard');
});
