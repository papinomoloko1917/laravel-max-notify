<?php

use App\Services\CameraEvents\Images\DahuaJpegNormalizer;
use App\Services\DahuaDiscovery\ChannelRules;
use App\Services\DahuaDiscovery\DahuaDeviceDiscovery;
use App\Services\DahuaDiscovery\DiscoveryStatus as Status;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/../Fixtures/synthetic-jpeg.php';
require_once __DIR__ . '/../Fixtures/synthetic-dahua-jpeg.php';

const DISCOVERY_CHALLENGE = ['WWW-Authenticate' => 'Digest realm="fixture", nonce="test-nonce", qop="auth"'];

beforeEach(function () {
    config(['services.dahua.allowed_networks' => '10.77.0.0/24', 'services.dahua.allowed_ports' => '80']);
    Http::preventStrayRequests();
    $this->nvr = require __DIR__ . '/../Fixtures/dahua-discovery.php';
    $this->discovery = new DahuaDeviceDiscovery('http://10.77.0.11:80/', 'fake-user', 'fixture-secret');
});

it('reads only the selected CGI resources and joins sparse camera states by hardware index', function () {
    $fixture = $this->nvr;
    Http::fake(function (Request $request, array $options) use ($fixture) {
        expect($options['allow_redirects'])->toBeFalse()
            ->and($options['verify'])->toBeTrue()
            ->and($request->url())->not->toContain('fixture-secret', 'fake-user');
        $resource = str_replace('http://10.77.0.11/cgi-bin/', '', $request->url());
        if ($resource === 'api/LogicDeviceManager/getCameraState') {
            if (! $request->hasHeader('Authorization')) {
                expect($request->body())->toBe('');

                return Http::response('', 401, DISCOVERY_CHALLENGE);
            }
            expect(str_starts_with($request->header('Authorization')[0], 'Digest '))->toBeTrue();
            expect($request->method())->toBe('POST')->and($request->data())->toBe(['uniqueChannels' => [-1]]);

            return Http::response($fixture['states']);
        }
        expect($request->method())->toBe('GET');

        return Http::response($fixture[match ($resource) {
            'magicBox.cgi?action=getDeviceType' => 'model',
            'magicBox.cgi?action=getDeviceClass' => 'class',
            'magicBox.cgi?action=getSoftwareVersion' => 'firmware',
            'IntervideoManager.cgi?action=getVersion&Name=CGI' => 'cgi',
            'devVideoInput.cgi?action=getCollect' => 'inputs',
            'magicBox.cgi?action=getProductDefinition&name=MaxRemoteInputChannels' => 'maximum',
            'configManager.cgi?action=getConfig&name=ChannelTitle' => 'titles',
            'eventManager.cgi?action=getExposureEvents' => 'events',
        }]);
    });
    $d = $this->discovery;
    expect($d->testConnection())->toBe(Status::Ok);
    $info = $d->getDeviceInfo();
    expect([$info->type, $info->model, $info->firmware, $info->buildDate, $info->cgiVersion, $info->remoteCapacity, $info->localInputs])
        ->toBe(['NVR', 'DHI-NVR4232-4KS2/L', '4.003.0000000.1.R', '2024-05-15', '2.84', 32, 0])
        ->and($info->reportedClass)->toBe('NVR')
        ->and(array_keys($d->getChannels()->items))->toBe([7, 9, 13, 17])
        ->and($d->getChannelStatus(7)->title)->toBe('Вход № 1')
        ->and($d->getChannelStatus(13)->connection)->toBe('Connected')
        ->and($d->getChannelStatus(17)->connection)->toBe('Empty')
        ->and($d->getChannelSnapshot(9)->status)->toBe(Status::SnapshotUnavailable)
        ->and($d->getChannelSnapshot(17)->status)->toBe(Status::SnapshotUnavailable)
        ->and($d->getChannelSnapshot(32)->status)->toBe(Status::Unknown)
        ->and($d->getChannelSnapshot(0)->status)->toBe(Status::Invalid)
        ->and($d->getChannelRules(7)->status)->toBe(Status::Unknown)
        ->and($d->getAnalyticsCapabilities()->eventCodes)->toBe(['CrossLineDetection', 'CrossRegionDetection', 'SmartMotionHuman', 'SmartMotionVehicle']);
    Http::assertSentCount(10);
});

it('recognizes the direct IPC and checks only physical channel one without a recorder state claim', function () {
    $jpeg = syntheticEventJpeg(320, 180);
    $ipc = require __DIR__ . '/../Fixtures/dahua-discovery-ipc.php';
    Http::fakeSequence()->push($ipc['model'])->push($ipc['firmware'])->push($ipc['cgi'])
        ->push($jpeg, 200, ['Content-Type' => 'image/jpeg']);
    $d = $this->discovery;
    expect($d->getDeviceInfo()->type)->toBe('IPC')
        ->and($d->getChannelStatus(1)->status)->toBe(Status::Unknown)
        ->and($d->getChannelSnapshot(2)->status)->toBe(Status::Unknown);
    $check = $d->getChannelSnapshot(1);
    expect([$check->width, $check->height, $check->correction, $check->originalSha256])->toBe([320, 180, null, hash('sha256', $jpeg)]);
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'snapshot.cgi?channel=1'));
    Http::assertSentCount(4);
});

it('reports COM only after strict verification of the actual sample and rejects damage or concatenation', function () {
    $jpeg = syntheticIpcGap();
    $headers = ['Content-Type' => 'image/jpeg'];
    Http::fakeSequence()->push($this->nvr['model'])->push($this->nvr['class'])->push('', 401, DISCOVERY_CHALLENGE)->push($this->nvr['states'])->push($this->nvr['titles'])
        ->push($jpeg, 200, $headers)->push(substr_replace($jpeg, 'X', 4400, 1), 200, $headers)->push($jpeg . $jpeg, 200, $headers);
    $d = $this->discovery;
    $result = $d->getChannelSnapshot(7);
    expect([$result->status, $result->width, $result->height, $result->correction, $result->originalSha256])
        ->toBe([Status::Ok, 2688, 1520, DahuaJpegNormalizer::COM_PADDING, hash('sha256', $jpeg)])
        ->and($d->getChannelSnapshot(7)->status)->toBe(Status::Invalid)
        ->and($d->getChannelSnapshot(7)->status)->toBe(Status::Invalid);
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'snapshot.cgi?channel=7'));
})->group('cgi-archive');

it('stops the session at the first final Digest or permission rejection', function (int $code, Status $status) {
    Http::fakeSequence()->push($this->nvr['model'])->push($this->nvr['class'])->push('', 401, DISCOVERY_CHALLENGE)->push($this->nvr['states'])->push('fake-secret', $code);
    $d = $this->discovery;
    expect($d->getChannels()->titles)->toBe($status)
        ->and($d->getChannelStatus(7)->connection)->toBe('Connected')
        ->and($d->getDeviceInfo()->model)->toBe('DHI-NVR4232-4KS2/L')
        ->and($d->testConnection())->toBe($status)
        ->and($d->getChannelRules(7)->status)->toBe($status)
        ->and($d->getChannelSnapshot(7)->status)->toBe($status)
        ->and($d->getAnalyticsCapabilities()->status)->toBe($status);
    Http::assertSentCount(5);
})->with([[401, Status::AuthenticationFailed], [403, Status::Denied]]);

it('stops on a rejected snapshot and never serializes credentials', function () {
    Http::fakeSequence()->push('type=DH-IPC-X')->push('denied fake-secret', 401);
    $d = $this->discovery;
    expect($d->getChannelSnapshot(1)->status)->toBe(Status::AuthenticationFailed)
        ->and($d->getChannelSnapshot(1)->status)->toBe(Status::AuthenticationFailed)
        ->and(print_r($d, true))->not->toContain('fixture-secret', 'fake-user', 'fake-secret')
        ->and(fn () => serialize($d))->toThrow(Exception::class);
    Http::assertSentCount(2);
});

it('rejects unauthorized origins and ports even before the HTTP fake', function (string $origin) {
    Http::fake();
    $d = new DahuaDeviceDiscovery($origin, 'fake', 'test');
    expect($d->testConnection())->toBe(Status::Blocked)->and($d->getChannelSnapshot(1)->status)->toBe(Status::Blocked);
    Http::assertNothingSent();
})->with(['http://127.0.0.1', 'http://10.77.0.1:8080', 'http://10.76.0.11', 'http://user:pass@10.77.0.11', 'http://10.77.0.11/path', 'http://10.77.0.255']);

it('does not follow a redirect or expose a connection error', function () {
    Http::fakeSequence()->push('', 302, ['Location' => 'https://invalid.test'])->pushStatus(404);
    expect($this->discovery->testConnection())->toBe(Status::Unknown);
    Http::assertSentCount(1);
});

it('reports a timeout using a safe message', function () {
    Http::fake(fn () => throw new ConnectionException('timeout fake-secret'));
    $result = $this->discovery->testConnection();
    expect($result)->toBe(Status::Offline)->and($result->message())->not->toContain('fake-secret');
});

it('keeps safe titles when camera states are ambiguous and does not infer a live stream', function () {
    Http::fakeSequence()->push($this->nvr['model'])->push($this->nvr['class'])->push('', 401, DISCOVERY_CHALLENGE)->push(['states' => [
        ['channel' => 6, 'connectionState' => 'Connected'], ['channel' => 6, 'connectionState' => 'Empty'],
    ]])->push("table.ChannelTitle[6].Name=Камера 7\ntable.ChannelTitle[12].Name=https://fake-secret\nPassword=fake-secret")
        ->push("events[0]=VideoMotion\nevents[1]=SmartMotionHuman");
    $channels = $this->discovery->getChannels();
    expect($channels->connections)->toBe(Status::Invalid)
        ->and($channels->items[7]->title)->toBe('Камера 7')
        ->and($channels->items[7]->connection)->toBeNull()
        ->and(json_encode($channels))->not->toContain('fake-secret')
        ->and($this->discovery->getAnalyticsCapabilities()->eventCodes)->toBe(['SmartMotionHuman']);
});

it('preserves partial information when optional data is unsupported, malformed or empty', function () {
    Http::fakeSequence()->push($this->nvr['model'])->push($this->nvr['class'])->push('version=1.2,build:2024-02-31')->push('')->pushStatus(404)->push('result=32')
        ->push('', 401, DISCOVERY_CHALLENGE)->pushStatus(404)->push($this->nvr['titles'])->push($this->nvr['rules']);
    $d = $this->discovery;
    $info = $d->getDeviceInfo();
    expect($info->firmware)->toBe('1.2')->and($info->buildDate)->toBeNull()
        ->and($info->remoteCapacity)->toBeNull()->and($info->cgiVersion)->toBeNull()
        ->and($d->getChannels()->connections)->toBe(Status::Unsupported)
        ->and($d->getChannelStatus(13)->title)->toBe('Въезд')
        ->and($d->getAnalyticsCapabilities()->status)->toBe(Status::Unknown);
});

it('rejects malformed, truncated and oversized metadata', function (string $kind) {
    [$body,$headers] = match ($kind) {
        'big' => [str_repeat('a', 262145), []],
        'length' => ['type=IPC-1', ['Content-Length' => '42']],
        'compressed' => ['type=IPC-1', ['Content-Encoding' => 'gzip']],
        'duplicate' => ["type=IPC-1\ntype=NVR-1", []],
        'html' => ['<html>Error</html>', []],
        'nul' => ["type=IPC-1\0", []],
    };
    Http::fakeSequence()->push($body, 200, $headers);
    expect($this->discovery->testConnection())->toBe(Status::Invalid);
})->with(['big', 'length', 'compressed', 'duplicate', 'html', 'nul']);

it('keeps documented rule positions separate from event IDs in an offline example', function () {
    $config = <<<'CFG'
table.VideoAnalyseRule[6][0].Name=Линия входа
table.VideoAnalyseRule[6][0].Type=CrossLineDetection
table.VideoAnalyseRule[6][0].Enable=true
table.VideoAnalyseRule[6][0].EventHandler.Password=fake-secret
table.VideoAnalyseRule[6][0].RuleID=5
table.VideoAnalyseRule[6][2].Type=CrossRegionDetection
table.VideoAnalyseRule[6][2].Name=Зона № 2
table.VideoAnalyseRule[6][2].Enable=false
table.VideoAnalyseRule[12][0].Type=CrossRegionDetection
CFG;
    $result = ChannelRules::fromDocumentedConfig(7, $config);
    expect($result->items)->toHaveCount(2)
        ->and($result->items[0]->name)->toBe('Линия входа')
        ->and($result->items[0]->enabled)->toBeTrue()
        ->and($result->items[1]->configIndex)->toBe(2)
        ->and($result->items[1]->enabled)->toBeFalse()
        ->and(json_encode($result))->not->toContain('fake-secret', 'RuleID')
        ->and(ChannelRules::fromDocumentedConfig(1, $config)->status)->toBe(Status::Unknown);
});

it('does not choose a hardware profile when model and device class disagree', function () {
    Http::fakeSequence()->push($this->nvr['model'])->push('class=IPC');
    $d = $this->discovery;
    expect($d->getDeviceInfo()->status)->toBe(Status::Invalid)
        ->and($d->getChannels()->items)->toBeEmpty()
        ->and($d->getChannelSnapshot(1)->status)->toBe(Status::Invalid);
    Http::assertSentCount(2);
});

it('isolates malformed and duplicate slots without relabelling a valid physical input', function () {
    Http::fakeSequence()->push($this->nvr['model'])->push($this->nvr['class'])->push('', 401, DISCOVERY_CHALLENGE)
        ->push(['states' => [
            ['channel' => 6, 'connectionState' => 'Connected'],
            ['channel' => 6, 'connectionState' => 'Disable'],
            ['channel' => '7', 'connectionState' => 'Connected'],
            ['channel' => 8, 'connectionState' => 'unexpected-private-field'],
            ['channel' => 9, 'connectionState' => 'Disable'],
            ['channel' => 12, 'connectionState' => 'Connected'],
        ]])->pushStatus(404);
    $d = $this->discovery;
    $channels = $d->getChannels();
    expect($channels->connections)->toBe(Status::Invalid)
        ->and(array_keys($channels->items))->toBe([7, 9, 10, 13])
        ->and($d->getChannelStatus(13)->connection)->toBe('Connected')
        ->and($d->getChannelStatus(7)->connection)->toBeNull()
        ->and($d->getChannelStatus(9)->status)->toBe(Status::Unknown)
        ->and(json_encode($channels))->not->toContain('unexpected-private-field')
        ->and($d->getChannelStatus(10)->message())->toBe('Камера отключена.')
        ->and($d->getChannelSnapshot(7)->status)->toBe(Status::Invalid)
        ->and($d->getChannelSnapshot(10)->status)->toBe(Status::SnapshotUnavailable);
    Http::assertSentCount(5);
});

it('does not interpret a numeric JSON object as a list of camera states', function () {
    Http::fakeSequence()->push($this->nvr['model'])->push($this->nvr['class'])->push('', 401, DISCOVERY_CHALLENGE)
        ->push('{"states":{"0":{"channel":6,"connectionState":"Connected"}}}')->push('');
    $channels = $this->discovery->getChannels();
    expect($channels->connections)->toBe(Status::Invalid)->and($channels->items)->toBeEmpty();
});

it('previews only a verified IPC image from the same request without exposing the original COM payload', function () {
    $ipc = require __DIR__ . '/../Fixtures/dahua-discovery-ipc.php';
    $headers = ['Content-Type' => 'image/jpeg'];
    $jpeg = syntheticIpcGap();
    Http::fakeSequence()->push($ipc['model'])->push($jpeg, 200, $headers)
        ->push(substr_replace($jpeg, 'X', 4400, 1), 200, $headers)->pushStatus(404);
    $images = [];
    $preview = function (string $image) use (&$images): void {
        $images[] = $image;
    };
    $d = $this->discovery;
    $result = $d->getChannelSnapshot($ipc['snapshot']['channel'], $preview);
    expect([$result->width, $result->height])->toBe([$ipc['snapshot']['width'], $ipc['snapshot']['height']])
        ->and($result->correction)->toBe(DahuaJpegNormalizer::COM_PADDING)
        ->and($result->originalSha256)->toBe(hash('sha256', $jpeg))
        ->and($d->getChannelSnapshot(1, $preview)->status)->toBe(Status::Invalid)
        ->and($d->getChannelSnapshot(1, $preview)->status)->toBe(Status::SnapshotUnavailable)
        ->and($images)->toHaveCount(1)
        ->and($images[0])->not->toContain('Synthetic')
        ->and(array_slice(getimagesizefromstring($images[0]), 0, 2))->toBe([320, 181])
        ->and(json_encode($result, JSON_THROW_ON_ERROR))->not->toContain('fixture-secret', 'Synthetic', 'base64');
    Http::assertSentCount(4);
})->group('cgi-archive');

it('distinguishes no advertised IVS from an unreadable event list', function () {
    Http::fakeSequence()->push("events[0]=VideoMotion\nevents[1]=AlarmLocal")->push('');
    $supported = $this->discovery->getAnalyticsCapabilities();
    expect($supported->status)->toBe(Status::Ok)
        ->and($supported->eventCodes)->toBeEmpty()
        ->and($this->discovery->getAnalyticsCapabilities()->status)->toBe(Status::Unknown);
});

it('reconstructs the measured 32-slot NVR without treating titles as evidence of connectivity', function () {
    // Measured states from Phase 7.3. All names and pixels are synthetic.
    $states = $titles = [];
    foreach (range(0, 31) as $index) {
        $states[] = ['channel' => $index, 'connectionState' => match (true) {
            $index >= 16 => 'Empty',
            in_array($index, [8, 15], true) => 'Unconnect',
            default => 'Connected',
        }];
        $titles[] = "table.ChannelTitle[{$index}].Name=Камера " . ($index + 1);
    }
    Http::fakeSequence()->push($this->nvr['model'])->push($this->nvr['class'])->push('', 401, DISCOVERY_CHALLENGE)
        ->push(['states' => array_reverse($states)])->push(implode("\r\n", $titles))
        ->push(syntheticEventJpeg(1920, 1080), 200, ['Content-Type' => 'image/jpeg']);

    $d = $this->discovery;
    $channels = $d->getChannels()->items;
    expect(array_keys($channels))->toBe(range(1, 32))
        ->and(array_count_values(array_column($channels, 'connection')))->toBe(['Connected' => 14, 'Unconnect' => 2, 'Empty' => 16])
        ->and($channels[7]->title)->toBe('Камера 7')
        ->and($channels[13]->connection)->toBe('Connected')
        ->and($channels[32]->title)->toBe('Камера 32')
        ->and($d->getChannelSnapshot(32)->status)->toBe(Status::SnapshotUnavailable);
    $snapshot = $d->getChannelSnapshot(13);
    expect([$snapshot->width, $snapshot->height, $snapshot->correction])->toBe([1920, 1080, null]);
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'snapshot.cgi?channel=13'));
    Http::assertSentCount(6);
})->group('cgi-archive');
