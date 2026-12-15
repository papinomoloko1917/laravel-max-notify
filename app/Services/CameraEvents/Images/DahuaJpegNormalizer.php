<?php

namespace App\Services\CameraEvents\Images;

use UnexpectedValueException;

/** Structural JPEG inspection and correction of the verified Dahua COM layout. */
final class DahuaJpegNormalizer
{
    public const string COM_PADDING = 'dahua_com_padding_v1';

    public function verify(string $original, ?string $profile, bool $requireStructure = true): VerifiedDahuaJpeg
    {
        $validator = new CameraEventImageValidator;
        $bytes = match ($profile) {
            self::COM_PADDING => $this->normalize($original),
            null => $original,
            default => throw new UnexpectedValueException('jpeg_compatibility_profile'),
        };

        if ($profile !== null) {
            $info = $validator->inspect($bytes);
        } else {
            // Validate resource limits before walking the compressed stream.
            $validator->inspect($bytes);
            if ($requireStructure && $this->layout($bytes)['gap']) {
                throw new UnexpectedValueException('jpeg_compatibility_disabled');
            }
            $info = $validator->validate($bytes);
        }

        return new VerifiedDahuaJpeg($original, $bytes, $info, $bytes === $original ? null : $profile);
    }

    // SOF0, four standard Huffman tables and the SOS header. No picture content.
    private const FRAME_HEADER_SHA256 = '85326f22ab5d5c8e58397ff6bd60f41459fbd0407b83965e84da053f37051414';

    public function normalize(string $original): string
    {
        $validator = new CameraEventImageValidator;
        $info = $validator->inspect($original);
        ImagePolicy::checkMemory($info['width'] * $info['height'], 2 * strlen($original));

        $layout = $this->layout($original);
        $candidate = $original;
        if ($layout['gap']) {
            // The first COM starts at 158. Its length includes the length field.
            $candidate = substr_replace($original, pack('n', 4862 - 158 - 2), 160, 2);
            $this->layout($candidate);
        }
        $validator->validate($candidate);

        return $candidate;
    }

    /** @return array{gap: bool, segments: list<array{int,string,?int,int}>, stuffed: int, restarts: int} */
    public function layout(string $bytes): array
    {
        $size = strlen($bytes);
        if ($size > ImagePolicy::limit('max_input_bytes') || ! str_starts_with($bytes, "\xff\xd8")) {
            throw new UnexpectedValueException('jpeg_input');
        }

        $segments = [[0, 'SOI', null, 2]];
        $gap = false;
        $scans = $stuffed = $restarts = 0;
        $p = 2;
        while ($p < $size && count($segments) < 512) {
            if ($bytes[$p] !== "\xff") {
                if ($p !== 4254 || $gap || $scans !== 0 || ! $this->matchesIpc($bytes)) {
                    throw new UnexpectedValueException('jpeg_unexpected_data');
                }
                $gap = true;
                $segments[] = [$p, 'ZERO GAP', null, 4862];
                $p = 4862;
            }
            while ($p + 1 < $size && $bytes[$p + 1] === "\xff") {
                $p++;
            }
            if ($p + 1 >= $size) {
                break;
            }
            $marker = ord($bytes[$p + 1]);
            if ($marker === 0xD9) {
                if ($p + 2 !== $size || $scans === 0) {
                    throw new UnexpectedValueException('jpeg_end');
                }
                $segments[] = [$p, 'EOI', null, $size];

                return compact('gap', 'segments', 'stuffed', 'restarts');
            }
            $name = match (true) {
                $marker >= 0xE0 && $marker <= 0xEF => 'APP' . ($marker - 0xE0),
                default => match ($marker) {
                    0xFE => 'COM', 0xDB => 'DQT', 0xC4 => 'DHT', 0xDD => 'DRI',
                    0xC0, 0xC1, 0xC2 => 'SOF' . ($marker - 0xC0), 0xDA => 'SOS',
                    default => throw new UnexpectedValueException('jpeg_marker'),
                },
            };
            if ($p + 4 > $size) {
                break;
            }
            $length = ord($bytes[$p + 2]) * 256 + ord($bytes[$p + 3]);
            if ($length < 2 || $length > $size - $p - 2) {
                throw new UnexpectedValueException('jpeg_segment_length');
            }
            $end = $p + 2 + $length;
            $segments[] = [$p, $name, $length, $end];
            $p = $end;
            if ($marker !== 0xDA) {
                continue;
            }

            $scans++;
            $start = $p;
            while ($p < $size) {
                $prefix = strpos($bytes, "\xff", $p);
                if ($prefix === false || $prefix + 1 >= $size) {
                    throw new UnexpectedValueException('jpeg_scan_truncated');
                }
                $p = $prefix;
                while ($p + 1 < $size && $bytes[$p + 1] === "\xff") {
                    $p++;
                }
                if ($p + 1 >= $size) {
                    break;
                }
                $code = ord($bytes[$p + 1]);
                if ($code === 0 && $p === $prefix) {
                    $stuffed++;
                } elseif ($code >= 0xD0 && $code <= 0xD7) {
                    $restarts++;
                } else {
                    break;
                }
                $p += 2;
            }
            if ($p === $start || ($gap && ($scans !== 1 || $restarts || $p !== $size - 2))) {
                throw new UnexpectedValueException('jpeg_scan_shape');
            }
            $segments[] = [$start, 'SCAN', null, $p];
        }
        throw new UnexpectedValueException('jpeg_incomplete');
    }

    private function matchesIpc(string $bytes): bool
    {
        return strlen($bytes) > 5585
            && str_starts_with($bytes, "\xff\xd8\xff\xe0\x00\x10JFIF\x00\x01\x02\x00\x00\x01\x00\x01\x00\x00")
            && substr($bytes, 20, 5) === "\xff\xdb\x00\x43\x00"
            && substr($bytes, 89, 5) === "\xff\xdb\x00\x43\x01"
            && ! str_contains(substr($bytes, 25, 64) . substr($bytes, 94, 64), "\0")
            && substr($bytes, 158, 4) === "\xff\xfe\x0f\xfe"
            // All six samples have zeroes from payload byte 1042 to the next COM,
            // including the 608 bytes outside the declared segment.
            && strspn($bytes, "\0", 1204, 3658) === 3658
            && substr($bytes, 4862, 4) === "\xff\xfe\x00\xfe"
            && hash('sha256', substr($bytes, 5118, 465)) === self::FRAME_HEADER_SHA256;
    }
}
