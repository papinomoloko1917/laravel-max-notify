<?php

use App\Filament\Resources\Cameras\Pages\EditCamera;
use App\Filament\Resources\Cameras\RelationManagers\EventSourcesRelationManager;
use App\Filament\Resources\DahuaDevices\Pages\EditDahuaDevice;
use App\Models\Camera;
use App\Models\CameraEvent;
use App\Models\DahuaDevice;
use App\Models\User;
use App\Services\DahuaCgi\ListenerStatus;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::factory()->create(), 'web');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

test('Filament scopes configured sources to the camera and protects the system source', function () {
    $camera = Camera::factory()->create(['channel' => 13, 'webhook_password' => 'test-webhook-secret']);
    $other = Camera::factory()->create(['channel' => 14]);
    $device = DahuaDevice::factory()->create(['name' => 'NVR test', 'snapshot_password' => 'test-nvr-secret']);
    $legacy = $camera->eventSources()->sole();
    $data = [
        'name' => 'NVR analytics', 'transport' => 'netsdk', 'analytics_origin' => 'recorder',
        'dahua_device_id' => $device->id, 'source_channel' => 2, 'is_active' => true,
    ];
    $foreign = $other->eventSources()->create(['name' => 'Other camera only'] + $data);
    $manager = Livewire::test(EventSourcesRelationManager::class, ['ownerRecord' => $camera, 'pageClass' => EditCamera::class])
        ->assertSee($legacy->name)
        ->assertTableActionHidden('edit', $legacy)
        ->assertTableActionHidden('delete', $legacy)
        ->assertCanNotSeeTableRecords([$foreign])
        ->callTableAction('create', data: ['transport' => 'legacy_webhook'] + $data)
        ->assertHasTableActionErrors(['transport'])
        ->call('unmountAction')
        ->callTableAction('create', data: $data + ['camera_id' => $other->id])
        ->assertHasNoTableActionErrors();

    $source = $camera->eventSources()->where('transport', 'netsdk')->sole();
    $manager->assertSee('Интеграция ещё не подключена')
        ->assertSee($device->name)
        ->assertDontSee('test-nvr-secret', false)
        ->assertDontSee('test-webhook-secret', false)
        ->assertDontSee($device->getRawOriginal('snapshot_password'), false)
        ->assertDontSee($camera->webhook_token, false)
        ->callTableAction('edit', $source, data: ['name' => 'Updated', 'source_channel' => 3, 'camera_id' => $other->id])
        ->assertHasNoTableActionErrors();

    expect(fn () => Livewire::test(EventSourcesRelationManager::class, ['ownerRecord' => $camera, 'pageClass' => EditCamera::class])
        ->callTableAction('edit', $foreign, data: ['name' => 'Unexpected rename']))->toThrow(ActionNotResolvableException::class);

    expect($source->fresh()->name)->toBe('Updated')
        ->and($source->fresh()->source_channel)->toBe(3)
        ->and($source->fresh()->camera_id)->toBe($camera->id)
        ->and($legacy->fresh()->source_channel)->toBe(13)
        ->and($foreign->fresh()->name)->toBe('Other camera only');

    $this->get("/admin/cameras/{$camera->id}/edit")->assertOk()->assertSeeLivewire(EventSourcesRelationManager::class)
        ->assertDontSee($camera->webhook_token, false);
    Livewire::test(EditDahuaDevice::class, ['record' => $device->id])->assertActionDisabled('delete');
});

test('the existing journal shows observation snapshots and tolerates historical events', function () {
    $camera = Camera::factory()->create();
    $historical = CameraEvent::factory()->for($camera)->create();
    $new = CameraEvent::factory()->for($camera)->create();
    $new->observations()->create([
        'source_name' => 'Original source name', 'transport' => 'cgi', 'analytics_origin' => 'camera',
        'source_channel' => 22, 'event_type' => 'ivs', 'source_rule_code' => 'line', 'received_at' => now(),
    ]);

    Livewire::test('pages::events.index')
        ->call('showDetails', $historical->id)->assertSee('Источник неизвестен.')
        ->call('showDetails', $new->id)->assertSee('Original source name')->assertSee('IP-камера')
        ->assertSee('Канал источника')->assertSee('Получено сервером')->assertSee('Не предоставлено');
});

test('Filament configures CGI and reflects heartbeat state from private storage', function () {
    Storage::fake('local');
    config(['services.dahua.allowed_networks' => '10.77.0.0/24', 'services.dahua.allowed_ports' => '80,443']);
    $camera = Camera::factory()->create(['channel' => 7, 'is_active' => true]);
    $camera->rules()->create(['code' => 'line', 'title' => 'Line test']);
    $device = DahuaDevice::factory()->create(['name' => 'CGI test device']);
    $legacy = $camera->eventSources()->sole();
    $manager = Livewire::test(EventSourcesRelationManager::class, ['ownerRecord' => $camera, 'pageClass' => EditCamera::class])
        ->callTableAction('create', data: [
            'name' => 'CGI line', 'transport' => 'cgi', 'analytics_origin' => 'camera',
            'dahua_device_id' => $device->id, 'source_channel' => 7, 'hardware_channel' => 6,
            'image_layout' => 'ranged', 'jpeg_profile' => 'dahua_com_padding_v1', 'event_code' => 'CrossLineDetection',
            'hardware_rule_id' => 5, 'rule_code' => 'line', 'action_policy' => 'object_appear', 'mode' => 'diagnostic',
        ])->assertHasNoTableActionErrors();
    $source = $camera->eventSources()->where('transport', 'cgi')->sole();
    expect($source->mode)->toBe('diagnostic')
        ->and($source->hardware_rule_id)->toBe(5)
        ->and($source->hardware_channel)->toBe(6)
        ->and($source->image_layout)->toBe('ranged')
        ->and($source->jpeg_profile)->toBe('dahua_com_padding_v1')
        ->and($source->action_policy)->toBe('object_appear');
    $manager->assertSee('Нет свежих данных');
    Storage::disk('local')->makeDirectory('dahua-listener');
    $lock = fopen(Storage::disk('local')->path(ListenerStatus::lockPath($source->id)), 'c');
    expect(flock($lock, LOCK_EX | LOCK_NB))->toBeTrue();
    ListenerStatus::store($source->id, 'connected');
    $manager->call('$refresh')->assertSee('Получен heartbeat');
    fclose($lock);
    $manager->call('$refresh')->assertSee('Нет свежих данных')
        ->callTableAction('activate', $source)->assertHasNoTableActionErrors();
    expect($source->fresh()->mode)->toBe('active')->and($legacy->fresh()->mode)->toBe('disabled');
});
