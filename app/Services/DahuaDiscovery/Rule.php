<?php

namespace App\Services\DahuaDiscovery;

final readonly class Rule
{
    public function __construct(
        public int $channel,
        public int $configIndex,
        public string $type,
        public ?string $name,
        public ?bool $enabled,
    ) {}
}
