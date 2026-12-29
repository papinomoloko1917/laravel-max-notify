<?php

// Use on an isolated network with a synthetic password. No real device configuration.
if (PHP_SAPI !== 'cli-server' || ! getenv('DEMO_PASSWORD')) {
    http_response_code(404);
    exit;
}
$ipc = getenv('DEMO_TYPE') === 'ipc';
$nonce = 'demo-nonce';
preg_match_all('/(\w+)=(?:"([^"]+)"|([^, ]+))/', $_SERVER['PHP_AUTH_DIGEST'] ?? '', $matches, PREG_SET_ORDER);
$digest = [];
foreach ($matches as $pair) {
    $digest[$pair[1]] = $pair[2] ?: $pair[3];
}
$secret = md5('demo:fixture:' . getenv('DEMO_PASSWORD'));
$target = md5($_SERVER['REQUEST_METHOD'] . ':' . $_SERVER['REQUEST_URI']);
$expected = md5(implode(':', [$secret, $nonce, $digest['nc'] ?? '', $digest['cnonce'] ?? '', 'auth', $target]));
if (! hash_equals($expected, $digest['response'] ?? '')) {
    header('WWW-Authenticate: Digest realm="fixture", qop="auth", nonce="demo-nonce"');
    http_response_code(401);
    exit;
}
$fixture = require __DIR__ . ($ipc ? '/dahua-discovery-ipc.php' : '/dahua-discovery.php');
$names = ['Главный вход', 'Шлагбаум', 'Сад', 'Холл', 'Парковка', 'Детская площадка', 'Погрузка', 'Велопарковка', 'Лестница', 'Задний вход', 'Подземный гараж', 'Крыша', 'Спортзал', 'Почтовые ящики', 'Коридор', 'Ворота'];
$states = $titles = [];
foreach (range(0, 31) as $i) {
    $states[] = ['channel' => $i, 'connectionState' => $i >= 16 ? 'Empty' : (in_array($i, [8, 15], true) ? 'Unconnect' : 'Connected')];
    $titles[] = "table.ChannelTitle[$i].Name=" . ($names[$i] ?? 'Камера ' . ($i + 1));
}
header('Content-Type: text/plain');
$uri = $_SERVER['REQUEST_URI'];
if (str_starts_with($uri, '/cgi-bin/snapshot.cgi?channel=')) {
    $index = (int) $_GET['channel'] - 1;
    if ($index < 0 || $index > 15 || ($ipc && $index !== 0)) {
        http_response_code(404);
        exit;
    }
    $sheet = imagecreatefromjpeg(__DIR__ . '/dahua-synthetic-grid.jpg');
    $tile = imagecrop($sheet, ['x' => ($index % 4) * 418 + 4, 'y' => intdiv($index, 4) * 235 + 5, 'width' => 410, 'height' => 225]);
    header('Content-Type: image/jpeg');
    imagejpeg($tile, null, 92);
    exit;
}
echo match ($uri) {
    '/cgi-bin/magicBox.cgi?action=getDeviceType' => $fixture['model'],
    '/cgi-bin/magicBox.cgi?action=getDeviceClass' => $fixture['class'],
    '/cgi-bin/magicBox.cgi?action=getSoftwareVersion' => $fixture['firmware'],
    '/cgi-bin/IntervideoManager.cgi?action=getVersion&Name=CGI' => $fixture['cgi'],
    '/cgi-bin/devVideoInput.cgi?action=getCollect' => $fixture['inputs'],
    '/cgi-bin/magicBox.cgi?action=getProductDefinition&name=MaxRemoteInputChannels' => $fixture['maximum'],
    '/cgi-bin/api/LogicDeviceManager/getCameraState' => json_encode(['states' => $states]),
    '/cgi-bin/configManager.cgi?action=getConfig&name=ChannelTitle' => implode("\r\n", $titles),
    default => '',
};
