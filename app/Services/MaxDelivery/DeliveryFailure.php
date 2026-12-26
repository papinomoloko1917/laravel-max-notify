<?php

namespace App\Services\MaxDelivery;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Throwable;
use UnexpectedValueException;

final readonly class DeliveryFailure
{
    public function __construct(public string $status, public string $code, public int $retryAfter = 0) {}

    public static function classify(#[\SensitiveParameter] Throwable $error, bool $sending): self
    {
        if ($error instanceof RequestException) {
            $http = $error->response->status();
            $delay = $error instanceof MaxApiException ? $error->retryAfter : 0;

            return match (true) {
                $error instanceof MaxApiException && $error->notReady => new self('retry', 'attachment_not_ready', max(30, $delay)),
                $http === 429 => new self('retry', 'rate_limited', $delay),
                $http === 408 || $http >= 500 => new self($sending ? 'unknown' : 'retry', "http_{$http}", $delay),
                default => new self('failed', "http_{$http}"),
            };
        }

        if ($error instanceof ConnectionException || $error instanceof UnexpectedValueException) {
            return match ($error->getMessage()) {
                'token_rotated','destination_dns_unavailable','outbound_before_send','max_local_rate_limit' => new self('retry', $error->getMessage()),
                'bot_changed' => new self('cancelled', 'bot_changed'),
                'outbound_tls_verification_failed','max_bot_ca_unavailable' => new self('failed', 'tls'),
                'max_bot_origin_denied','max_image_url_denied','max_image_origin_or_path_denied','max_address_denied','max_token_format',
                'MAX bot token is not configured' => new self('failed', 'configuration'),
                default => new self($sending ? 'unknown' : ($error instanceof ConnectionException ? 'retry' : 'failed'), $sending ? 'response_uncertain' : 'upload_error'),
            };
        }

        if (! $sending && $error->getMessage() === 'event_image_unavailable') {
            return new self('failed', 'image_unavailable');
        }

        return new self($sending ? 'unknown' : 'failed', $sending ? 'response_uncertain' : 'preparation_failed');
    }
}
