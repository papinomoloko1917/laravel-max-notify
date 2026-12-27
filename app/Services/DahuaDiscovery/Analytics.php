<?php

namespace App\Services\DahuaDiscovery;

final readonly class Analytics
{
    /** @param list<string> $eventCodes */
    public function __construct(public DiscoveryStatus $status, public array $eventCodes = []) {}
}
