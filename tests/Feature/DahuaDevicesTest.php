<?php

use App\Jobs\ProcessCameraEvent;
use App\Models\Camera;
use App\Models\DahuaDevice;
use App\Services\DahuaConfiguration;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

test('Dahua links enforce scoped channels and restrict deleting an assigned device', function () {
    $nvr = DahuaDevice::factory()->create(['device_type' => 'nvr']);
    $ipc = DahuaDevice::factory()->create(['device_type' => 'ipc']);
    $first = Camera::factory()->for($nvr)->create(['channel' => 1]);
    $second = Camera::factory()->for($nvr)->create(['channel' => 2]);
    $other = Camera::factory()->for($ipc)->create(['channel' => 1, 'snapshot_base_url' => $ipc->snapshot_base_url]);

    expect($first->dahuaDevice->is($nvr))->toBeTrue()
        ->and($nvr->cameras()->orderBy('id')->pluck('id')->all())->toBe([$first->id, $second->id])
        ->and($other->dahuaDevice->is($ipc))->toBeTrue();
    expect(fn () => DB::transaction(fn () => Camera::factory()->for($nvr)->create([
        'channel' => 1,
        'snapshot_base_url' => 'http://unrelated-legacy.test',
    ])))->toThrow(UniqueConstraintViolationException::class);
    expect(fn () => DB::transaction(fn () => $nvr->delete()))->toThrow(QueryException::class);
    expect($nvr->fresh())->not->toBeNull()->and($ipc->cameras()->count())->toBe(1);
});

test('device connection changes and camera detachment preserve rollback credentials', function () {
    $configuration = app(DahuaConfiguration::class);
    $device = DahuaDevice::factory()->create();
    $first = $configuration->saveCamera(new Camera, ['name' => 'Первый канал', 'dahua_device_id' => $device->id, 'channel' => 1]);
    $second = $configuration->saveCamera(new Camera, ['name' => 'Второй канал', 'dahua_device_id' => $device->id, 'channel' => 2]);
    $device = $configuration->saveDevice($device, [
        'snapshot_base_url' => 'HTTPS://Alternate-NVR.test:443/',
        'snapshot_username' => 'replacement-user',
        'snapshot_password' => 'replacement-secret',
    ]);

    foreach ([$first, $second] as $camera) {
        $camera->refresh();
        expect($camera->snapshot_base_url)->toBe('https://alternate-nvr.test')
            ->and($camera->snapshot_username)->toBe('replacement-user')
            ->and($camera->snapshot_password)->toBe('replacement-secret')
            ->and($camera->getRawOriginal('snapshot_password'))->toBe($device->getRawOriginal('snapshot_password'));
    }

    $detached = $configuration->saveCamera($first, ['dahua_device_id' => null]);
    $configuration->saveDevice($device, [
        'snapshot_base_url' => $device->snapshot_base_url,
        'snapshot_password' => 'another-secret',
    ]);

    expect($detached->fresh()->dahua_device_id)->toBeNull()
        ->and($detached->fresh()->snapshot_password)->toBe('replacement-secret')
        ->and($second->fresh()->snapshot_password)->toBe('another-secret');
});

test('an operator can link a legacy camera whose old ciphertext is unreadable', function () {
    $device = DahuaDevice::factory()->create();
    $camera = Camera::factory()->create(['channel' => 1]);
    DB::table('cameras')->where('id', $camera->id)->update(['snapshot_password' => 'unreadable-test-ciphertext']);

    $linked = app(DahuaConfiguration::class)->saveCamera($camera, ['dahua_device_id' => $device->id]);

    expect($linked->dahuaDevice->is($device))->toBeTrue()
        ->and($linked->getRawOriginal('snapshot_password'))->toBe($device->getRawOriginal('snapshot_password'));
});

test('a conflict with a legacy channel rolls back the entire connection update', function () {
    $configuration = app(DahuaConfiguration::class);
    $device = DahuaDevice::factory()->create();
    $camera = $configuration->saveCamera(new Camera, ['name' => 'Канал', 'dahua_device_id' => $device->id, 'channel' => 1]);
    Camera::factory()->create(['snapshot_base_url' => 'http://reserved-legacy.test', 'channel' => 1]);
    $deviceBefore = $device->fresh()->getRawOriginal();
    $cameraBefore = $camera->fresh()->getRawOriginal();

    expect(fn () => $configuration->saveDevice($device, [
        'snapshot_base_url' => 'http://reserved-legacy.test',
        'snapshot_password' => 'unused-test-secret',
    ]))->toThrow(ValidationException::class);
    expect($device->fresh()->getRawOriginal())->toBe($deviceBefore)
        ->and($camera->fresh()->getRawOriginal())->toBe($cameraBefore);
});

test('the legacy GET webhook uses the linked Digest connection before queue dispatch', function () {
    Queue::fake();
    Storage::fake('local');
    $device = DahuaDevice::factory()->create([
        'snapshot_base_url' => 'http://device.test:8080', 'snapshot_username' => 'device-user', 'snapshot_password' => 'device-secret',
    ]);
    $camera = Camera::factory()->for($device)->create(['channel' => 3, 'is_active' => true]);
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        if (! $request->hasHeader('Authorization')) {
            return Http::response('', 401, ['WWW-Authenticate' => 'Digest realm="test", nonce="test-nonce", algorithm=MD5, qop="auth"']);
        }

        return Http::response(file_get_contents(base_path('tests/Fixtures/scene.jpg')), 200, ['Content-Type' => 'image/jpeg']);
    });

    $this->get(route('dahua.webhook', ['camera' => $camera->id, 'token' => $camera->webhook_token, 'event' => 'ivs', 'channel' => 3, 'rule' => 'perimeter']))
        ->assertOk()->assertContent('OK');

    [$request] = Http::recorded(fn (Request $request): bool => $request->hasHeader('Authorization'))->sole();
    $header = $request->header('Authorization')[0];
    $uri = '/cgi-bin/snapshot.cgi?channel=3';
    expect($request->url())->toBe('http://device.test:8080' . $uri)
        ->and($header)->toStartWith('Digest ');
    preg_match_all('/(\w+)=(?:"([^"]*)"|([^,\s]+))/', $header, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
    $fields = [];
    foreach ($matches as [, $key, $quoted, $unquoted]) {
        $fields[$key] = $quoted ?? $unquoted;
    }

    expect($fields['username'])->toBe('device-user')
        ->and($fields['response'])->toBe(md5(implode(':', [
            md5('device-user:test:device-secret'), 'test-nonce', $fields['nc'], $fields['cnonce'], 'auth', md5('GET:' . $uri),
        ])));
    Queue::assertPushed(ProcessCameraEvent::class, 1);
    $event = $camera->cameraEvents()->sole();
    Storage::disk('local')->assertExists("camera-event-images/{$event->id}/fallback_snapshot.jpg");
});

test('an invalid linked Dahua device fails without falling back to legacy credentials', function (array $invalid) {
    Queue::fake();
    Storage::fake('local');
    Http::preventStrayRequests();
    Http::fake();
    $device = DahuaDevice::factory()->create($invalid);
    $camera = Camera::factory()->for($device)->create(['channel' => 5, 'is_active' => true]);

    $this->get(route('dahua.webhook', ['camera' => $camera->id, 'token' => $camera->webhook_token, 'event' => 'ivs', 'channel' => 5, 'rule' => 'perimeter']))
        ->assertStatus(503)->assertContent('Snapshot unavailable');

    Http::assertNothingSent();
    Queue::assertNothingPushed();
    expect($camera->cameraEvents()->sole()->status)->toBe('failed');
})->with([
    'inactive' => [['is_active' => false]],
    'no password' => [['snapshot_password' => null]],
    'invalid origin' => [['snapshot_base_url' => 'http://invalid.test/path']],
]);
