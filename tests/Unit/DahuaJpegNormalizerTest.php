<?php

use App\Services\CameraEvents\Images\CameraEventImageCropper;
use App\Services\CameraEvents\Images\CameraEventImageValidator;
use App\Services\CameraEvents\Images\DahuaJpegNormalizer;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

require_once __DIR__ . '/../Fixtures/synthetic-dahua-jpeg.php';

test('Dahua COM correction changes only the comment length and is idempotent', function () {
    $normalizer = new DahuaJpegNormalizer;
    $original = syntheticIpcGap();
    $hash = hash('sha256', $original);
    $validator = new CameraEventImageValidator;
    expect(fn () => $validator->validate($original))->toThrow(UnexpectedValueException::class, 'jpeg_decode');
    $fixed = $normalizer->normalize($original);
    expect(hash('sha256', $original))->toBe($hash)
        ->and($fixed === substr_replace($original, pack('n', 4702), 160, 2))->toBeTrue()
        ->and($validator->validate($fixed)['width'])->toBe(2688)
        ->and($normalizer->normalize($fixed) === $fixed)->toBeTrue();
});

test('ordinary JPEG passes through, and concatenation is rejected', function () {
    $normalizer = new DahuaJpegNormalizer;
    $jpeg = file_get_contents(__DIR__ . '/../Fixtures/scene.jpg');
    expect($normalizer->normalize($jpeg) === $jpeg)->toBeTrue()
        ->and(fn () => $normalizer->normalize($jpeg . $jpeg))->toThrow(UnexpectedValueException::class);
});

test('Dahua COM correction refuses malformed controls', function (Closure $damage) {
    $bytes = $damage(syntheticIpcGap());
    expect(fn () => (new DahuaJpegNormalizer)->normalize($bytes))->toThrow(UnexpectedValueException::class);
})->with([
    'short gap' => [fn (string $x) => substr_replace($x, '', 4300, 1)],
    'long gap' => [fn (string $x) => substr_replace($x, "\0", 4300, 0)],
    'nonzero payload' => [fn (string $x) => substr_replace($x, 'X', 4400, 1)],
    'different comment padding' => [fn (string $x) => substr_replace($x, 'X', 3200, 1)],
    'unrecognized header' => [fn (string $x) => substr_replace($x, 'X', 6, 1)],
    'wrong COM length' => [fn (string $x) => substr_replace($x, "\x0f\xfd", 160, 2)],
    'invalid second segment' => [fn (string $x) => substr_replace($x, "\0\1", 4864, 2)],
    'unknown frame header' => [fn (string $x) => substr_replace($x, "\xc2", 5119, 1)],
    'invalid entropy marker' => [fn (string $x) => substr_replace($x, "\xff\xce", 6000, 2)],
    'truncated image' => [fn (string $x) => substr($x, 0, -40)],
    'premature EOI' => [fn (string $x) => substr($x, 0, 6000) . "\xff\xd9"],
    'two IPC frames' => [fn (string $x) => $x . $x],
]);

test('Dahua COM correction respects existing image limits', function (string $key, int $value, string $reason) {
    config(['camera_event_images.' . $key => $value]);
    expect(fn () => (new DahuaJpegNormalizer)->normalize(syntheticIpcGap()))
        ->toThrow(UnexpectedValueException::class, $reason);
})->with([
    ['max_input_bytes', 1024, 'jpeg_byte_limit'],
    ['max_pixels', 1000000, 'jpeg_dimensions'],
    ['memory_budget_bytes', 16777216, 'jpeg_memory_budget'],
]);

test('hardware coordinates cannot enter phase 4 without a verified mapping', function () {
    $cropper = new CameraEventImageCropper(new CameraEventImageValidator);
    expect($cropper->bounds(['system' => 'unknown', 'x' => 12, 'y' => 12, 'width' => 60, 'height' => 80], 2688, 1520))->toBeNull();
});

test('marker traversal skips opaque APP and COM bytes and tracks stuffed bytes and restarts in a scan', function () {
    // Structural input only. This intentionally lacks the tables needed for decoding.
    $stream = "\xff\xd8\xff\xef\x00\x04\xff\xd9\xff\xfe\x00\x04\xff\xfe"
        . "\xff\xda\x00\x08\x01\x01\x00\x00\x3f\x00\x12\xff\x00\xfe\xff\xd0\x34\xff\xd9";
    $layout = (new DahuaJpegNormalizer)->layout($stream);
    expect(array_column($layout['segments'], 1))->toBe(['SOI', 'APP15', 'COM', 'SOS', 'SCAN', 'EOI'])
        ->and($layout['stuffed'])->toBe(1)
        ->and($layout['restarts'])->toBe(1);
});

test('trusted profile is opt-in and compliant input does not produce a derivative', function () {
    $normalizer = new DahuaJpegNormalizer;
    $original = syntheticIpcGap();
    expect(fn () => $normalizer->verify($original, null))->toThrow(UnexpectedValueException::class, 'jpeg_compatibility_disabled')
        ->and(fn () => $normalizer->verify($original, 'unknown'))->toThrow(UnexpectedValueException::class, 'jpeg_compatibility_profile');
    $result = $normalizer->verify($original, DahuaJpegNormalizer::COM_PADDING);
    expect($result->original)->toBe($original)
        ->and($result->correctionProfile)->toBe(DahuaJpegNormalizer::COM_PADDING)
        ->and($result->info['sha256'])->not->toBe(hash('sha256', $original))
        ->and($normalizer->verify($result->bytes, DahuaJpegNormalizer::COM_PADDING)->correctionProfile)->toBeNull();
});

test('COM correction preserves the full decoded raster', function () {
    $decode = static function (string $jpeg): string {
        $script = <<<'PHP_CODE'
            $image = imagecreatefromstring(stream_get_contents(STDIN));
            if ($image === false || ! imagepng($image)) {
                exit(1);
            }
            PHP_CODE;
        // The isolated forensic decoder accepts the known header warning.
        $process = new Process([PHP_BINARY, '-d', 'gd.jpeg_ignore_warning=1', '-r', $script]);
        $process->setInput($jpeg)->mustRun();

        return hash('sha256', $process->getOutput());
    };
    $original = syntheticIpcGap();
    $derived = (new DahuaJpegNormalizer)->verify($original, DahuaJpegNormalizer::COM_PADDING);
    expect($decode($derived->bytes))->toBe($decode($original));
});
