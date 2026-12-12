<?php

use App\Models\CameraEventImage;
use App\Models\CameraEventObservation;
use App\Services\CameraEvents\Images\CameraEventImageComposer;
use App\Services\CameraEvents\Images\CameraEventImageCropper;
use App\Services\CameraEvents\Images\CameraEventImageValidator;
use Symfony\Component\Process\Process;

require_once __DIR__ . '/../Fixtures/synthetic-jpeg.php';

test('strict validation preserves the dimensions and digest and rejects corrupt data', function () {
    $validator = app(CameraEventImageValidator::class);
    $jpeg = syntheticEventJpeg(160, 120);
    expect($validator->validate($jpeg))->toMatchArray(['width' => 160, 'height' => 120, 'sha256' => hash('sha256', $jpeg)]);
    ob_start();
    imagepng(imagecreatetruecolor(5, 5));
    $png = ob_get_clean();
    $scan = strpos($jpeg, "\xFF\xDA");
    $broken = substr($jpeg, 0, $scan + 18) . "\xFF\xD9";

    foreach (['', 'not-an-image', $png, substr($jpeg, 0, -2), "\xFF\xD8\xFF\xD9", $broken] as $input) {
        expect(fn () => $validator->validate($input))->toThrow(UnexpectedValueException::class);
    }
    expect(fn () => $validator->validate($broken))->toThrow(UnexpectedValueException::class, 'jpeg_decode');
});

test('JPEG preflight enforces bytes, each dimension and total pixels', function (string $key, int $limit) {
    $jpeg = syntheticEventJpeg(160, 120);
    config(['camera_event_images.' . $key => $limit]);

    expect(fn () => app(CameraEventImageValidator::class)->validate($jpeg))->toThrow(UnexpectedValueException::class);
})->with([
    ['max_input_bytes', 20], ['max_width', 159], ['max_height', 119], ['max_pixels', 19199],
]);

test('a real 4K JPEG is rejected before decoding in an isolated 48 MiB process', function () {
    $file = tempnam(sys_get_temp_dir(), 'geometry-');
    try {
        file_put_contents($file, syntheticEventJpeg(3840, 2160));
        $script = <<<'PHP_CODE'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            try {
                $app->make(App\Services\CameraEvents\Images\CameraEventImageValidator::class)->validate(file_get_contents($argv[1]));
                exit(2);
            } catch (UnexpectedValueException $e) {
                echo $e->getMessage();
            }
            PHP_CODE;
        $result = (new Process([PHP_BINARY, '-d', 'memory_limit=48M', '-r', $script, $file], base_path()))->mustRun();
        expect($result->getOutput())->toBe('jpeg_memory_budget');
    } finally {
        unlink($file);
    }
});

test('crop clamps padded coordinates at an edge without losing object pixels', function (int $x, int $y, array $expected) {
    $cropper = app(CameraEventImageCropper::class);
    $box = ['system' => 'pixels', 'x' => $x, 'y' => $y, 'width' => 20, 'height' => 20, 'image_width' => 100, 'image_height' => 100];
    expect($cropper->bounds($box, 100, 100))->toBe($expected);
})->with([
    'center' => [40, 40, ['x' => 37, 'y' => 37, 'width' => 26, 'height' => 26]],
    'left' => [0, 40, ['x' => 0, 'y' => 37, 'width' => 23, 'height' => 26]],
    'right edge' => [80, 40, ['x' => 77, 'y' => 37, 'width' => 23, 'height' => 26]],
    'bottom right' => [80, 80, ['x' => 77, 'y' => 77, 'width' => 23, 'height' => 23]],
]);

test('the normalized crop reads the correct colored region and requires byte and observation binding', function () {
    $jpeg = syntheticEventJpeg(160, 120);
    $observation = new CameraEventObservation([
        'metadata' => ['box_overview_sha256' => hash('sha256', $jpeg)],
        'bounding_box' => ['system' => 'normalized', 'x' => .4, 'y' => .4, 'width' => .2, 'height' => .2],
    ]);
    $observation->id = 17;
    $observation->camera_event_id = 9;
    $overview = new CameraEventImage(['kind' => 'overview', 'width' => 160, 'height' => 120, 'camera_event_observation_id' => 17]);
    $overview->camera_event_id = 9;
    $cropper = app(CameraEventImageCropper::class);
    $crop = $cropper->crop($overview, $observation, $jpeg);
    expect($crop)->toBeInstanceOf(GdImage::class);
    $center = imagecolorsforindex($crop, imagecolorat($crop, 12, 12));
    expect($center['red'])->toBeGreaterThan(180)
        ->and($center['blue'])->toBeLessThan(80);

    $overview->kind = 'fallback_snapshot';
    expect($cropper->crop($overview, $observation, $jpeg))->toBeNull();
    $overview->kind = 'overview';
    $overview->camera_event_observation_id = 2;
    expect($cropper->crop($overview, $observation, $jpeg))->toBeNull();
    $overview->camera_event_observation_id = 17;
    expect($cropper->crop($overview, $observation, syntheticEventJpeg(160, 120, 'target')))->toBeNull();
    $other = ['x' => 10, 'y' => 10, 'width' => 20, 'height' => 20, 'image_width' => 95, 'image_height' => 100];
    expect($cropper->bounds(['system' => 'pixels'] + $other, 100, 100))->toBeNull()
        ->and($cropper->bounds(['system' => 'vendor'] + $other, 95, 100))->toBeNull()
        ->and($cropper->bounds(['system' => 'pixels', 'x' => 90] + $other, 95, 100))->toBeNull();
});

test('mixed-proportion images appear vertically with neutral margins and an encoded Cyrillic caption', function () {
    $overview = syntheticEventJpeg(300, 160);
    $target = syntheticEventJpeg(100, 240, 'target');
    $composer = app(CameraEventImageComposer::class);
    $panels = [
        ['kind' => 'overview', 'width' => 300, 'height' => 160, 'bytes' => $overview],
        ['kind' => 'target', 'width' => 100, 'height' => 240, 'bytes' => $target],
    ];

    $jpeg = $composer->compose($panels, str_repeat('Длинная подпись ', 40));
    $image = imagecreatefromstring($jpeg);
    expect($image)->toBeInstanceOf(GdImage::class)->and(imagesx($image))->toBe(320)->and(imagesy($image))->toBe(496);
    $top = imagecolorsforindex($image, imagecolorat($image, 40, 62));
    $lower = imagecolorsforindex($image, imagecolorat($image, 160, 300));
    $margin = imagecolorsforindex($image, imagecolorat($image, 40, 300));
    expect($top['blue'])->toBeGreaterThan(130)
        ->and($lower['red'])->toBeGreaterThan(180)
        ->and($margin['red'])->toBeLessThan(45);
    config(['camera_event_images.output_max_bytes' => 100]);
    expect(fn () => $composer->compose($panels, 'Текст'))->toThrow(RuntimeException::class, 'composite_output_limit');
});

test('Exif orientation makes a crop ineligible and the composition rotates the raster', function () {
    $jpeg = syntheticEventJpeg(160, 120);
    $exif = "Exif\0\0II\x2a\0\x08\0\0\0\x01\0\x12\x01\x03\0\x01\0\0\0\x06\0\0\0\0\0\0\0";
    $jpeg = substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);
    $info = app(CameraEventImageValidator::class)->validate($jpeg);
    $observation = new CameraEventObservation([
        'metadata' => ['box_overview_sha256' => $info['sha256']],
        'bounding_box' => ['system' => 'normalized', 'x' => .3, 'y' => .3, 'width' => .3, 'height' => .3],
    ]);
    $observation->id = 17;
    $observation->camera_event_id = 9;
    $image = new CameraEventImage($info + ['kind' => 'overview', 'camera_event_observation_id' => 17]);
    $image->camera_event_id = 9;

    expect(app(CameraEventImageCropper::class)->crop($image, $observation, $jpeg))->toBeNull();
    $composite = app(CameraEventImageComposer::class)->compose([[
        'kind' => 'overview', 'width' => 160, 'height' => 120, 'bytes' => $jpeg,
    ]], 'Получено');
    $raster = imagecreatefromstring($composite);
    expect(imagesy($raster))->toBe(224)->and($composite)->not->toContain("Exif\0\0");
});
