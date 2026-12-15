<?php

use App\Models\CameraEventSource;
use App\Services\CameraEvents\Images\CameraEventImageComposer;
use App\Services\CameraEvents\Images\CameraEventImageValidator;
use App\Services\CameraEvents\Images\DahuaJpegNormalizer;
use App\Services\DahuaCgi\SnapEvent;
use App\Services\DahuaCgi\SnapMultipart;
use Illuminate\Contracts\Console\Kernel;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/synthetic-dahua-jpeg.php';
require __DIR__ . '/synthetic-jpeg.php';

$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function measureCgi(string $name, int $count, Closure $work): void
{
    $start = hrtime(true);
    for ($i = 0; $i < $count; $i++) {
        $work();
    }

    printf("%-22s %6d %9.3f ms/op   %6d KiB peak RSS\n", $name, $count,
        (hrtime(true) - $start) / 1e6 / $count, getrusage()['ru_maxrss']);
}

function cgiBenchPart(string $type, string $body): string
{
    return "--frame\r\nContent-Type: {$type}\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body . "\r\n";
}

$normalizer = new DahuaJpegNormalizer;
$validator = new CameraEventImageValidator;
$composer = new CameraEventImageComposer($validator);
$original = syntheticIpcGap();
$target = syntheticEventJpeg(480, 576, 'fixture');
$fixed = $normalizer->normalize($original);
$source = new CameraEventSource([
    'source_channel' => 7, 'hardware_channel' => 6, 'hardware_rule_id' => 1,
    'event_code' => 'CrossLineDetection', 'action_policy' => 'object_appear', 'image_layout' => 'ranged',
    'rule_code' => 'fixture',
]);
$fields = [
    'EventBaseInfo.Code' => 'CrossLineDetection', 'EventBaseInfo.Action' => 'Start', 'Channel' => '6',
    'RuleID' => '1', 'EventID' => '1', 'CountInGroup' => '1', 'Object.Action' => 'Appear',
    'SceneImage.Offset' => '0', 'SceneImage.Length' => (string) strlen($original),
    'Object.Image.Offset' => (string) strlen($original), 'Object.Image.Length' => (string) strlen($target),
];
$payload = $original . $target;
$text = implode("\r\n", array_map(fn (string $key): string => "Events[0].{$key}={$fields[$key]}", array_keys($fields)));
$panels = [
    ['kind' => 'normalized_overview', 'bytes' => $fixed] + $validator->inspect($fixed),
    ['kind' => 'target', 'bytes' => $target] + $validator->inspect($target),
];
$mime = 'multipart/x-mixed-replace; boundary=frame';
$heartbeat = cgiBenchPart('text/plain', 'Heartbeat');
$series = new SnapMultipart($mime);
$seen = 0;
measureCgi('heartbeat', 50000, function () use ($series, $heartbeat, &$seen): void {
    $series->push($heartbeat, static function () use (&$seen): void {
        $seen++;
    });
});
$series->push("--frame--\r\n", static function () use (&$seen): void {
    $seen++;
});
if ($seen !== 50000) {
    throw new RuntimeException('Unexpected heartbeat count.');
}
measureCgi('structural parse', 100, fn () => $normalizer->layout($original));
measureCgi('strict decode', 30, fn () => $validator->validate($fixed));
measureCgi('single JPEG + repair', 30, fn () => $normalizer->verify($original, DahuaJpegNormalizer::COM_PADDING));
measureCgi('extract pair', 200, fn () => SnapEvent::normalize($source, $fields, $payload));
measureCgi('multipart event series', 100, function () use ($mime, $text, $payload, $source): void {
    $parser = new SnapMultipart($mime);
    $fields = [];
    $count = 0;
    $consume = function ($type, $body) use (&$fields, &$count, $source): void {
        if ($type === 'text/plain') {
            $fields = SnapEvent::metadata($body);
        } elseif (SnapEvent::normalize($source, $fields, $body) !== null) {
            $count++;
        }
    };
    foreach (str_split(cgiBenchPart('text/plain', $text) . cgiBenchPart('image/jpeg', $payload) . "--frame--\r\n", 4096) as $chunk) {
        $parser->push($chunk, $consume);
    }
    if ($count !== 1) {
        throw new RuntimeException('Unexpected event count.');
    }
});
measureCgi('compose', 20, fn () => $composer->compose($panels, 'CGI benchmark'));
