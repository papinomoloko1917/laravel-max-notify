<?php

namespace App\Services\CameraEvents\Images;

final readonly class VerifiedDahuaJpeg
{
    /** @param array{width: int, height: int, size_bytes: int, sha256: string} $info */
    public function __construct(
        public string $original,
        public string $bytes,
        public array $info,
        public ?string $correctionProfile = null,
    ) {}
}
