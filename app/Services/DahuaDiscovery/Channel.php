<?php

namespace App\Services\DahuaDiscovery;

final readonly class Channel
{
    public function __construct(
        public int $number,
        public ?string $title,
        public ?string $connection,
        public DiscoveryStatus $status,
    ) {}

    public function message(): string
    {
        return match ($this->connection) {
            'Connected' => 'Камера подключена.',
            'Unconnect' => 'Камера не подключена.',
            'Empty' => 'Канал свободен.',
            'Disable' => 'Камера отключена.',
            default => $this->status === DiscoveryStatus::Ok ? 'Состояние камеры уточняется.' : $this->status->message(),
        };
    }
}
