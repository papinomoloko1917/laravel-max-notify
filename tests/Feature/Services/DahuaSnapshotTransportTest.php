<?php

use App\Services\DahuaClient;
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
        $request = fn () => app(DahuaClient::class)->snapshot('http://' . trim($address), 'fixture-user', 'fixture-password', 13);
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
]);
