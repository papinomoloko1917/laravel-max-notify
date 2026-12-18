<?php

namespace App\Services\DahuaCgi;

use App\Services\CameraEvents\Images\CameraEventImages;

/** A validated diagnostic frame for an explicitly registered in-process consumer. */
final readonly class DiagnosticFrame
{
    /** @param array<string, string> $fields */
    public function __construct(
        public int $sourceId,
        public array $fields,
        public CameraEventImages $images,
    ) {}
}
