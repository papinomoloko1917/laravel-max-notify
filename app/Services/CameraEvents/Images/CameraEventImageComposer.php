<?php

namespace App\Services\CameraEvents\Images;

use App\Models\CameraEventImage;
use GdImage;
use RuntimeException;
use UnexpectedValueException;

/** @phpstan-type JpegPanel array{kind: string, width: int, height: int, bytes: string} */
final readonly class CameraEventImageComposer
{
    public function __construct(private CameraEventImageValidator $validator) {}

    /** @param non-empty-list<JpegPanel> $panels */
    public function compose(array $panels, string $caption): string
    {
        $font = config('camera_event_images.font');
        if (! is_string($font) || ! is_readable($font)) {
            throw new RuntimeException('image_label_font');
        }
        $quality = ImagePolicy::limit('jpeg_quality');
        foreach ([1.0, 0.8, 0.65] as $attempt => $scale) {
            $canvas = $this->canvas($panels, $caption, $font, $scale);
            $result = $this->encode($canvas, max(1, $quality - $attempt * 12), ImagePolicy::limit('output_max_bytes'));
            unset($canvas);
            if ($result !== null) {
                $this->validator->validate($result, output: true);

                return $result;
            }
        }

        throw new RuntimeException('composite_output_limit');
    }

    /** @param non-empty-list<JpegPanel> $panels */
    private function canvas(array $panels, string $caption, string $font, float $scale): GdImage
    {
        foreach ($panels as &$panel) {
            $orientation = JpegOrientation::read($panel['bytes']);
            if ($orientation === null) {
                throw new UnexpectedValueException('image_orientation_unconfirmed');
            }
            $panel['orientation'] = $orientation;
            $panel['encoded_width'] = $panel['width'];
            $panel['encoded_height'] = $panel['height'];
            if ($orientation >= 5) {
                [$panel['width'], $panel['height']] = [$panel['height'], $panel['width']];
            }
        }
        unset($panel);

        $width = min((int) floor(ImagePolicy::limit('output_max_width') * $scale), max(320, max(array_column($panels, 'width'))));
        $limitHeight = (int) floor(ImagePolicy::limit('output_max_height') * $scale);
        $labelHeight = 32;
        $textHeight = $labelHeight * (count($panels) + 1);
        if ($width < 64 || $limitHeight <= $textHeight + count($panels)) {
            throw new RuntimeException('composite_canvas_limit');
        }

        $ratios = array_map(fn (array $panel): float => min(1.0, $width / $panel['width']), $panels);
        $naturalHeight = 0.0;
        foreach ($panels as $i => $panel) {
            $naturalHeight += $panel['height'] * $ratios[$i];
        }
        $verticalScale = min(1.0, ($limitHeight - $textHeight) / $naturalHeight);
        $heights = [];
        foreach ($panels as $i => $panel) {
            $heights[] = max(1, (int) floor($panel['height'] * $ratios[$i] * $verticalScale));
        }

        $height = array_sum($heights) + $textHeight;
        $pixels = $width * $height;
        ImagePolicy::checkMemory($pixels);
        $canvas = imagecreatetruecolor($width, $height);
        if ($canvas === false) {
            throw new RuntimeException('composite_canvas');
        }

        $background = imagecolorallocate($canvas, 27, 30, 34);
        $foreground = imagecolorallocate($canvas, 244, 246, 248);
        if ($background === false || $foreground === false) {
            throw new RuntimeException('composite_color');
        }
        imagefill($canvas, 0, 0, $background);

        $y = 0;
        foreach ($panels as $i => $panel) {
            $rotationPixels = in_array($panel['orientation'], [3, 5, 6, 7, 8], true) ? $panel['width'] * $panel['height'] : 0;
            $frame = $this->validator->decode($panel['bytes'], $panel['encoded_width'], $panel['encoded_height'], $pixels + $rotationPixels);
            $frame = JpegOrientation::upright($frame, $panel['orientation']);
            $panelWidth = max(1, (int) floor($panel['width'] * $ratios[$i] * $verticalScale));
            $this->label($canvas, CameraEventImage::LABELS[$panel['kind']], $font, $width, $y, $foreground);
            $y += $labelHeight;
            imagecopyresampled($canvas, $frame, intdiv($width - $panelWidth, 2), $y, 0, 0, $panelWidth, $heights[$i], $panel['width'], $panel['height']);
            unset($frame);
            $y += $heights[$i];
        }

        $this->label($canvas, $caption, $font, $width, $y, $foreground);

        return $canvas;
    }

    private function label(GdImage $canvas, string $text, string $font, int $width, int $y, int $color): void
    {
        $text = mb_strimwidth(preg_replace('/\s+/u', ' ', $text) ?? '', 0, 120, '…');
        while ($text !== '') {
            $box = @imagettfbbox(12, 0, $font, $text);
            if ($box === false) {
                throw new RuntimeException('image_label_measure');
            }
            if ($width - 24 >= $box[2] - $box[0]) {
                if (@imagettftext($canvas, 12, 0, 12, $y + 22, $color, $font, $text) === false) {
                    throw new RuntimeException('image_label_render');
                }

                return;
            }

            $text = mb_strlen($text) > 2 ? mb_substr($text, 0, -2) . '…' : '';
        }
    }

    public function encode(GdImage $image, int $quality, int $limit): ?string
    {
        $file = tmpfile();
        if ($file === false) {
            throw new RuntimeException('image_encoding_temporary_file');
        }

        try {
            ImagePolicy::checkMemory(imagesx($image) * imagesy($image), $limit);
            if (! @imagejpeg($image, $file, $quality) || ! rewind($file)) {
                throw new RuntimeException('image_encoding');
            }
            $jpeg = stream_get_contents($file, $limit + 1);
            if ($jpeg === false || $jpeg === '') {
                throw new RuntimeException('image_encoding');
            }

            return strlen($jpeg) <= $limit ? $jpeg : null;
        } finally {
            fclose($file);
        }
    }
}
