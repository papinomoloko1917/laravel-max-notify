<?php

namespace App\Services;

use App\Services\CameraEvents\Images\CameraEventImageValidator;
use App\Services\CameraEvents\Images\ImagePolicy;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\Utils as GuzzleUtils;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use UnexpectedValueException;

class DahuaClient
{
    public function snapshot(string $baseUrl, string $username, string $password, int $channel): string
    {
        $limit = ImagePolicy::limit('max_input_bytes');
        $file = tmpfile();
        if ($file === false) {
            throw new RuntimeException('snapshot_temporary_file');
        }

        $sink = new LimitedSnapshotStream($file, $limit);

        try {
            $transport = GuzzleUtils::chooseHandler();
            $response = Http::withOptions([
                'auth' => [$username, $password, 'digest'],
                'decode_content' => false,
                'allow_redirects' => false,
                'on_headers' => function (ResponseInterface $response) use ($limit, $sink): void {
                    $sink->resetForResponse();
                    // Digest has an authentication challenge before the final 200.
                    if ($response->getStatusCode() === 200) {
                        $this->length($response, $limit);
                    }
                },
            ])
                ->setHandler(fn (RequestInterface $request, array $options) => $transport($request, ['sink' => $sink] + $options))
                ->connectTimeout((int) config('services.dahua.connect_timeout'))
                ->timeout((int) config('services.dahua.timeout'))
                ->get(rtrim($baseUrl, '/') . '/cgi-bin/snapshot.cgi', ['channel' => $channel]);

            $response->throw();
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

            app(CameraEventImageValidator::class)->validate($jpeg);

            return $jpeg;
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
