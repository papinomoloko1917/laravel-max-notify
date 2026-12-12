<?php

use App\Models\CameraEventImage;
use App\Models\CameraEventObservation;
use App\Services\CameraEvents\Images\CameraEventImageComposer;
use App\Services\CameraEvents\Images\CameraEventImageCropper;
use App\Services\CameraEvents\Images\CameraEventImageValidator;
use App\Services\CameraEvents\Images\ImagePolicy;
use Illuminate\Contracts\Console\Kernel;

require 'vendor/autoload.php';
require __DIR__ . '/synthetic-jpeg.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$scenario = $argv[1] ?? 'full-hd';
$examples = $argv[2] ?? null;
$caption = 'Получено 12.12.2026 10:00:00';
$composer = app(CameraEventImageComposer::class);
/** @return array{CameraEventImage, CameraEventObservation} */
function benchmarkOverview(int $width, int $height, string $jpeg): array
{
    $observation = new CameraEventObservation([
        'metadata' => ['box_overview_sha256' => hash('sha256', $jpeg)],
        'bounding_box' => ['system' => 'normalized', 'x' => .3, 'y' => .3, 'width' => .4, 'height' => .4],
    ]);
    $observation->id = 1;
    $observation->camera_event_id = 1;
    $image = new CameraEventImage(['kind' => 'overview', 'width' => $width, 'height' => $height, 'camera_event_observation_id' => 1]);
    $image->camera_event_id = 1;

    return [$image, $observation];
}

if ($scenario === 'examples') {
    foreach ([
        'overview-target.jpg' => ['overview', 'target'],
        'overview-crop.jpg' => ['overview', 'digital_crop'],
        'overview.jpg' => ['overview'],
        'target.jpg' => ['target'],
        'cgi.jpg' => ['fallback_snapshot'],
    ] as $file => $kinds) {
        $panels = [];
        $overview = syntheticEventJpeg(640, 360);
        foreach ($kinds as $kind) {
            [$width, $height, $bytes] = match ($kind) {
                'target' => [320, 220, syntheticEventJpeg(320, 220, 'target')],
                default => [640, 360, $overview],
            };
            if ($kind === 'digital_crop') {
                [$source, $observation] = benchmarkOverview(640, 360, $overview);
                $crop = app(CameraEventImageCropper::class)->crop($source, $observation, $overview);
                [$width, $height] = [imagesx($crop), imagesy($crop)];
                $bytes = $composer->encode($crop, 85, ImagePolicy::limit('max_input_bytes'));
            }
            $panels[] = ['kind' => $kind, 'width' => $width, 'height' => $height, 'bytes' => $bytes];
        }
        file_put_contents($examples . '/' . $file, $composer->compose($panels, $caption));
    }

    return;
}

[$width, $height, $target] = match ($scenario) {
    'full-hd' => [1920, 1080, false],
    '4-mp' => [2560, 1440, false],
    '4k' => [3840, 2160, false],
    '4k-target' => [3840, 2160, true],
    default => throw new InvalidArgumentException('Unknown benchmark scenario.'),
};
$overview = syntheticEventJpeg($width, $height);
$targetJpeg = $target ? syntheticEventJpeg(1280, 960, 'target') : null;
$validator = app(CameraEventImageValidator::class);
$cropper = app(CameraEventImageCropper::class);
[$image, $observation] = benchmarkOverview($width, $height, $overview);
$canvasMethod = new ReflectionMethod(CameraEventImageComposer::class, 'canvas');
$font = config('camera_event_images.font');

$measure = static function (callable $fn, array &$timings, string $key) {
    $start = hrtime(true);
    $output = $fn();
    $timings[$key][] = (hrtime(true) - $start) / 1e6;

    return $output;
};

$timings = [];
$sizes = [];
memory_reset_peak_usage();
for ($i = 0; $i < 7; $i++) {
    $start = hrtime(true);
    $measure(function () use ($validator, $overview, $targetJpeg): void {
        $validator->inspect($overview);
        if ($targetJpeg !== null) {
            $validator->inspect($targetJpeg);
        }
    }, $timings, 'header');
    $measure(function () use ($validator, $overview, $width, $height, $targetJpeg): void {
        $validator->decode($overview, $width, $height);
        if ($targetJpeg !== null) {
            $validator->decode($targetJpeg, 1280, 960);
        }
    }, $timings, 'decode');

    $panels = [['kind' => 'overview', 'width' => $width, 'height' => $height, 'bytes' => $overview]];
    if ($targetJpeg !== null) {
        $panels[] = ['kind' => 'target', 'width' => 1280, 'height' => 960, 'bytes' => $targetJpeg];
    } else {
        $crop = $measure(fn () => $cropper->crop($image, $observation, $overview), $timings, 'crop');
        if ($crop === null) {
            throw new RuntimeException('Benchmark input must produce a crop.');
        }
        $bytes = $measure(fn () => $composer->encode($crop, 85, ImagePolicy::limit('max_input_bytes')), $timings, 'crop_encode');
        $panels[] = ['kind' => 'digital_crop', 'width' => imagesx($crop), 'height' => imagesy($crop), 'bytes' => $bytes];
        unset($crop);
        $validator->validate($bytes);
    }

    $canvas = $measure(fn () => $canvasMethod->invoke($composer, $panels, $caption, $font, 1.0), $timings, 'composition');
    $output = $measure(fn () => $composer->encode($canvas, 85, ImagePolicy::limit('output_max_bytes')), $timings, 'encode');
    unset($canvas);
    $validator->validate($output, output: true);
    $timings['total'][] = (hrtime(true) - $start) / 1e6;
    $sizes[] = strlen($output);
}
foreach ($timings as &$samples) {
    sort($samples);
    $samples = ['median_ms' => round($samples[3], 2), 'max_ms' => round($samples[6], 2)];
}
unset($samples);
echo json_encode([
    'scenario' => $scenario, 'memory_limit' => ini_get('memory_limit'), 'php' => PHP_VERSION,
    'gd' => gd_info()['GD Version'],
    'timings' => $timings, 'output_bytes' => max($sizes),
    'php_peak_mib' => round(memory_get_peak_usage(true) / 1048576, 2),
    'rss_peak_mib' => round(getrusage()['ru_maxrss'] / 1024, 2),
], JSON_THROW_ON_ERROR) . PHP_EOL;
