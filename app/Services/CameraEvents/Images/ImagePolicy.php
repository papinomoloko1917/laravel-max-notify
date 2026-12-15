<?php

namespace App\Services\CameraEvents\Images;

use InvalidArgumentException;
use UnexpectedValueException;

final class ImagePolicy
{
    public static function limit(string $key): int
    {
        $upperBound = match ($key) {
            'max_input_bytes', 'max_total_input_bytes' => 50 * 1024 * 1024,
            'output_max_bytes' => 50_000_000,
            'max_width', 'max_height' => 65535,
            'output_max_width', 'output_max_height' => 7680,
            'max_pixels' => 64_000_000,
            'memory_budget_bytes' => 512 * 1024 * 1024,
            'jpeg_quality' => 100,
            'retention_days', 'quarantine_retention_days' => 36500,
            default => throw new InvalidArgumentException('Unknown image setting.'),
        };
        $value = config('camera_event_images.' . $key);
        if (! is_int($value) || $value < 1 || $value > $upperBound) {
            throw new InvalidArgumentException("Invalid image setting: {$key}.");
        }

        return $value;
    }

    public static function padding(): float
    {
        $ratio = config('camera_event_images.crop_padding_ratio');
        if ((! is_float($ratio) && ! is_int($ratio)) || ! is_finite($ratio) || $ratio < 0 || $ratio > 1) {
            throw new InvalidArgumentException('Invalid crop padding.');
        }

        return (float) $ratio;
    }

    public static function checkMemory(int $pixels, int $bufferBytes = 0): void
    {
        $phpLimit = ini_parse_quantity((string) ini_get('memory_limit'));
        $budget = self::limit('memory_budget_bytes');
        if ($phpLimit > 0) {
            $budget = min($budget, $phpLimit);
        }

        // Include libjpeg/GD working buffers and headroom beyond the RGB raster.
        if (memory_get_usage(true) + $pixels * 12 + $bufferBytes + 16 * 1024 * 1024 > $budget) {
            throw new UnexpectedValueException('jpeg_memory_budget');
        }
    }
}
