<?php

use App\Services\MaxClient;
use App\Services\MaxNetworkPolicy;
use App\Services\PinnedHttp;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

test('only the exact MAX Bot API receives the pinned ministry root', function () {
    config(['services.max.token' => 'fake-bot']);
    $bundle = resource_path('certificates/max-bot.pem');
    expect(openssl_x509_fingerprint(file_get_contents($bundle), 'sha256'))
        ->toBe('d26d2d0231b7c39f92cc738512ba54103519e4405d68b5bd703e9788ca8ecf31');

    Http::fake(function (Request $request, array $options) use ($bundle) {
        expect($options['allow_redirects'])->toBeFalse();
        if ($request->url() === MaxNetworkPolicy::BOT_ORIGIN . '/me') {
            expect($options['verify'])->toBe($bundle);

            return Http::response(['user_id' => 42, 'first_name' => 'Test', 'name' => null, 'is_bot' => true]);
        }

        expect($request->url())->toBe('https://iu.oneme.ru/uploadImage?sig=fake')
            ->and($options['verify'])->toBeTrue();

        return Http::response(['photos' => [['token' => 'media']]]);
    });

    $client = app(MaxClient::class);
    expect($client->inspectBot('candidate')['name'])->toBe('Test')
        ->and($client->uploadImage('https://iu.oneme.ru/uploadImage?sig=fake', 'fixture'))->toBe('media');
    Http::assertSentCount(2);
});

test('missing or altered MAX trust bundle fails before sending credentials', function (bool $altered) {
    $file = tempnam(sys_get_temp_dir(), 'max-ca-');
    try {
        if ($altered) {
            file_put_contents($file, str_repeat(file_get_contents(resource_path('certificates/max-bot.pem')), 2));
        }
        config(['services.max.bot_ca_bundle' => $altered ? $file : $file . '.missing']);
        Http::fake();
        expect(fn () => app(MaxClient::class)->inspectBot('fixture-token'))
            ->toThrow(UnexpectedValueException::class, 'max_bot_ca_unavailable');
        Http::assertNothingSent();
    } finally {
        unlink($file);
    }
})->with([false, true]);

test('pinned real cURL verifies both the issuer and the original hostname', function (string $host, bool $trusted, bool $valid) {
    $cert = tempnam(sys_get_temp_dir(), 'tls-cert-');
    $key = tempnam(sys_get_temp_dir(), 'tls-key-');
    $peer = new Process([PHP_BINARY, base_path('tests/Fixtures/tls-loopback.php'), $cert, $key]);
    try {
        (new Process(['openssl', 'req', '-new', '-x509', '-newkey', 'rsa:2048', '-nodes',
            '-keyout', $key, '-out', $cert, '-days', '1', '-subj', '/CN=listener.test',
            '-addext', 'subjectAltName=DNS:listener.test']))->mustRun();
        $peer->setTimeout(8)->start();
        $address = '';
        expect($peer->waitUntil(function (string $type, string $output) use (&$address): bool {
            $address .= $output;

            return str_contains($address, "\n");
        }))->toBeTrue();
        $port = parse_url('https://' . trim($address), PHP_URL_PORT);
        $origin = "https://{$host}:{$port}";
        $send = fn () => PinnedHttp::request($origin, fn () => '127.0.0.1')
            ->withOptions(['verify' => $trusted ? $cert : MaxNetworkPolicy::tlsVerification(MaxNetworkPolicy::BOT_ORIGIN)])
            ->timeout(3)->get($origin . '/me');
        if ($valid) {
            expect($send()->body())->toBe('OK');
        } else {
            expect($send)->toThrow(ConnectionException::class, 'outbound_tls_verification_failed');
        }
    } finally {
        $peer->stop();
        unlink($cert);
        unlink($key);
    }
})->with([
    'trusted' => ['listener.test', true, true],
    'wrong hostname' => ['other.test', true, false],
    'untrusted issuer' => ['listener.test', false, false],
]);

test('pinned curl distinguishes a timeout before TLS from one after reading a POST', function (bool $before) {
    $peer = new Process([PHP_BINARY, '-r', <<<'PEER'
        $socket=stream_socket_server('tcp://127.0.0.1:0');
        echo stream_socket_get_name($socket,false)."\n";
        $client=stream_socket_accept($socket,5);
        if($argv[1]==='post'){
            while(($line=fgets($client))!==false && trim($line)!==''){}
            if(fread($client,2)==='{}') echo "received\n";
        }
        sleep(3);
        PEER, $before ? 'tls' : 'post']);
    try {
        $peer->start();
        $address = '';
        expect($peer->waitUntil(function ($type, $chunk) use (&$address) {
            $address .= $chunk;

            return str_contains($address, "\n");
        }))->toBeTrue();
        $origin = ($before ? 'https' : 'http') . '://listener.test:' . parse_url('http://' . trim($address), PHP_URL_PORT);
        $send = fn () => PinnedHttp::request($origin, fn () => '127.0.0.1')->timeout(1)->withBody('{}', 'application/json')->post($origin . '/messages');
        expect($send)->toThrow(ConnectionException::class, $before ? 'outbound_before_send' : 'outbound_connection_failed');
        if (! $before) {
            expect($peer->getOutput())->toContain('received');
        }
    } finally {
        $peer->stop();
    }
})->with([true, false]);
