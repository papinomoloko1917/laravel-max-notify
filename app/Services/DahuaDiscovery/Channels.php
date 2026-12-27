<?php

namespace App\Services\DahuaDiscovery;

final readonly class Channels
{
    /** @param array<int,Channel> $items Physical channel numbers, starting at one. */
    public function __construct(
        public DiscoveryStatus $status,
        public array $items = [],
        public DiscoveryStatus $titles = DiscoveryStatus::Unknown,
        public DiscoveryStatus $connections = DiscoveryStatus::Unknown,
    ) {}
}
