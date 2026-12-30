<?php

use App\Models\Camera;
use App\Models\Client;
use App\Models\DahuaDevice;
use App\Models\User;
use App\Services\DahuaConfiguration;
use App\Services\DahuaDiscovery\ConnectionDraft;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Fixtures/synthetic-jpeg.php';

beforeEach(function () {
    config(['services.dahua.allowed_networks' => '10.77.0.0/24', 'services.dahua.allowed_ports' => '80,443,8080']);
    Storage::fake('local');
    Http::preventStrayRequests();
    $this->input = ['address' => 'HTTP://10.77.0.3:8080/', 'username' => 'sample-user', 'password' => 'sample-private'];
    $this->admin = User::factory()->create();
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
});

function wizardNvr(): ResponseSequence
{
    $f = require __DIR__ . '/../Fixtures/dahua-discovery.php';

    return Http::fakeSequence()->push($f['model'])->push($f['class'])->push($f['firmware'])->push($f['cgi'])->push($f['inputs'])->push($f['maximum'])
        ->push('', 401, ['WWW-Authenticate' => 'Digest realm="test", nonce="fixture", qop="auth"'])
        ->push($f['states'])->push($f['titles']);
}

it('keeps the setup page and preview actions inside the authenticated panel', function () {
    Http::fake();
    $this->get('/admin/connect-device')->assertRedirect(route('login'));
    foreach (['discover', 'preview', 'cancel', 'save', 'recipient'] as $action) {
        $this->postJson(route('dahua.setup.' . $action))->assertUnauthorized();
    }
    $this->actingAs($this->admin)->get('/admin/connect-device')->assertOk()->assertSee('Подключим ваше устройство');
    Http::assertNothingSent();
});

it('binds a private encrypted draft to the operator and saves only discovered inactive cameras', function () {
    wizardNvr()->push(syntheticEventJpeg(640, 360), 200, ['Content-Type' => 'image/jpeg']);
    $this->actingAs($this->admin);
    $res = $this->postJson(route('dahua.setup.discover'), $this->input)->assertOk()->assertJsonCount(4, 'cards')
        ->assertDontSee('sample-private')->assertDontSee('sample-user');
    $draft = $res->json('draft');
    $files = Storage::disk('local')->files('dahua-drafts');
    expect($files)->toHaveCount(1)
        ->and(Storage::disk('local')->get($files[0]))->not->toContain('sample-private', 'sample-user', '10.77.0.3');
    $this->assertDatabaseCount('dahua_devices', 0);
    $this->postJson(route('dahua.setup.preview'), compact('draft') + ['channel' => 17])->assertNotFound();
    $this->postJson(route('dahua.setup.preview'), compact('draft') + ['channel' => 7])->assertOk()->assertHeader('content-type', 'image/jpeg')
        ->assertHeader('Cache-Control', 'no-store, private');
    Http::assertSentCount(10);
    $save = compact('draft') + ['name' => 'Офис', 'cameras' => [['number' => 13, 'name' => 'Склад'], ['number' => 7, 'name' => 'Вход']]];
    $this->postJson(route('dahua.setup.save'), array_replace($save, ['cameras' => [['number' => 1, 'name' => 'Подмена']]]))->assertUnprocessable();
    $this->postJson(route('dahua.setup.save'), array_replace($save, ['cameras' => array_fill(0, 2, $save['cameras'][0])]))->assertUnprocessable();
    $this->postJson(route('dahua.setup.save'), $save)->assertOk()->assertJsonCount(2, 'created');
    $this->postJson(route('dahua.setup.save'), $save)->assertGone();
    expect(Storage::disk('local')->files('dahua-drafts'))->toBeEmpty();
    $device = DahuaDevice::sole();
    expect($device->snapshot_base_url)->toBe('http://10.77.0.3:8080')
        ->and($device->snapshot_password)->toBe('sample-private')
        ->and($device->getRawOriginal('snapshot_password'))->not->toContain('sample-private')
        ->and($device->device_type)->toBe('nvr')
        ->and($device->cameras()->orderBy('channel')->pluck('name')->all())->toBe(['Вход', 'Склад'])
        ->and(Camera::where('is_active', true)->count())->toBe(0);
    $this->assertDatabaseCount('camera_rules', 0);
    $this->assertDatabaseMissing('camera_event_sources', ['transport' => 'cgi']);
    $this->assertDatabaseCount('listener_controls', 0);
    $this->assertDatabaseCount('jobs', 0);
    $this->postJson(route('dahua.setup.discover'), $this->input)->assertConflict();
    Http::assertSentCount(10);
});

it('rejects credentials in URLs and destinations outside the administrator network', function (string $address) {
    Http::fake();
    $this->actingAs($this->admin)->postJson(route('dahua.setup.discover'), ['address' => $address] + $this->input)->assertUnprocessable()
        ->assertDontSee('sample-private');
    Http::assertNothingSent();
})->with(['http://name:pw@10.77.0.3', 'https://127.0.0.1', '10.77.0.3:8081', '10.77.0.3/cgi-bin/test', '10.77.0.3?token=x']);

it('can save an NVR alone and cancels or expires an unused draft', function (string $action) {
    wizardNvr();
    $this->actingAs($this->admin);
    $draft = $this->postJson(route('dahua.setup.discover'), ['address' => '10.77.0.3', 'scheme' => 'https', 'port' => 443] + $this->input)->assertOk()->json('draft');
    $data = compact('draft') + ['name' => 'Дом', 'cameras' => []];
    if ($action === 'save') {
        $this->postJson(route('dahua.setup.save'), $data)->assertOk()->assertJsonCount(0, 'created');
        expect(DahuaDevice::sole()->snapshot_base_url)->toBe('https://10.77.0.3');
    } elseif ($action === 'cancel') {
        $this->postJson(route('dahua.setup.cancel'), compact('draft'))->assertNoContent();
    } else {
        $this->travel(16)->minutes();
        $this->postJson(route('dahua.setup.preview'), compact('draft') + ['channel' => 7])->assertGone();
        ConnectionDraft::prune();
    }
    $this->postJson(route('dahua.setup.save'), $data)->assertGone();
    expect(Storage::disk('local')->files('dahua-drafts'))->toBeEmpty();
    $this->assertDatabaseCount('cameras', 0);
})->with(['save', 'cancel', 'expire']);

it('refuses another administrator access to a draft', function () {
    wizardNvr();
    $draft = $this->actingAs($this->admin)->postJson(route('dahua.setup.discover'), $this->input)->assertOk()->json('draft');
    $this->actingAs(User::factory()->create());
    $this->postJson(route('dahua.setup.preview'), compact('draft') + ['channel' => 7])->assertGone();
    $this->postJson(route('dahua.setup.save'), compact('draft') + ['name' => 'Дом', 'cameras' => []])->assertGone();
    Http::assertSentCount(9);
});

it('uses only stored connection details and rolls back an entire batch on a concurrent addition', function () {
    $device = DahuaDevice::factory()->create(['snapshot_base_url' => 'http://10.77.0.3', 'device_type' => 'nvr']);
    $original = $device->refresh()->getRawOriginal();
    wizardNvr();
    $draft = $this->actingAs($this->admin)->postJson(route('dahua.setup.discover'), ['device' => $device->id, 'address' => 'http://10.77.0.21'])->assertOk()
        ->assertDontSee('snapshot-password')->json('draft');
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '10.77.0.21'));
    app(DahuaConfiguration::class)->saveCamera(new Camera, ['name' => 'Первая', 'dahua_device_id' => $device->id, 'channel' => 13, 'is_active' => false]);
    $this->postJson(route('dahua.setup.save'), compact('draft') + ['name' => 'Подмена', 'cameras' => [['number' => 7, 'name' => 'Новая'], ['number' => 13, 'name' => 'Дубль']]])->assertConflict();
    expect(Camera::sole()->name)->toBe('Первая')->and($device->refresh()->getRawOriginal())->toBe($original);
});

it('stops all further previews after the first rejection', function () {
    wizardNvr()->pushStatus(403);
    $draft = $this->actingAs($this->admin)->postJson(route('dahua.setup.discover'), $this->input)->assertOk()->json('draft');
    foreach ([7, 13] as $channel) {
        $this->postJson(route('dahua.setup.preview'), compact('draft', 'channel'))->assertGone();
    }
    Http::assertSentCount(10);
});

it('serves the direct IPC as one camera without inventing a rule', function () {
    $ipc = require __DIR__ . '/../Fixtures/dahua-discovery-ipc.php';
    Http::fakeSequence()->push($ipc['model'])->push($ipc['firmware'])->push($ipc['cgi']);
    $draft = $this->actingAs($this->admin)->postJson(route('dahua.setup.discover'), $this->input)->assertOk()->assertJsonPath('single', true)->json('draft');
    $this->postJson(route('dahua.setup.save'), compact('draft') + ['name' => 'Дверь', 'cameras' => [['number' => 1, 'name' => 'Дверь']]])->assertOk();
    expect(Camera::sole()->channel)->toBe(1)->and(DahuaDevice::sole()->device_type)->toBe('ipc');
    $this->assertDatabaseCount('camera_rules', 0);
});

it('invalidates an existing-device draft when its connection is edited', function () {
    $device = DahuaDevice::factory()->create(['snapshot_base_url' => 'http://10.77.0.3']);
    wizardNvr();
    $draft = $this->actingAs($this->admin)->postJson(route('dahua.setup.discover'), ['device' => $device->id])->assertOk()->json('draft');
    $device->update(['snapshot_password' => 'updated-fixture']);
    $this->postJson(route('dahua.setup.preview'), compact('draft') + ['channel' => 7])->assertGone();
    $this->postJson(route('dahua.setup.save'), compact('draft') + ['name' => 'Дом', 'cameras' => [['number' => 7, 'name' => 'Окно']]])->assertGone();
    $this->assertDatabaseCount('cameras', 0);
    Http::assertSentCount(9);
});

it('does not let a broken photograph prevent another camera preview', function () {
    wizardNvr()->push('not-jpeg', 200, ['Content-Type' => 'image/jpeg'])->push(syntheticEventJpeg(640, 360), 200, ['Content-Type' => 'image/jpeg']);
    $draft = $this->actingAs($this->admin)->postJson(route('dahua.setup.discover'), $this->input)->assertOk()->json('draft');
    $this->postJson(route('dahua.setup.preview'), compact('draft') + ['channel' => 7])->assertNotFound();
    $this->postJson(route('dahua.setup.preview'), compact('draft') + ['channel' => 13])->assertOk()->assertHeader('content-type', 'image/jpeg');
    Http::assertSentCount(11);
});

it('rejects a draft after changing sessions even for the same operator', function () {
    wizardNvr();
    $draft = $this->actingAs($this->admin)->postJson(route('dahua.setup.discover'), $this->input)->assertOk()->json('draft');
    $this->withCookie(config('session.cookie'), Str::random(40));
    $this->postJson(route('dahua.setup.preview'), compact('draft') + ['channel' => 7])->assertGone();
    Http::assertSentCount(9);
});

it('assigns recipients per camera with a common time window and validates active clients before saving', function () {
    wizardNvr();
    $draft = $this->actingAs($this->admin)->postJson(route('dahua.setup.discover'), $this->input)->assertOk()->json('draft');
    $first = $this->postJson(route('dahua.setup.recipient'), compact('draft') + ['name' => 'Анна', 'max_chat_id' => '-10000'])->assertCreated()->assertJsonMissingPath('max_chat_id')->json('id');
    $this->postJson(route('dahua.setup.recipient'), compact('draft') + ['name' => 'Дубль', 'max_chat_id' => '-10000'])->assertConflict();
    $other = Client::factory()->create(['is_active' => false]);
    $data = compact('draft') + ['name' => 'Дом', 'notify_from' => '20:00', 'notify_until' => '08:00', 'cameras' => [
        ['number' => 7, 'name' => 'Окно', 'clients' => [$first, $other->id]],
        ['number' => 13, 'name' => 'Вход', 'clients' => [$first]],
    ]];
    $this->postJson(route('dahua.setup.save'), $data)->assertUnprocessable();
    $this->assertDatabaseCount('dahua_devices', 0);
    $other->update(['is_active' => true]);
    $this->postJson(route('dahua.setup.save'), array_replace($data, ['notify_from' => '08:00']))->assertUnprocessable();
    $this->postJson(route('dahua.setup.save'), $data)->assertOk()->assertJsonPath('recipientCount', 2);
    $this->assertDatabaseCount('camera_client', 3);
    expect(Camera::where('notify_from', '20:00')->where('notify_until', '08:00')->where('is_active', false)->count())->toBe(2);
});
