<?php

// Single-use loopback TLS peer. No request headers leave this process.
$context = stream_context_create(['ssl' => ['local_cert' => $argv[1], 'local_pk' => $argv[2]]]);
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
echo stream_socket_get_name($server, false) . PHP_EOL;
fflush(STDOUT);

$connection = stream_socket_accept($server, 5);
if (! $connection || ! @stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
    exit(0);
}
while (($line = fgets($connection)) !== false && trim($line) !== '') {
}
fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nOK");
fclose($connection);
