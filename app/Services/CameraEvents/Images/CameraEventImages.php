<?php

namespace App\Services\CameraEvents\Images;

final readonly class CameraEventImages
{
    public function __construct(
        public ?string $overview = null,
        public ?string $target = null,
        // Trusted adapter attests that the box refers to this exact original.
        public ?string $boxOverviewSha256 = null,
    ) {}
}
