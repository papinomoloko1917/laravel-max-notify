<?php

// Deterministic local HTTP peer for the real cURL transport tests.
$server = stream_socket_server('tcp://127.0.0.2:0');
echo stream_socket_get_name($server, false) . PHP_EOL;
fflush(STDOUT);

$mode = $argv[1];
$jpeg = file_get_contents(__DIR__ . '/scene.jpg');
if ($mode === 'digest') {
    $connection = stream_socket_accept($server, 5);
    while (($line = fgets($connection)) !== false && trim($line) !== '') {
    }
    fwrite($connection, "HTTP/1.1 401 Unauthorized\r\nWWW-Authenticate: Digest realm=\"test\", nonce=\"local-test\", qop=\"auth\"\r\nContent-Length: 9\r\nConnection: close\r\n\r\nchallenge");
    fclose($connection);
}

$connection = stream_socket_accept($server, 5);
if ($connection === false) {
    exit(2);
}
$headers = '';
while (($line = fgets($connection)) !== false && trim($line) !== '') {
    $headers .= $line;
}
if ($mode === 'redirect') {
    echo $headers;
    fwrite($connection, "HTTP/1.1 307 Temporary Redirect\r\nLocation: {$argv[2]}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
    fclose($connection);

    exit(0);
}
if ($mode === 'digest' && ! str_contains($headers, 'Authorization: Digest ')) {
    fwrite($connection, "HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\n\r\n");
    exit(3);
}
if ($mode === 'chunked-limit') {
    fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: image/jpeg\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n");
    $chunk = str_repeat('x', 2048);
    for ($i = 0; $i < 32; $i++) {
        if (@fwrite($connection, "800\r\n{$chunk}\r\n") === false) {
            break;
        }
        usleep(1000);
    }
    @fwrite($connection, "0\r\n\r\n");
} elseif ($mode === 'truncated') {
    $size = strlen($jpeg);
    fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: image/jpeg\r\nContent-Length: {$size}\r\nConnection: close\r\n\r\n" . substr($jpeg, 0, 60));
} else {
    fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: image/jpeg\r\nConnection: close\r\n\r\n" . $jpeg);
}
fclose($connection);
