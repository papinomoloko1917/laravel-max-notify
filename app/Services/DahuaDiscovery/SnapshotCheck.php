<?php

namespace App\Services\DahuaDiscovery;

final readonly class SnapshotCheck
{
    public function __construct(
        public DiscoveryStatus $status,
        public int $channel,
        public ?int $width = null,
        public ?int $height = null,
        public ?string $correction = null,
        public ?string $originalSha256 = null,
    ) {}
}
