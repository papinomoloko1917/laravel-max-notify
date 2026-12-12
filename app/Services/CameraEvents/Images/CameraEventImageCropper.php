<?php

namespace App\Services\CameraEvents\Images;

use App\Models\CameraEventImage;
use App\Models\CameraEventObservation;
use GdImage;

final readonly class CameraEventImageCropper
{
    public function __construct(private CameraEventImageValidator $validator) {}

    public function crop(CameraEventImage $overview, CameraEventObservation $observation, string $jpeg): ?GdImage
    {
        if ($overview->kind !== 'overview' || $overview->camera_event_id !== $observation->camera_event_id
            || $overview->camera_event_observation_id !== $observation->id
            || ($observation->metadata['box_overview_sha256'] ?? null) !== hash('sha256', $jpeg)
            || JpegOrientation::read($jpeg) !== 1) {
            return null;
        }

        $bounds = $this->bounds($observation->bounding_box ?? [], $overview->width, $overview->height);
        if ($bounds === null) {
            return null;
        }

        $source = $this->validator->decode($jpeg, $overview->width, $overview->height, $bounds['width'] * $bounds['height']);
        $crop = imagecrop($source, $bounds);

        return $crop === false ? null : $crop;
    }

    /**
     * @param  array<string, mixed>  $box
     * @return array{x: int, y: int, width: int, height: int}|null
     */
    public function bounds(array $box, int $width, int $height): ?array
    {
        $system = $box['system'] ?? null;
        if (! in_array($system, ['pixels', 'normalized'], true)
            || (isset($box['image_width']) && $box['image_width'] !== $width)
            || (isset($box['image_height']) && $box['image_height'] !== $height)
            || ($system === 'pixels' && ! isset($box['image_width'], $box['image_height']))) {
            return null;
        }

        $coordinates = [];
        foreach (['x', 'y', 'width', 'height'] as $name) {
            $value = $box[$name] ?? null;
            if ((! is_int($value) && ! is_float($value)) || ! is_finite($value) || $value < 0
                || ($system === 'pixels' && ! is_int($value))) {
                return null;
            }
            $coordinates[] = $value;
        }

        [$left, $top, $objectWidth, $objectHeight] = $coordinates;
        if ($system === 'normalized') {
            $left *= $width;
            $objectWidth *= $width;
            $top *= $height;
            $objectHeight *= $height;
        }

        if ($objectWidth < 8 || $objectHeight < 8 || $left + $objectWidth > $width + 1e-8
            || $top + $objectHeight > $height + 1e-8) {
            return null;
        }

        $padding = ImagePolicy::padding();
        $x = max(0, (int) floor($left - $objectWidth * $padding));
        $y = max(0, (int) floor($top - $objectHeight * $padding));
        $right = min($width, (int) ceil($left + $objectWidth * (1 + $padding)));
        $bottom = min($height, (int) ceil($top + $objectHeight * (1 + $padding)));

        return ['x' => $x, 'y' => $y, 'width' => $right - $x, 'height' => $bottom - $y];
    }
}
