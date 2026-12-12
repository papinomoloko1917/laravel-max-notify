<?php

use App\Filament\Resources\Cameras\Pages\EditCamera;
use App\Filament\Resources\Cameras\RelationManagers\EventSourcesRelationManager;
use App\Filament\Resources\DahuaDevices\Pages\EditDahuaDevice;
use App\Models\Camera;
use App\Models\CameraEvent;
use App\Models\DahuaDevice;
use App\Models\User;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Filament\Facades\Filament;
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
