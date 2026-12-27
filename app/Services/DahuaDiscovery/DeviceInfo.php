<?php

namespace App\Services\DahuaDiscovery;

final readonly class DeviceInfo
{
    public function __construct(
        public DiscoveryStatus $status,
        public ?string $model = null,
        public ?string $type = null,
        public ?string $firmware = null,
        public ?string $buildDate = null,
        public ?string $cgiVersion = null,
        public ?int $remoteCapacity = null,
        public ?int $localInputs = null,
        public ?string $reportedClass = null,
    ) {}
}
