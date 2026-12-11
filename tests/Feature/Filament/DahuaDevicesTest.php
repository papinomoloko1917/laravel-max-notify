<?php

use App\Filament\Resources\Cameras\Pages\EditCamera;
use App\Filament\Resources\DahuaDevices\Pages\CreateDahuaDevice;
use App\Filament\Resources\DahuaDevices\Pages\EditDahuaDevice;
use App\Models\Camera;
use App\Models\DahuaDevice;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::factory()->create(), 'web');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

test('Filament creates a physical device and lists its logical cameras without exposing secrets', function () {
    Livewire::test(CreateDahuaDevice::class)
        ->fillForm([
            'name' => 'Регистратор склада',
            'device_type' => 'nvr',
            'model' => 'Test recorder',
            'firmware_version' => 'Test firmware',
            'snapshot_base_url' => 'HTTP://WAREHOUSE.TEST:80/',
            'snapshot_username' => 'test-user',
        ])
        ->call('create')
        ->assertHasFormErrors(['snapshot_password' => 'required'])
        ->fillForm(['snapshot_password' => 'test-device-secret'])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertDontSee('test-device-secret', false);

    $device = DahuaDevice::query()->sole();
    expect($device->snapshot_base_url)->toBe('http://warehouse.test')
        ->and($device->snapshot_password)->toBe('test-device-secret')
        ->and($device->toArray())->not->toHaveKey('snapshot_password');

    $cameras = Camera::factory()->count(2)->sequence(['channel' => 1], ['channel' => 2])->create();
    foreach ($cameras as $camera) {
        Livewire::test(EditCamera::class, ['record' => $camera->id])
            ->fillForm(['dahua_device_id' => $device->id])
            ->call('save')
            ->assertHasNoFormErrors();
        expect($camera->fresh()->dahuaDevice->is($device))->toBeTrue()
            ->and($camera->fresh()->getRawOriginal('snapshot_password'))->toBe($device->getRawOriginal('snapshot_password'));
    }

    $this->get('/admin/dahua-devices')->assertOk()->assertSee($device->name)->assertSee('Test firmware');
    $this->get("/admin/dahua-devices/{$device->id}")
        ->assertOk()->assertSee($cameras[0]->name)->assertSee($cameras[1]->name)
        ->assertDontSee('test-device-secret', false)
        ->assertDontSee($device->getRawOriginal('snapshot_password'), false);
});

test('Filament preserves an empty replacement password and rotates it without leaking it', function () {
    $device = DahuaDevice::factory()->create(['snapshot_password' => 'initial-test-device-secret']);
    $ciphertext = $device->getRawOriginal('snapshot_password');

    $page = Livewire::test(EditDahuaDevice::class, ['record' => $device->id])
        ->assertFormSet(['snapshot_password' => null])
        ->assertDontSee($ciphertext, false)
        ->assertDontSee('initial-test-device-secret', false)
        ->fillForm(['name' => 'Переименованное устройство'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($device->fresh()->getRawOriginal('snapshot_password'))->toBe($ciphertext);

    $page->fillForm(['snapshot_password' => 'replacement-test-device-secret'])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertDontSee('replacement-test-device-secret', false);

    expect($device->fresh()->snapshot_password)->toBe('replacement-test-device-secret');
});

test('Filament blocks deletion of a linked device and allows deleting it after detachment', function () {
    $device = DahuaDevice::factory()->create();
    $camera = Camera::factory()->for($device)->create();

    Livewire::test(EditDahuaDevice::class, ['record' => $device->id])->assertActionDisabled('delete');

    Livewire::test(EditCamera::class, ['record' => $camera->id])
        ->fillForm(['dahua_device_id' => null])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($camera->fresh()->dahua_device_id)->toBeNull();
    Livewire::test(EditDahuaDevice::class, ['record' => $device->id])->callAction('delete');
    $this->assertModelMissing($device);
    $this->assertModelExists($camera);
});
