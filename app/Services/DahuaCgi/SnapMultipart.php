<?php

namespace App\Services\DahuaCgi;

use App\Services\CameraEvents\Images\ImagePolicy;
use UnexpectedValueException;

/** Bounded, length-delimited multipart framing. JPEG payloads are opaque here. */
final class SnapMultipart
{
    private string $buffer = '';

    private ?int $length = null;

    private string $type = '';

    private bool $closed = false;

    private bool $atBoundary = true;

    private int $separators = 0;

    private readonly string $delimiter;

    public function __construct(string $contentType)
    {
        if (preg_match('~\Amultipart/(?:x-mixed-replace|mixed)\s*;\s*boundary=(?:"([a-z0-9._+=/-]{1,70})"|([a-z0-9._+=/-]{1,70}))\s*\z~iD', $contentType, $match) !== 1) {
            throw new UnexpectedValueException('cgi_boundary');
        }

        $this->delimiter = '--' . ($match[1] !== '' ? $match[1] : $match[2]);
    }

    /** @param callable(string, string): void $part */
    public function push(string $bytes, callable $part): void
    {
        if (strlen($this->buffer) + strlen($bytes) > ImagePolicy::limit('max_total_input_bytes') + 32768) {
            throw new UnexpectedValueException('cgi_buffer_limit');
        }

        $this->buffer .= $bytes;
        while ($this->buffer !== '') {
            if ($this->closed) {
                if ($this->buffer === "\r" || $this->buffer === "\r\n") {
                    return;
                }

                throw new UnexpectedValueException('cgi_after_closing_boundary');
            }
            if ($this->length !== null) {
                if (strlen($this->buffer) < $this->length) {
                    return;
                }

                $body = substr($this->buffer, 0, $this->length);
                $this->buffer = substr($this->buffer, $this->length);
                $this->length = null;
                $this->atBoundary = true;
                $this->separators = 0;
                // Deliver once the following boundary has been checked.
                $this->pending = $body;
            }
            if ($this->atBoundary && ! $this->boundary($part)) {
                return;
            }
            if ($this->closed) {
                continue;
            }

            $end = strpos($this->buffer, "\r\n\r\n");
            if (($end === false ? strlen($this->buffer) : $end) > 8192) {
                throw new UnexpectedValueException('cgi_part_headers_limit');
            }
            if ($end === false) {
                return;
            }
            $this->headers(substr($this->buffer, 0, $end));
            $this->buffer = substr($this->buffer, $end + 4);
        }
    }

    private ?string $pending = null;

    public function complete(): bool
    {
        return $this->closed;
    }

    /**
     * @phpstan-impure
     *
     * @param  callable(string, string): void  $part
     */
    private function boundary(callable $part): bool
    {
        $skip = strspn($this->buffer, "\r\n");
        $this->separators += $skip;
        if ($this->separators > 32) {
            throw new UnexpectedValueException('cgi_separator_limit');
        }
        $this->buffer = substr($this->buffer, $skip);
        $size = strlen($this->delimiter);
        if (strlen($this->buffer) < $size + 2) {
            return false;
        }
        $suffix = substr($this->buffer, $size, 2);
        if (! str_starts_with($this->buffer, $this->delimiter) || ! in_array($suffix, ["\r\n", '--'], true)
            || ($this->pending !== null && $this->separators < 2)) {
            throw new UnexpectedValueException('cgi_boundary_mismatch');
        }
        $this->buffer = substr($this->buffer, $size + 2);
        $this->closed = $suffix === '--';
        $this->atBoundary = false;
        if ($this->pending !== null) {
            $part($this->type, $this->pending);
            $this->pending = null;
        }

        return true;
    }

    private function headers(string $block): void
    {
        $headers = [];
        foreach (explode("\r\n", $block) as $line) {
            if (preg_match('/\A([a-z0-9-]+):[ \t]*([\x20-\x7e]*)\z/iD', $line, $match) !== 1) {
                throw new UnexpectedValueException('cgi_part_header');
            }
            $name = strtolower($match[1]);
            if (isset($headers[$name])) {
                throw new UnexpectedValueException('cgi_duplicate_header');
            }
            $headers[$name] = trim($match[2]);
        }

        $this->type = strtolower($headers['content-type'] ?? '');
        $limit = match ($this->type) {
            'text/plain' => 256 * 1024,
            'image/jpeg' => ImagePolicy::limit('max_total_input_bytes'),
            default => throw new UnexpectedValueException('cgi_part_type'),
        };
        $length = $headers['content-length'] ?? '';
        if (preg_match('/\A[1-9][0-9]{0,8}\z/D', $length) !== 1 || (int) $length > $limit
            || ! in_array(strtolower($headers['content-transfer-encoding'] ?? 'binary'), ['binary', '8bit'], true)
            || isset($headers['content-encoding'])) {
            throw new UnexpectedValueException('cgi_part_length_or_encoding');
        }
        $this->length = (int) $length;
    }
}
