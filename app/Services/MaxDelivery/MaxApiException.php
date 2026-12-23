<?php

namespace App\Services\MaxDelivery;

use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;

final class MaxApiException extends RequestException
{
    public readonly bool $notReady;

    public readonly int $retryAfter;

    public function __construct(#[\SensitiveParameter] Response $response)
    {
        $this->notReady = $response->status() === 400 && $response->json('code') === 'attachment.not.ready';
        $header = trim($response->header('Retry-After'));
        $date = \DateTimeImmutable::createFromFormat(DATE_RFC7231, $header, new \DateTimeZone('UTC'));
        $this->retryAfter = ctype_digit($header) ? (int) $header : ($date ? max(0, $date->getTimestamp() - now()->getTimestamp()) : 0);

        // The upstream body, headers and request URI can contain credentials.
        parent::__construct(new Response(new PsrResponse($response->status())));
    }
}
