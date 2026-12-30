<?php

namespace Tests\Feature;

use App\Filament\Resources\Cameras\Pages\CreateCamera;
use App\Filament\Resources\Cameras\Pages\EditCamera;
use App\Filament\Resources\Cameras\Pages\ListCameras;
use App\Filament\Resources\DahuaDevices\Pages\CreateDahuaDevice;
use App\Models\Camera;
use App\Models\DahuaDevice;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class CamerasTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_guest_cannot_access_cameras_page(): void
    {
        $response = $this->get('/admin/cameras');

        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_user_can_access_cameras_page(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $response = $this->get('/admin/cameras');

        $response->assertOk();

        $response->assertSee('Добавить камеру');
        $response = $this->get('/admin/cameras/create')->assertOk();
        $response->assertSee('Логин webhook');
        $response->assertSee('Новый пароль webhook');
        $response->assertSee('Устройство Dahua');
        $response->assertSee('/admin/dahua-devices');
        $response->assertDontSee('Новый пароль устройства для снимка');
    }

    public function test_authenticated_user_sees_cameras_ordered_by_name_with_statuses(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $camera1 = Camera::factory()->create([
            'name' => 'Zulu Camera',
            'is_active' => true,
        ]);

        $camera2 = Camera::factory()->create([
            'name' => 'Alpha Camera',
            'is_active' => false,
        ]);

        $response = $this->get('/admin/cameras');

        $response->assertOk();

        $response->assertSeeInOrder([$camera2->name, $camera1->name]);
        Livewire::test(ListCameras::class)
            ->assertTableColumnStateSet('is_active', false, $camera2)
            ->assertTableColumnStateSet('is_active', true, $camera1);
    }

    public function test_authenticated_user_sees_empty_state_when_no_cameras_exist(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $response = $this->get('/admin/cameras');

        $response->assertOk();

        Livewire::test(ListCameras::class)->assertCountTableRecords(0);
    }

    public function test_camera_can_be_created(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $device = DahuaDevice::factory()->create([
            'snapshot_base_url' => 'http://10.10.0.117',
            'snapshot_password' => 'snapshot-secret',
        ]);

        $component = Livewire::test(CreateCamera::class)
            ->set('data.name', 'Камера №1')
            ->set('data.channel', '13')
            ->set('data.dahua_device_id', (string) $device->id)
            ->set('data.webhook_username', 'camera-13-events')
            ->set('data.webhook_password', 'webhook-secret-13')
            ->set('data.is_active', true)
            ->call('create');

        $component->assertHasNoErrors();
        $component->assertRedirect();

        $this->assertDatabaseHas('cameras', [
            'name' => 'Камера №1',
            'channel' => 13,
            'snapshot_base_url' => 'http://10.10.0.117',
            'dahua_device_id' => $device->id,
            'snapshot_username' => 'snapshot-user',
            'webhook_username' => 'camera-13-events',
            'is_active' => true,
        ]);

        $camera = Camera::query()->where('webhook_username', 'camera-13-events')->firstOrFail();

        $this->assertTrue(Hash::check('webhook-secret-13', $camera->webhook_password));
        $this->assertSame('snapshot-secret', $camera->snapshot_password);
        $this->assertNotSame('snapshot-secret', $camera->getRawOriginal('snapshot_password'));
        $this->assertIsString($camera->webhook_token);
        $this->assertSame(24, strlen($camera->webhook_token));
        $this->assertNotSame($camera->webhook_token, $camera->getRawOriginal('webhook_token'));
        $this->assertArrayNotHasKey('webhook_token', $camera->toArray());
    }

    public function test_camera_name_is_required(): void
    {
        $component = Livewire::test(CreateCamera::class)
            ->set('data.name', '')
            ->set('data.is_active', true)
            ->call('create');

        $component->assertHasFormErrors(['name' => 'required']);

        $this->assertDatabaseEmpty('cameras');
    }

    public function test_cameras_can_be_filtered_by_active_status(): void
    {
        Camera::factory()->create([
            'name' => 'Активная камера',
            'is_active' => true,
        ]);

        Camera::factory()->create([
            'name' => 'Неактивная камера',
            'is_active' => false,
        ]);

        Livewire::test(ListCameras::class)
            ->filterTable('is_active', true)
            ->assertSee('Активная камера')
            ->assertDontSee('Неактивная камера')
            ->filterTable('is_active', false)
            ->assertSee('Неактивная камера')
            ->assertDontSee('Активная камера')
            ->resetTableFilters()
            ->assertSee('Активная камера')
            ->assertSee('Неактивная камера');
    }

    public function test_cameras_are_paginated_and_filter_resets_current_page(): void
    {
        $cameraNames = [
            'Камера 01' => true,
            'Камера 02' => true,
            'Камера 03' => true,
            'Камера 04' => true,
            'Камера 05' => false,
            'Камера 06' => false,
            'Камера 07' => false,
            'Камера 08' => false,
            'Камера 09' => false,
            'Камера 10' => false,
            'Камера 11' => false,
            'Камера 12' => false,
            'Камера 13' => false,
        ];

        foreach ($cameraNames as $cameraName => $status) {
            Camera::factory()->create([
                'name' => $cameraName,
                'is_active' => $status,
            ]);
        }

        Livewire::test(ListCameras::class)
            ->assertSee('Камера 01')
            ->assertDontSee('Камера 11')
            ->call('gotoPage', 2)
            ->assertSee('Камера 11')
            ->assertDontSee('Камера 01')
            ->assertSet('paginators.page', 2)
            ->filterTable('is_active', true)
            ->assertSet('paginators.page', 1);
    }

    public function test_editing_camera_loads_its_values(): void
    {
        $camera = Camera::factory()->create([
            'name' => 'Тестовая камера',
            'channel' => 13,
            'snapshot_base_url' => 'http://nvr.test',
            'snapshot_username' => 'snapshot-user',
            'snapshot_password' => 'existing-snapshot-secret',
            'webhook_username' => 'camera-13-events',
            'webhook_password' => 'existing-webhook-secret',
            'is_active' => true,
            'notify_from' => '21:00',
            'notify_until' => '06:00',
        ]);

        Livewire::test(EditCamera::class, ['record' => $camera->id])
            ->assertSet('data.name', $camera->name)
            ->assertSet('data.channel', '13')
            ->assertSet('data.dahua_device_id', null)
            ->assertSee('legacy-конфигурация камеры')
            ->assertDontSee('existing-snapshot-secret', false)
            ->assertSet('data.webhook_username', 'camera-13-events')
            ->assertSet('data.webhook_password', null)
            ->assertSet('data.is_active', $camera->is_active)
            ->assertSet('data.notify_from', '21:00')
            ->assertSet('data.notify_until', '06:00');
    }

    public function test_camera_can_be_updated(): void
    {
        $camera = Camera::factory()->create([
            'name' => 'Тестовая камера',
            'channel' => 5,
            'webhook_username' => 'old-camera-events',
            'webhook_password' => 'existing-webhook-secret',
            'is_active' => true,
        ]);

        $originalPasswordHash = $camera->webhook_password;
        $originalSnapshotCiphertext = $camera->getRawOriginal('snapshot_password');

        $component = Livewire::test(EditCamera::class, ['record' => $camera->id])
            ->set('data.name', 'TEST')
            ->set('data.channel', '7')
            ->set('data.webhook_username', 'new-camera-events')
            ->set('data.is_active', false)
            ->call('save');

        $component->assertHasNoErrors();

        $this->assertDatabaseHas('cameras', [
            'id' => $camera->id,
            'name' => 'TEST',
            'channel' => 7,
            'webhook_username' => 'new-camera-events',
            'webhook_password' => $originalPasswordHash,
            'is_active' => false,
        ]);

        $component->assertSet('data.webhook_password', null);
        $component->assertSet('data.dahua_device_id', null);

        $this->assertSame(
            $originalSnapshotCiphertext,
            $camera->fresh()->getRawOriginal('snapshot_password'),
        );

        $this->assertDatabaseMissing('cameras', [
            'id' => $camera->id,
            'name' => 'Тестовая камера',
            'is_active' => true,
        ]);
    }

    public function test_legacy_camera_can_be_linked_and_detached_from_the_existing_page(): void
    {
        $camera = Camera::factory()->create(['channel' => 3]);
        $device = DahuaDevice::factory()->create(['snapshot_base_url' => 'http://assigned.test']);

        Livewire::test(EditCamera::class, ['record' => $camera->id])
            ->set('data.dahua_device_id', (string) $device->id)
            ->call('save')
            ->assertHasNoErrors();

        $camera->refresh();
        $this->assertSame($device->id, $camera->dahua_device_id);
        $this->assertSame('http://assigned.test', $camera->snapshot_base_url);
        $this->assertSame($device->getRawOriginal('snapshot_password'), $camera->getRawOriginal('snapshot_password'));

        Livewire::test(EditCamera::class, ['record' => $camera->id])
            ->set('data.dahua_device_id', null)
            ->call('save')
            ->assertHasNoErrors();

        $camera->refresh();
        $this->assertNull($camera->dahua_device_id);
        $this->assertSame($device->getRawOriginal('snapshot_password'), $camera->getRawOriginal('snapshot_password'));
    }

    public function test_webhook_credentials_can_be_added_to_an_existing_camera(): void
    {
        $camera = Camera::factory()->create([
            'webhook_username' => null,
            'webhook_password' => null,
        ]);

        Livewire::test(EditCamera::class, ['record' => $camera->id])
            ->set('data.webhook_username', 'direct-camera-events')
            ->set('data.webhook_password', 'new-webhook-secret')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('data.webhook_password', null);

        $camera->refresh();

        $this->assertSame('direct-camera-events', $camera->webhook_username);
        $this->assertTrue(Hash::check('new-webhook-secret', $camera->webhook_password));
    }

    public function test_webhook_username_and_password_must_be_configured_together(): void
    {
        Livewire::test(CreateCamera::class)
            ->set('data.name', 'Камера без полного доступа')
            ->set('data.channel', '15')
            ->set('data.webhook_username', 'incomplete-camera-events')
            ->call('create')
            ->assertHasFormErrors(['webhook_password' => 'required']);

        $this->assertDatabaseEmpty('cameras');
    }

    public function test_webhook_password_must_contain_at_least_twelve_characters(): void
    {
        $camera = Camera::factory()->create();

        Livewire::test(EditCamera::class, ['record' => $camera->id])
            ->set('data.webhook_username', 'camera-events')
            ->set('data.webhook_password', 'short')
            ->call('save')
            ->assertHasFormErrors(['webhook_password' => 'min'])
            ->assertSee('Новый пароль webhook');

        $camera->refresh();

        $this->assertNull($camera->webhook_username);
        $this->assertNull($camera->webhook_password);
    }

    public function test_camera_channel_must_be_unique_for_the_same_snapshot_device(): void
    {
        $device = DahuaDevice::factory()->create();
        Camera::factory()->for($device)->create(['channel' => 13]);

        Livewire::test(CreateCamera::class)
            ->set('data.name', 'Другая камера')
            ->set('data.channel', '13')
            ->set('data.dahua_device_id', (string) $device->id)
            ->call('create')
            ->assertHasFormErrors(['channel']);

        $this->assertDatabaseCount('cameras', 1);
    }

    public function test_same_channel_can_be_used_by_different_snapshot_devices(): void
    {
        $firstDevice = DahuaDevice::factory()->create(['snapshot_base_url' => 'http://first-camera.test']);
        $secondDevice = DahuaDevice::factory()->create(['snapshot_base_url' => 'http://second-camera.test']);
        Camera::factory()->for($firstDevice)->create(['channel' => 1, 'snapshot_base_url' => 'http://first-camera.test']);

        Livewire::test(CreateCamera::class)
            ->set('data.name', 'Вторая камера')
            ->set('data.channel', '1')
            ->set('data.dahua_device_id', (string) $secondDevice->id)
            ->call('create')
            ->assertHasNoErrors();

        $this->assertDatabaseCount('cameras', 2);
    }

    public function test_snapshot_base_url_must_not_contain_a_path_or_query(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(CreateDahuaDevice::class)
            ->fillForm([
                'name' => 'Устройство с полным URL',
                'snapshot_base_url' => 'http://camera.test/cgi-bin/snapshot.cgi?channel=1',
                'snapshot_username' => 'snapshot-user',
                'snapshot_password' => 'test-invalid-submit-secret',
            ])
            ->call('create')
            ->assertHasFormErrors(['snapshot_base_url'])
            ->assertDontSee('test-invalid-submit-secret', false);

        $this->assertDatabaseEmpty('dahua_devices');
    }

    public function test_camera_name_is_required_when_updating(): void
    {
        $camera = Camera::factory()->create([
            'name' => 'Тестовая камера №1',
            'is_active' => true,
        ]);

        $component = Livewire::test(EditCamera::class, ['record' => $camera->id])
            ->set('data.name', '')
            ->set('data.is_active', false)
            ->call('save');

        $component->assertHasFormErrors([
            'name' => 'required',
        ]);

        $this->assertDatabaseHas('cameras', [
            'id' => $camera->id,
            'name' => 'Тестовая камера №1',
            'is_active' => true,
        ]);
    }

    public function test_selecting_camera_for_deletion_loads_its_values(): void
    {
        $camera = Camera::factory()->create([
            'name' => 'Тестовая камера №1',
            'is_active' => true,
        ]);

        Livewire::test(EditCamera::class, ['record' => $camera->id])
            ->mountAction('delete')
            ->assertActionMounted('delete')
            ->assertSee($camera->name);

        $this->assertDatabaseHas('cameras', [
            'id' => $camera->id,
            'name' => $camera->name,
            'is_active' => $camera->is_active,
        ]);
    }

    public function test_camera_can_be_deleted(): void
    {
        $this->actingAs(User::factory()->create());
        $camera1 = Camera::factory()->create([
            'name' => 'Тестовая камера №1',
            'is_active' => true,
        ]);

        $camera2 = Camera::factory()->create([
            'name' => 'Вторая тестовая камера',
            'is_active' => false,
        ]);

        Livewire::test(EditCamera::class, ['record' => $camera1->id])->callAction('delete')->assertHasNoActionErrors();

        $this->assertDatabaseMissing('cameras', [
            'id' => $camera1->id,
            'name' => $camera1->name,
            'is_active' => $camera1->is_active,
        ]);

        $this->assertDatabaseHas('cameras', [
            'id' => $camera2->id,
            'name' => $camera2->name,
            'is_active' => $camera2->is_active,
        ]);
    }

    public function test_editing_camera_without_notification_window_loads_empty_values(): void
    {
        $camera = Camera::factory()->create([
            'name' => 'Тестовая камера',
            'is_active' => true,
            'notify_from' => null,
            'notify_until' => null,
        ]);

        $component = Livewire::test(EditCamera::class, ['record' => $camera->id]);

        $component->assertSet('data.notify_from', null);

        $component->assertSet('data.notify_until', null);
    }

    public function test_save_camera_window(): void
    {
        $camera = Camera::factory()->create([
            'name' => 'Тестовая камера',
            'is_active' => true,
        ]);

        $component = Livewire::test(EditCamera::class, ['record' => $camera->id])
            ->set('data.notify_from', '21:00')
            ->set('data.notify_until', '06:00')
            ->call('save');

        $component->assertHasNoErrors();

        $this->assertDatabaseHas('cameras', [
            'id' => $camera->id,
            'name' => $camera->name,
            'is_active' => $camera->is_active,
            'notify_from' => '21:00',
            'notify_until' => '06:00',
        ]);
    }

    public function test_camera_notification_window_can_be_cleared(): void
    {
        $camera = Camera::factory()->create([
            'name' => 'Тестовая камера',
            'is_active' => true,
            'notify_from' => '21:00',
            'notify_until' => '06:00',
        ]);

        $component = Livewire::test(EditCamera::class, ['record' => $camera->id])
            ->set('data.notify_from', null)
            ->set('data.notify_until', null)
            ->call('save');

        $component->assertHasNoErrors();

        $this->assertDatabaseHas('cameras', [
            'id' => $camera->id,
            'notify_from' => null,
            'notify_until' => null,
        ]);
    }

    public function test_partial_camera_notification_window_is_rejected(): void
    {
        $camera = Camera::factory()->create([
            'name' => 'Тестовая камера',
            'is_active' => true,
        ]);

        $component = Livewire::test(EditCamera::class, ['record' => $camera->id])
            ->set('data.notify_from', '21:00')
            ->call('save');

        $component->assertHasFormErrors(
            ['notify_until' => 'required_with']
        );

        $this->assertDatabaseHas('cameras', [
            'id' => $camera->id,
            'notify_from' => null,
            'notify_until' => null,
        ]);
    }

    public function test_equal_camera_notification_window_boundaries_are_rejected(): void
    {
        $camera = Camera::factory()->create([
            'name' => 'Тестовая камера',
            'is_active' => true,
        ]);

        $component = Livewire::test(EditCamera::class, ['record' => $camera->id])
            ->set('data.notify_from', '21:00')
            ->set('data.notify_until', '21:00')
            ->call('save');

        $component->assertHasFormErrors([
            'notify_from' => 'different',
        ]);

        $this->assertDatabaseHas('cameras', [
            'id' => $camera->id,
            'notify_from' => null,
            'notify_until' => null,
        ]);
    }
}
