<?php

use App\Services\CameraEvents\Images\CameraEventImageCropper;
use App\Services\CameraEvents\Images\CameraEventImageValidator;
use Tests\Fixtures\DahuaJpegNormalizer;
use Tests\TestCase;

uses(TestCase::class);

function syntheticIpcGap(): string
{
    static $fixture;
    if (isset($fixture)) {
        return $fixture;
    }

    $image = imagecreatetruecolor(2688, 1520);
    imagefilledrectangle($image, 10, 12, 780, 1300, 0x1166CC);
    ob_start();
    imagejpeg($image, null, 75);
    $bytes = ob_get_clean();

    // Retain GD's two quantization tables and scan, omit its optional comment.
    $tables = '';
    for ($p = 2; $p + 4 < strlen($bytes); $p += 2 + $length) {
        $length = unpack('n', $bytes, $p + 2)[1];
        if ($bytes[$p + 1] === "\xc0") {
            break;
        }
        if ($bytes[$p + 1] === "\xdb") {
            $tables .= substr($bytes, $p, 2 + $length);
        }
    }

    $fixture = hex2bin('ffd8ffe000104a46494600010200000100010000') . $tables
        . "\xff\xfe\x0f\xfe" . str_pad("Synthetic\xff\xd9\xff\xfe", 4092, "\0")
        . str_repeat("\0", 608) . "\xff\xfe\x00\xfe" . str_repeat('T', 252)
        . substr($bytes, $p);

    return $fixture;
}

test('experimental IPC repair changes only the comment length and is idempotent', function () {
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

test('experimental IPC repair refuses malformed controls', function (Closure $damage) {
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

test('experimental IPC repair respects existing image limits', function (string $key, int $value, string $reason) {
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
