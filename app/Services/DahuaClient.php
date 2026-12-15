<?php

namespace App\Services;

use App\Services\CameraEvents\Images\DahuaJpegNormalizer;
use App\Services\CameraEvents\Images\ImagePolicy;
use App\Services\CameraEvents\Images\VerifiedDahuaJpeg;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use UnexpectedValueException;

class DahuaClient
{
    public function snapshot(#[\SensitiveParameter] string $baseUrl, #[\SensitiveParameter] string $username, #[\SensitiveParameter] string $password, int $channel): string
    {
        return $this->snapshotResult($baseUrl, $username, $password, $channel)->bytes;
    }

    public function snapshotResult(
        #[\SensitiveParameter] string $baseUrl,
        #[\SensitiveParameter] string $username,
        #[\SensitiveParameter] string $password,
        int $channel,
        ?string $profile = null,
    ): VerifiedDahuaJpeg {
        $origin = DahuaOrigin::normalize($baseUrl) ?? throw new UnexpectedValueException('dahua_invalid_origin');

        $limit = ImagePolicy::limit('max_input_bytes');
        $file = tmpfile();
        if ($file === false) {
            throw new RuntimeException('snapshot_temporary_file');
        }

        $sink = new LimitedSnapshotStream($file, $limit);

        try {
            $response = PinnedHttp::request(
                $origin,
                fn (): string => app(DahuaNetworkPolicy::class)->check($origin) ?? throw new UnexpectedValueException('destination_dns_unavailable'),
                $sink,
            )->withOptions([
                'auth' => [$username, $password, 'digest'],
                'decode_content' => false,
                'on_headers' => function (ResponseInterface $response) use ($limit, $sink): void {
                    $sink->resetForResponse();
                    // Digest has an authentication challenge before the final 200.
                    if ($response->getStatusCode() === 200) {
                        $this->length($response, $limit);
                    }
                },
            ])
                ->connectTimeout((int) config('services.dahua.connect_timeout'))
                ->timeout((int) config('services.dahua.timeout'))
                ->get($origin . '/cgi-bin/snapshot.cgi', ['channel' => $channel]);

            PinnedHttp::requireSuccess($response);
            $message = $response->toPsrResponse();
            if ($message->getStatusCode() !== 200 || $message->getHeaderLine('Content-Type') !== 'image/jpeg'
                || ! in_array(strtolower($message->getHeaderLine('Content-Encoding')), ['', 'identity'], true)) {
                throw new UnexpectedValueException('snapshot_response_type');
            }

            $declared = $this->length($message, $limit);
            ImagePolicy::checkMemory(0, $limit + 1);
            $body = $message->getBody();
            if ($body->isSeekable()) {
                $body->rewind();
            }
            $jpeg = Utils::copyToString($body, $limit + 1);
            if (strlen($jpeg) > $limit || ($declared !== null && $declared !== strlen($jpeg))) {
                throw new UnexpectedValueException('snapshot_length_mismatch');
            }

            return app(DahuaJpegNormalizer::class)->verify($jpeg, $profile);
        } finally {
            $sink->release();
        }
    }

    private function length(ResponseInterface $response, int $limit): ?int
    {
        $length = $response->getHeaderLine('Content-Length');
        if ($length === '') {
            return null;
        }
        if (! ctype_digit($length) || (int) $length < 1 || (int) $length > $limit) {
            throw new UnexpectedValueException('snapshot_content_length');
        }

        return (int) $length;
    }
}
