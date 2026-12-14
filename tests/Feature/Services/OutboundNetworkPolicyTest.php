<?php

use App\Models\Camera;
use App\Models\DahuaDevice;
use App\Services\DahuaClient;
use App\Services\DahuaNetworkPolicy;
use App\Services\MaxClient;
use App\Services\MaxNetworkPolicy;
use App\Services\OutboundAddress;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'services.dahua.allowed_networks' => '10.99.20.0/24,10.99.21.15',
        'services.dahua.allowed_ports' => '80,443,8080',
        'services.dahua.denied_networks' => '10.99.20.8/30',
    ]);
});

test('Dahua allows an explicitly configured LAN address and port', function () {
    $policy = app(DahuaNetworkPolicy::class);

    expect($policy->check('https://10.99.20.16:8080'))->toBe('10.99.20.16')
        ->and($policy->check('http://10.99.21.15'))->toBe('10.99.21.15');
});

test('Dahua denies destinations outside assigned networks or assigned ports', function (string $origin, string $reason) {
    expect(fn () => app(DahuaNetworkPolicy::class)->check($origin))->toThrow(UnexpectedValueException::class, $reason);
})->with([
    ['http://10.99.22.1', 'dahua_address_denied'],
    ['http://10.99.20.9', 'dahua_address_denied'],
    ['http://10.99.20.255', 'dahua_address_denied'],
    ['http://10.99.20.0', 'dahua_address_denied'],
    ['http://10.99.20.1:8000', 'dahua_port_denied'],
    ['http://[::ffff:10.99.20.1]', 'dahua_ipv6_unsupported'],
    ['http://[2001:4860::1]', 'dahua_ipv6_unsupported'],
    ['http://012.99.20.1', 'dahua_invalid_origin'],
    ['http://0x7f.1', 'dahua_invalid_origin'],
    ['http://2130706433', 'dahua_invalid_origin'],
    ['http://127.1', 'dahua_invalid_origin'],
    ['http://127.1.', 'dahua_invalid_origin'],
    ['http://10.99.20.1%00', 'dahua_invalid_origin'],
    ['http://username:secret@10.99.20.1', 'dahua_invalid_origin'],
    ['http://10.99.20.1#abc', 'dahua_invalid_origin'],
    ['http://10.99.20.1?abc', 'dahua_invalid_origin'],
    ['http://10.99.20.1//', 'dahua_invalid_origin'],
]);

test('Dahua keeps service and reserved addresses denied inside a broad allowlist', function () {
    config([
        'app.url' => 'https://10.99.20.60',
        'services.dahua.webhook_base_url' => 'https://10.99.20.61',
        'database.connections.pgsql.host' => '10.99.20.62',
        'services.dahua.allowed_networks' => '0.0.0.0/0',
    ]);
    $policy = app(DahuaNetworkPolicy::class);
    foreach (['0.0.0.0', '127.0.0.2', '169.254.169.254', '168.63.129.16', '100.100.100.200', '224.0.0.1', '255.255.255.255', '192.0.2.1', '10.99.20.60', '10.99.20.61', '10.99.20.62'] as $address) {
        expect(fn () => $policy->check('http://' . $address))->toThrow(UnexpectedValueException::class);
    }
});

test('Dahua validates all DNS answers before selecting an address', function (array $addresses, ?string $reason) {
    $this->mock(OutboundAddress::class)->shouldReceive('resolve')->once()->with('camera.test')->andReturn($addresses);
    $check = fn () => app(DahuaNetworkPolicy::class)->check('http://camera.test');

    if ($reason === null) {
        expect($check())->toBe('10.99.20.16');
    } else {
        expect($check)->toThrow(UnexpectedValueException::class, $reason);
    }
})->with([
    'allowed A' => [['10.99.20.16'], null],
    'mixed A' => [['10.99.20.16', '169.254.169.254'], 'dahua_address_denied'],
    'mixed A and AAAA' => [['10.99.20.16', '::ffff:10.99.20.16'], 'dahua_ipv6_unsupported'],
]);

test('empty or invalid Dahua settings fail closed before networking', function (string $key, string $value, string $reason) {
    config(["services.dahua.{$key}" => $value]);
    $this->mock(OutboundAddress::class)->shouldNotReceive('resolve');

    expect(fn () => app(DahuaClient::class)->snapshot('http://camera.test', 'fixture-user', 'fixture-secret', 1))
        ->toThrow(UnexpectedValueException::class, $reason);
})->with([
    ['allowed_networks', '', 'dahua_empty_allowlist'],
    ['allowed_networks', '10.0.0.0/33', 'dahua_invalid_allowed_networks'],
    ['allowed_ports', '80,65536', 'dahua_invalid_allowed_ports'],
    ['denied_networks', '::1/128', 'dahua_invalid_denied_networks'],
]);

test('network audit lists device and legacy issues without leaking connection data', function () {
    $this->mock(OutboundAddress::class)->shouldNotReceive('resolve');
    $device = DahuaDevice::factory()->create([
        'snapshot_base_url' => 'http://camera.test:9999', 'snapshot_password' => 'protected-device-secret',
    ]);
    $camera = Camera::factory()->create([
        'dahua_device_id' => null, 'snapshot_base_url' => 'http://user:protected-url-secret@camera.test',
    ]);
    Camera::factory()->create(['dahua_device_id' => null, 'snapshot_base_url' => 'http://pending.test']);
    config(['services.max.base_url' => 'https://user:protected-max-secret@platform-api2.max.ru']);

    expect(Artisan::call('dahua:network-audit', ['--json' => true]))->toBe(1);
    $output = Artisan::output();
    $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    expect($output)->not->toContain('protected-', 'camera.test', 'pending.test')
        ->and($report['checked'])->toBe(['device' => 1, 'legacy_snapshot' => 2])
        ->and($report['dns_pending'])->toBe(1)
        ->and($report['issues'])->toContain(
            ['scope' => 'device', 'id' => $device->id, 'reason' => 'dahua_port_denied'],
            ['scope' => 'legacy_snapshot', 'id' => $camera->id, 'reason' => 'dahua_invalid_origin'],
            ['scope' => 'max_bot_origin', 'reason' => 'max_bot_origin_denied'],
        );
});

test('network audit visits each eligible legacy snapshot once across three pages', function () {
    $device = DahuaDevice::factory()->create(['snapshot_base_url' => 'http://10.99.20.16']);
    $rows = [];
    $expectedIds = [];
    for ($id = 1; $id <= 2005; $id++) {
        // Include both branches of the OR and a linked camera without a
        // mirrored origin at each page boundary.
        $excluded = in_array($id, [1000, 2001], true);
        $hasOrigin = $id % 500 === 1 && ! $excluded;
        $rows[] = [
            'id' => $id,
            'name' => "Audit camera {$id}",
            'channel' => $id,
            'dahua_device_id' => $hasOrigin || $excluded ? $device->id : null,
            'snapshot_base_url' => $hasOrigin ? 'http://10.99.22.1' : null,
        ];
        if (! $excluded) {
            $expectedIds[] = $id;
        }
    }
    Camera::query()->insert($rows);

    expect(Artisan::call('dahua:network-audit', ['--json' => true]))->toBe(1);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['checked']['legacy_snapshot'])->toBe(count($expectedIds))
        ->and(array_column($report['issues'], 'id'))->toBe($expectedIds);
});

test('MAX refuses to send Authorization or a JPEG to an untrusted upload URL', function (string $url) {
    Http::fake();
    Http::preventStrayRequests();
    config(['services.max.token' => 'fixture-max-secret']);

    expect(fn () => app(MaxClient::class)->uploadImage($url, 'fixture-image'))->toThrow(UnexpectedValueException::class);
    Http::assertNothingSent();
})->with([
    'https://upload.test/uploadImage?sig=private',
    'https://iu.oneme.ru.invalid/uploadImage',
    'https://sub.iu.oneme.ru/uploadImage',
    'https://iu.oneme.ru@other.test/uploadImage',
    'https://user:secret@iu.oneme.ru/uploadImage',
    'http://iu.oneme.ru/uploadImage',
    'https://iu.oneme.ru:8443/uploadImage',
    'https://iu.oneme.ru/other',
    'https://iu.oneme.ru/other/../uploadImage',
    'https://iu.oneme.ru/%75ploadImage',
    'https://iu.oneme.ru/uploadImage#fragment',
    'https://iu.oneme.ru/uploadImage?signature=%xy',
    'https://platform-api2.max.ru/uploadImage',
]);

test('MAX checks the upload URL returned by the Bot API and preserves signed queries on image POST', function () {
    $url = 'https://iu.oneme.ru/uploadImage?r=%2fA%2b+%20&part=&part=%25&sig=x/y?z';
    config(['services.max.token' => 'fixture-max-secret']);
    Http::preventStrayRequests();
    Http::fake([
        'https://platform-api2.max.ru/uploads*' => Http::response(['url' => $url]),
        'https://iu.oneme.ru/uploadImage*' => Http::response(['photos' => [['token' => 'media']]]),
    ]);

    $client = app(MaxClient::class);
    expect($client->createImageUploadUrl())->toBe($url)
        ->and($client->uploadImage($url, 'fixture-image'))->toBe('media');
    Http::assertSent(fn ($request) => $request->url() === $url && $request->hasHeader('Authorization', 'fixture-max-secret'));
});

test('MAX never reads credentials for a configured origin outside the Bot API allowlist', function () {
    Http::fake();
    config(['services.max.base_url' => 'https://iu.oneme.ru']);

    expect(fn () => app(MaxClient::class)->inspectBot('fixture-max-secret'))
        ->toThrow(UnexpectedValueException::class, 'max_bot_origin_denied');
    Http::assertNothingSent();
});

test('MAX accepts public IPv4 and IPv6 and rejects any nonpublic DNS answer', function (array $answers, ?string $allowed) {
    $this->mock(OutboundAddress::class)->shouldReceive('resolve')->once()->with('iu.oneme.ru')->andReturn($answers);
    $resolve = fn () => MaxNetworkPolicy::address('https://iu.oneme.ru');

    if ($allowed === null) {
        expect($resolve)->toThrow(UnexpectedValueException::class, 'max_address_denied');
    } else {
        expect($resolve())->toBe($allowed);
    }
})->with([
    [['2001:4860:4860::8888', '8.8.8.8'], '8.8.8.8'],
    [['2001:4860:4860::8888'], '2001:4860:4860::8888'],
    [['8.8.8.8', '10.99.20.16'], null],
    [['8.8.8.8', '::ffff:8.8.8.8'], null],
    [['2002:7f00:1::1'], null],
]);

test('MAX rejects an untrusted upload destination returned by the Bot API before loading the image', function () {
    config(['services.max.token' => 'fixture-max-secret']);
    Http::fake(['https://platform-api2.max.ru/uploads*' => Http::response([
        'url' => 'https://iu.oneme.ru.invalid/uploadImage?r=private',
    ])]);
    Http::preventStrayRequests();

    expect(fn () => app(MaxClient::class)->createImageUploadUrl())->toThrow(UnexpectedValueException::class, 'max_image_origin_or_path_denied');
    Http::assertSentCount(1);
});

test('legacy webhook returns controlled failure when the snapshot destination is blocked', function () {
    config(['services.dahua.allowed_networks' => '0.0.0.0/0']);
    $camera = Camera::factory()->create([
        'channel' => 13, 'is_active' => true, 'dahua_device_id' => null,
        'snapshot_base_url' => 'http://127.0.0.1',
    ]);

    $this->get('/webhooks/dahua?' . http_build_query([
        'camera' => $camera->id, 'token' => $camera->webhook_token,
        'event' => 'ivs', 'channel' => 13, 'rule' => 'perimeter',
    ]))->assertServiceUnavailable();

    $this->assertDatabaseHas('camera_events', ['camera_id' => $camera->id, 'ingestion_status' => 'failed']);
    $this->assertDatabaseCount('jobs', 0);
});
