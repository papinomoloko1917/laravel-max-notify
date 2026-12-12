<?php

namespace App\Services\CameraEvents\Images;

use GdImage;
use RuntimeException;
use UnexpectedValueException;

final class CameraEventImageValidator
{
    /** @return array{width: int, height: int, size_bytes: int, sha256: string} */
    public function inspect(string $bytes, bool $output = false): array
    {
        $length = strlen($bytes);
        if ($length === 0 || $length > ImagePolicy::limit($output ? 'output_max_bytes' : 'max_input_bytes')) {
            throw new UnexpectedValueException('jpeg_byte_limit');
        }
        if (! str_starts_with($bytes, "\xFF\xD8\xFF") || ! str_ends_with($bytes, "\xFF\xD9")) {
            throw new UnexpectedValueException('jpeg_signature');
        }

        $header = @getimagesizefromstring($bytes);
        if ($header === false || $header[2] !== IMAGETYPE_JPEG) {
            throw new UnexpectedValueException('jpeg_header');
        }

        [$width, $height] = $header;
        $maxWidth = ImagePolicy::limit($output ? 'output_max_width' : 'max_width');
        $maxHeight = ImagePolicy::limit($output ? 'output_max_height' : 'max_height');
        if ($width < 1 || $height < 1 || $width > $maxWidth || $height > $maxHeight
            || $width * $height > ImagePolicy::limit('max_pixels')) {
            throw new UnexpectedValueException('jpeg_dimensions');
        }

        return ['width' => $width, 'height' => $height, 'size_bytes' => $length, 'sha256' => hash('sha256', $bytes)];
    }

    /** @return array{width: int, height: int, size_bytes: int, sha256: string} */
    public function validate(string $bytes, bool $output = false): array
    {
        $info = $this->inspect($bytes, $output);
        $this->decode($bytes, $info['width'], $info['height']);

        return $info;
    }

    public function decode(string $bytes, int $width, int $height, int $otherPixels = 0): GdImage
    {
        // Source decoding needs libjpeg working space. The other raster only
        // needs its truecolor pixels and is already included if allocated by PHP.
        ImagePolicy::checkMemory($width * $height, strlen($bytes) + $otherPixels * 4);
        $file = tmpfile();
        if ($file === false) {
            throw new RuntimeException('jpeg_temporary_file');
        }

        $warned = false;
        $previous = ini_set('gd.jpeg_ignore_warning', '0');
        set_error_handler(static function () use (&$warned): bool {
            $warned = true;

            return true;
        }, E_WARNING);

        try {
            if (fwrite($file, $bytes) !== strlen($bytes) || ! fflush($file)) {
                throw new RuntimeException('jpeg_temporary_write');
            }
            // imagecreatefromstring silently accepts some damaged JPEGs.
            $path = stream_get_meta_data($file)['uri'] ?? null;
            if (! is_string($path)) {
                throw new RuntimeException('jpeg_temporary_path');
            }
            $image = imagecreatefromjpeg($path);
        } finally {
            restore_error_handler();
            fclose($file);
            if ($previous !== false) {
                ini_set('gd.jpeg_ignore_warning', $previous);
            }
        }

        if ($warned || $image === false || imagesx($image) !== $width || imagesy($image) !== $height) {
            throw new UnexpectedValueException('jpeg_decode');
        }

        return $image;
    }
}
