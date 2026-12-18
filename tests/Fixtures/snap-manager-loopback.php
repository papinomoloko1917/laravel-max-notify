<?php

$server = stream_socket_server('tcp://127.0.0.2:0');
echo stream_socket_get_name($server, false) . PHP_EOL;
fflush(STDOUT);

$read = static function ($peer): string {
    $request = '';
    while (($line = fgets($peer)) !== false && trim($line) !== '') {
        $request .= $line;
    }

    return $request;
};
$part = static fn (string $mime, string $body): string => "--frame\r\nContent-Type: {$mime}\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body . "\r\n";
$mode = $argv[1] ?? '';
$sessions = $mode === 'reconnect' ? 2 : 1;
for ($i = 0; $i < $sessions; $i++) {
    $peer = stream_socket_accept($server, 5);
    if ($peer === false) {
        exit(2);
    }
    $read($peer);
    fwrite($peer, "HTTP/1.1 401 Unauthorized\r\nWWW-Authenticate: Digest realm=\"test\", nonce=\"snap\", qop=\"auth\"\r\nContent-Length: 9\r\nConnection: close\r\n\r\nchallenge");
    fclose($peer);
    $peer = stream_socket_accept($server, 5);
    if ($peer === false) {
        exit(3);
    }
    $request = $read($peer);
    if (! str_contains($request, 'Authorization: Digest ') || ! str_contains($request, 'action=attachFileProc&channel=1')) {
        exit(4);
    }
    fwrite($peer, "HTTP/1.1 200 OK\r\nContent-Type: multipart/x-mixed-replace; boundary=\"frame\"\r\nConnection: close\r\n\r\n");
    $heartbeat = $part('text/plain', 'Heartbeat');
    if ($mode === 'overflow') {
        fwrite($peer, str_repeat($heartbeat, 20) . "--frame--\r\n");
    } elseif ($mode === 'reconnect') {
        $metadata = implode("\r\n", [
            'Events[0].EventBaseInfo.Code=CrossLineDetection',
            'Events[0].EventBaseInfo.Action=Start',
            'Events[0].Object.Action=Appear',
            'Events[0].Channel=0',
            'Events[0].RuleID=0',
            'Events[0].CountInGroup=1',
            'Events[0].EventID=' . ($i + 1),
        ]);
        $parts = $heartbeat . $part('text/plain', $metadata) . $heartbeat . $part('image/jpeg', file_get_contents(__DIR__ . '/scene.jpg'));
        foreach (str_split($parts . "--frame--\r\n", 719) as $chunk) {
            fwrite($peer, $chunk);
        }
    } else {
        foreach (str_split($heartbeat . "--frame--\r\n", 11) as $chunk) {
            fwrite($peer, $chunk);
            usleep(1000);
        }
    }
    fclose($peer);
}
