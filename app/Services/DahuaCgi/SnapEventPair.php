<?php

namespace App\Services\DahuaCgi;

use UnexpectedValueException;

final class SnapEventPair
{
    /** @var array<string, string>|null */
    private ?array $metadata = null;

    private int $deadline = 0;

    public static function heartbeat(string $type, string $body): bool
    {
        return $type === 'text/plain' && strcasecmp(trim($body), 'heartbeat') === 0;
    }

    public function checkDeadline(int $now): void
    {
        if ($this->metadata !== null && $now >= $this->deadline) {
            throw new UnexpectedValueException('cgi_image_timeout');
        }
    }

    public function isPending(): bool
    {
        return $this->metadata !== null;
    }

    /** @return array<string, string>|null */
    public function accept(string $type, string $body, int $now): ?array
    {
        $this->checkDeadline($now);

        if (self::heartbeat($type, $body)) {
            return null;
        }
        if ($type === 'text/plain' && $this->metadata === null) {
            $this->metadata = SnapEvent::metadata($body);
            $this->deadline = $now + 15_000_000_000;

            return null;
        }
        if ($type !== 'image/jpeg' || $this->metadata === null) {
            throw new UnexpectedValueException('cgi_part_sequence');
        }

        $metadata = $this->metadata;
        $this->metadata = null;

        return $metadata;
    }
}
