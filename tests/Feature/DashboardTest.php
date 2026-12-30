<?php

use App\Models\Camera;
use App\Models\CameraEvent;
use App\Models\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('guests are redirected to the login page', function () {
    $response = $this->get('/admin');
    $response->assertRedirect(route('login'));
});

test('authenticated users can visit the dashboard', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get('/admin');
    $response->assertOk();
    $response->assertSee('Главная');
    $response->assertSee('Открыть журнал');
});

test('dashboard shows current operational counts', function () {
    Camera::factory()->count(2)->create(['is_active' => true]);
    Camera::factory()->create(['is_active' => false]);
    Client::factory()->count(2)->create();

    CameraEvent::factory()->create([
        'camera_id' => null,
        'status' => 'pending',
    ]);
    CameraEvent::factory()->count(2)->create([
        'camera_id' => null,
        'status' => 'skipped',
    ]);
    CameraEvent::factory()->count(3)->create([
        'camera_id' => null,
        'status' => 'completed',
    ]);
    CameraEvent::factory()->count(4)->create([
        'camera_id' => null,
        'status' => 'failed',
    ]);

    DB::table('jobs')->insert([
        [
            'queue' => 'default',
            'payload' => 'sensitive queued payload',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->timestamp,
            'created_at' => now()->timestamp,
        ],
        [
            'queue' => 'default',
            'payload' => '{}',
            'attempts' => 1,
            'reserved_at' => now()->timestamp,
            'available_at' => now()->timestamp,
            'created_at' => now()->timestamp,
        ],
    ]);

    DB::table('failed_jobs')->insert([
        'uuid' => fake()->uuid(),
        'connection' => 'database',
        'queue' => 'default',
        'payload' => 'sensitive failed payload',
        'exception' => 'sensitive exception details',
        'failed_at' => now(),
    ]);

    $this->actingAs(User::factory()->create())->get('/admin')
        ->assertOk()
        ->assertSeeInOrder(['Камеры', '3', 'Активные · 2', 'Получатели', '2', 'События', '10', 'Обработано · 3 · Пропущено · 2'])
        ->assertSeeInOrder(['Ожидают обработки', '1', 'Задания в очереди · 2', 'Ошибки обработки', '4', 'Неудачные задания · 1'])
        ->assertDontSee('sensitive queued payload')
        ->assertDontSee('sensitive failed payload')
        ->assertDontSee('sensitive exception details');
});

test('dashboard shows only five newest events in order', function () {
    foreach (range(1, 6) as $number) {
        CameraEvent::factory()->create([
            'camera_id' => null,
            'camera_name' => sprintf('Dashboard event %02d', $number),
        ]);
    }

    $this->actingAs(User::factory()->create())->get('/admin')->assertOk()
        ->assertSeeInOrder([
            'Dashboard event 06',
            'Dashboard event 05',
            'Dashboard event 04',
            'Dashboard event 03',
            'Dashboard event 02',
        ])
        ->assertDontSee('Dashboard event 01');
});

test('dashboard shows empty state when no events exist', function () {
    $this->actingAs(User::factory()->create())->get('/admin')->assertOk()
        ->assertSee('Событий пока нет');
});
