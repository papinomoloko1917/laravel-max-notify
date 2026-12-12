<?php

namespace App\Services;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use UnexpectedValueException;

final class LimitedSnapshotStream implements StreamInterface
{
    use StreamDecoratorTrait;

    private bool $limitExceeded = false;

    /** @param resource $file */
    public function __construct(private $file, private readonly int $limit)
    {
        $this->stream = Utils::streamFor($file);
    }

    public function write(string $string): int
    {
        if ($this->tell() + strlen($string) > $this->limit) {
            $this->limitExceeded = true;
            throw new UnexpectedValueException('snapshot_byte_limit');
        }

        return $this->stream->write($string);
    }

    public function limitExceeded(): bool
    {
        return $this->limitExceeded;
    }

    public function resetForResponse(): void
    {
        if (! ftruncate($this->file, 0) || ! rewind($this->file)) {
            throw new RuntimeException('snapshot_temporary_file_reset');
        }
    }

    public function close(): void
    {
        // Guzzle may close the response body between Digest challenge and retry.
        // DahuaClient owns the backing file for the whole request.
    }

    public function release(): void
    {
        $this->stream->close();
    }
}
