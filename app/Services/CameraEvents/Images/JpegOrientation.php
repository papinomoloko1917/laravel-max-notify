<?php

namespace App\Services\CameraEvents\Images;

use GdImage;
use RuntimeException;

final class JpegOrientation
{
    /** Return the EXIF orientation, 1 for an untagged raster, or null for ambiguous metadata. */
    public static function read(string $jpeg): ?int
    {
        $segments = substr_count($jpeg, "Exif\0\0");
        if ($segments !== 1) {
            return $segments === 0 ? 1 : null;
        }

        $markers = [];
        @getimagesizefromstring($jpeg, $markers);
        $app1 = $markers['APP1'] ?? '';
        if (! str_starts_with($app1, "Exif\0\0")) {
            return null;
        }

        $tiff = substr($app1, 6);
        $length = strlen($tiff);
        $endian = substr($tiff, 0, 2);
        if ($length < 8 || ! in_array($endian, ['II', 'MM'], true)) {
            return null;
        }

        $short = fn (int $offset): int => (int) (unpack($endian === 'II' ? 'v' : 'n', $tiff, $offset)[1] ?? 0);
        $long = fn (int $offset): int => (int) (unpack($endian === 'II' ? 'V' : 'N', $tiff, $offset)[1] ?? 0);
        $directory = $long(4);
        if ($short(2) !== 42 || $directory < 8 || $directory > $length - 2) {
            return null;
        }

        $entries = $short($directory);
        if ($entries > intdiv($length - $directory - 2, 12)) {
            return null;
        }

        $orientation = null;
        for ($entry = $directory + 2, $end = $entry + $entries * 12; $entry < $end; $entry += 12) {
            if ($short($entry) !== 0x0112) {
                continue;
            }

            $value = $short($entry + 8);
            if ($orientation !== null || $short($entry + 2) !== 3 || $long($entry + 4) !== 1 || $value < 1 || $value > 8) {
                return null;
            }
            $orientation = $value;
        }

        return $orientation ?? 1;
    }

    public static function upright(GdImage $frame, int $orientation): GdImage
    {
        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($frame, IMG_FLIP_HORIZONTAL);
        }
        if ($orientation === 4) {
            imageflip($frame, IMG_FLIP_VERTICAL);
        }
        $rotation = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => -90,
            default => 0,
        };

        if ($rotation === 0) {
            return $frame;
        }

        return imagerotate($frame, $rotation, 0) ?: throw new RuntimeException('image_orientation_transform');
    }
}
