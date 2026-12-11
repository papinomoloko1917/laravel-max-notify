<?php

use App\Filament\Resources\Cameras\Pages\CreateCamera;
use App\Filament\Resources\Cameras\Pages\EditCamera;
use App\Filament\Resources\Clients\Pages\CreateClient;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Models\Camera;
use App\Models\CameraEvent;
use App\Models\Client;
use App\Models\MaxBotSetting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::factory()->unverified()->create(), 'web');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

test('the dashboard shows Russian labels, existing sections and only the five latest events', function () {
    app()->setLocale('en');

    $events = CameraEvent::factory()->count(6)->sequence(fn ($sequence) => [
        'camera_name' => 'Dahua Demo ' . $sequence->index,
    ])->create();

    $this->get('/admin')
        ->assertOk()
        ->assertSee('Обзор')
        ->assertSee('Клиенты MAX')
        ->assertSee('События сегодня')
        ->assertSee(route('max-bot.edit'))
        ->assertSee(route('events.index'))
        ->assertSeeInOrder($events->reverse()->take(5)->pluck('camera_name')->all())
        ->assertDontSee($events->first()->camera_name);

    expect(app()->getLocale())->toBe('en');
});

test('a camera can be created with its assigned clients and encrypted credentials', function () {
    $client = Client::factory()->create();

    Livewire::test(CreateCamera::class)
        ->fillForm([
            'name' => 'Камера входа',
            'channel' => 3,
            'snapshot_base_url' => 'http://nvr.test/',
            'snapshot_username' => 'snapshot-user',
            'snapshot_password' => 'test-digest-secret',
            'webhook_username' => 'test-webhook-user',
            'webhook_password' => 'test-basic-secret',
            'clients' => [$client->id],
        ])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect();

    $camera = Camera::query()->where('name', 'Камера входа')->firstOrFail();

    expect($camera->snapshot_base_url)->toBe('http://nvr.test')
        ->and($camera->snapshot_password)->toBe('test-digest-secret')
        ->and($camera->getRawOriginal('snapshot_password'))->not->toBe('test-digest-secret')
        ->and(Hash::check('test-basic-secret', $camera->webhook_password))->toBeTrue()
        ->and($camera->clients()->firstOrFail()->is($client))->toBeTrue();

    $this->get('/admin/cameras')->assertOk()->assertSee($camera->name);
    $this->get("/admin/cameras/{$camera->id}")
        ->assertOk()
        ->assertSee($client->name)
        ->assertSee(route('cameras.rules', $camera));
});

test('camera validation keeps origin scoped channels and matching webhook credentials', function () {
    Camera::factory()->create([
        'channel' => 3,
        'snapshot_base_url' => 'http://nvr.test',
    ]);

    $component = Livewire::test(CreateCamera::class)
        ->fillForm([
            'name' => 'Вторая камера',
            'channel' => 3,
            'snapshot_base_url' => 'http://nvr.test/',
            'snapshot_username' => 'snapshot-user',
            'snapshot_password' => 'test-digest-secret',
            'webhook_username' => 'test-webhook-user',
        ])
        ->call('create')
        ->assertHasFormErrors(['channel' => 'unique', 'webhook_password' => 'required']);

    $component
        ->fillForm([
            'snapshot_base_url' => 'http://other-nvr.test',
            'webhook_username' => null,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $this->assertDatabaseCount('cameras', 2);
});

test('camera edit preserves unset credentials and syncs clients and an overnight window', function () {
    $camera = Camera::factory()->create([
        'snapshot_password' => 'existing-digest-secret',
        'webhook_username' => 'events-user',
        'webhook_password' => 'existing-basic-secret',
    ]);
    $oldClient = Client::factory()->create();
    $newClient = Client::factory()->create();
    $camera->clients()->attach($oldClient->id);

    $digestCiphertext = $camera->getRawOriginal('snapshot_password');
    $basicHash = $camera->getRawOriginal('webhook_password');

    $component = Livewire::test(EditCamera::class, ['record' => $camera->getRouteKey()])
        ->assertFormSet(['snapshot_password' => null, 'webhook_password' => null])
        ->fillForm(['clients' => [$newClient->id], 'notify_from' => '21:00', 'notify_until' => '06:00'])
        ->call('save')
        ->assertHasNoFormErrors();

    $camera->refresh();

    expect($camera->getRawOriginal('snapshot_password'))->toBe($digestCiphertext)
        ->and($camera->getRawOriginal('webhook_password'))->toBe($basicHash)
        ->and($camera->notify_from)->toBe('21:00:00')
        ->and($camera->notify_until)->toBe('06:00:00')
        ->and($camera->clients()->firstOrFail()->is($newClient))->toBeTrue();

    $component
        ->fillForm(['snapshot_password' => 'rotated-digest-secret', 'webhook_password' => 'rotated-basic-secret'])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertDontSee('rotated-digest-secret', false)
        ->assertDontSee('rotated-basic-secret', false);

    $camera->refresh();
    expect($camera->snapshot_password)->toBe('rotated-digest-secret')
        ->and(Hash::check('rotated-basic-secret', $camera->webhook_password))->toBeTrue();
});

test('Filament pages omit persisted plaintext, ciphertext and hashes', function () {
    $camera = Camera::factory()->create([
        'snapshot_password' => 'test-private-digest',
        'webhook_username' => 'events-user',
        'webhook_password' => 'test-private-basic',
        'webhook_token' => 'test-private-webhook-token',
    ]);
    $bot = MaxBotSetting::create(['id' => 1, 'bot_user_id' => 1, 'bot_name' => 'Test bot', 'token' => 'test-private-max-token']);

    $secrets = [
        $camera->snapshot_password,
        $camera->getRawOriginal('snapshot_password'),
        'test-private-basic',
        $camera->getRawOriginal('webhook_password'),
        $camera->webhook_token,
        $camera->getRawOriginal('webhook_token'),
        $bot->token,
        $bot->getRawOriginal('token'),
    ];

    foreach (['/admin', '/admin/cameras', "/admin/cameras/{$camera->id}", "/admin/cameras/{$camera->id}/edit", '/admin/clients'] as $path) {
        $response = $this->get($path)->assertOk();

        foreach ($secrets as $secret) {
            $response->assertDontSee($secret, false);
        }
    }
});

test('clients keep signed bigint chat IDs and camera assignments on create and edit', function () {
    $firstCamera = Camera::factory()->create();
    $secondCamera = Camera::factory()->create();
    $chatId = '-9007199254740993';

    Livewire::test(CreateClient::class)
        ->fillForm(['name' => 'Получатель', 'max_chat_id' => $chatId, 'cameras' => [$firstCamera->id]])
        ->call('create')
        ->assertHasNoFormErrors();

    $client = Client::query()->where('name', 'Получатель')->firstOrFail();

    expect((string) $client->max_chat_id)->toBe($chatId)
        ->and($client->cameras()->firstOrFail()->is($firstCamera))->toBeTrue();

    Livewire::test(EditClient::class, ['record' => $client->getRouteKey()])
        ->assertFormSet(['max_chat_id' => $chatId])
        ->fillForm(['cameras' => [$secondCamera->id]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($client->cameras()->count())->toBe(1)
        ->and($client->cameras()->firstOrFail()->is($secondCamera))->toBeTrue();

    $this->get('/admin/clients')->assertOk()->assertSee('Получатель');
    $this->get("/admin/clients/{$client->id}")->assertOk()->assertSee($secondCamera->name)->assertSee($chatId);
});

test('clients reject duplicates and assignments to nonexistent cameras', function () {
    Client::factory()->create(['max_chat_id' => -123]);

    Livewire::test(CreateClient::class)
        ->fillForm(['name' => 'Получатель', 'max_chat_id' => '-123', 'cameras' => [999]])
        ->call('create')
        ->assertHasFormErrors(['max_chat_id' => 'unique', 'cameras.0']);

    $this->assertDatabaseCount('clients', 1);
});
