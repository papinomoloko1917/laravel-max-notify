<?php

use App\Services\DahuaClient;
use App\Services\DahuaNetworkPolicy;
use App\Services\PinnedHttp;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

test('the real cURL sink handles the local synthetic snapshot response', function (string $mode, bool $success) {
    config(['camera_event_images.max_input_bytes' => 1024]);
    $peer = new Process([PHP_BINARY, base_path('tests/Fixtures/snapshot-loopback.php'), $mode]);
    $peer->setTimeout(8)->start();
    $address = '';
    try {
        expect($peer->waitUntil(function (string $type, string $output) use (&$address): bool {
            $address .= $output;

            return str_contains($address, "\n");
        }))->toBeTrue();
        $port = parse_url('http://' . trim($address), PHP_URL_PORT);
        $origin = "http://localhost:{$port}";
        // The socket stands in for an already-approved IP. Production policy
        // rejects loopback, including when a DNS name resolves to loopback.
        $this->mock(DahuaNetworkPolicy::class)->shouldReceive('check')->once()->with($origin)->andReturn('127.0.0.2');
        $request = fn () => app(DahuaClient::class)->snapshot($origin, 'fixture-user', 'fixture-password', 13);
        if ($success) {
            expect($request())->toBe(file_get_contents(base_path('tests/Fixtures/scene.jpg')));
        } elseif ($mode === 'chunked-limit') {
            expect($request)->toThrow(ConnectionException::class, 'snapshot_byte_limit');
        } else {
            expect($request)->toThrow(ConnectionException::class);
        }
    } finally {
        $peer->stop();
    }
})->with([
    ['digest', true], ['no-length', true], ['chunked-limit', false], ['truncated', false],
]);

test('false snapshot headers and corrupt JPEG bytes are rejected and temporary files are closed', function (string $body, string $length) {
    Http::preventStrayRequests();
    Http::fake(['http://camera.test/*' => Http::response($body, 200, ['Content-Type' => 'image/jpeg', 'Content-Length' => $length])]);
    $before = glob(sys_get_temp_dir() . '/php*');

    expect(fn () => app(DahuaClient::class)->snapshot('http://camera.test', 'fixture-user', 'fixture-password', 13))
        ->toThrow(UnexpectedValueException::class);

    expect(glob(sys_get_temp_dir() . '/php*'))->toBe($before);
})->with([
    'incorrect declared length' => fn () => [file_get_contents(base_path('tests/Fixtures/scene.jpg')), '100'],
    'excessive length' => fn () => [file_get_contents(base_path('tests/Fixtures/scene.jpg')), '999999999'],
    'bad JPEG' => ['not-jpeg', '8'],
    'two complete JPEGs' => function (): array {
        $jpeg = file_get_contents(base_path('tests/Fixtures/scene.jpg'));

        return [$jpeg . $jpeg, (string) (2 * strlen($jpeg))];
    },
]);

test('real cURL keeps the pinned peer, bypasses environment proxies and never follows a redirect with credentials', function () {
    $blocked = stream_socket_server('tcp://127.0.0.1:0');
    expect($blocked)->not->toBeFalse();
    $blockedUrl = 'http://' . stream_socket_get_name($blocked, false);
    $peer = new Process([PHP_BINARY, base_path('tests/Fixtures/snapshot-loopback.php'), 'redirect', $blockedUrl . '/blocked']);
    $variables = ['http_proxy', 'HTTP_PROXY', 'ALL_PROXY', 'NO_PROXY', 'no_proxy'];
    $previous = [];
    foreach ($variables as $name) {
        $previous[$name] = getenv($name);
        putenv($name . '=' . (strtolower($name) === 'no_proxy' ? '' : $blockedUrl));
    }

    $address = '';
    try {
        $peer->setTimeout(8)->start();
        expect($peer->waitUntil(function (string $type, string $output) use (&$address): bool {
            $address .= $output;

            return str_contains($address, "\n");
        }))->toBeTrue();

        $port = parse_url('http://' . trim($address), PHP_URL_PORT);
        $origin = "http://localhost:{$port}";
        $query = 'r=%2fA%2b+%20&part=&part=%25&sig=x/y?z';
        $response = PinnedHttp::request($origin, fn (): string => '127.0.0.2')
            ->timeout(3)
            ->withHeaders(['Authorization' => 'fixture-only-authorization'])
            ->post($origin . '/uploadImage?' . $query);

        expect($response->status())->toBe(307)
            ->and($peer->wait())->toBe(0)
            ->and($peer->getOutput())->toContain("POST /uploadImage?{$query} HTTP/1.1", 'Authorization: fixture-only-authorization')
            ->and(@stream_socket_accept($blocked, 0))->toBeFalse();
    } finally {
        $peer->stop();
        fclose($blocked);
        foreach ($previous as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }
});
