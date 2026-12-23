<?php

namespace App\Services;

use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use UnexpectedValueException;

final class PinnedHttp
{
    /** @param callable(): string $resolve */
    public static function request(string $origin, callable $resolve, ?LimitedSnapshotStream $sink = null): PendingRequest
    {
        $ip = null;

        return Http::withOptions(['allow_redirects' => false, 'proxy' => '', 'verify' => true])
            ->setHandler(static function (#[\SensitiveParameter] RequestInterface $request, #[\SensitiveParameter] array $options) use ($origin, $resolve, $sink, &$ip): PromiseInterface {
                $uri = $request->getUri();
                if ((string) $uri->withPath('')->withQuery('') !== $origin) {
                    throw new UnexpectedValueException('destination_origin_changed');
                }

                // Guzzle runs the Digest challenge and authenticated request as
                // separate transfers. Both use the same validated address.
                $ip ??= $resolve();
                $host = $uri->getHost();
                $port = $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);
                $address = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;

                // Allocate an independent synchronous cURL handler for each request.
                // Keep the hostname in the URL so Host, SNI and TLS verification use it.
                $transport = new CurlHandler;
                $peer = null;
                $tlsFailure = $beforeSend = false;
                $options['curl'] = [
                    CURLOPT_RESOLVE => ["{$host}:{$port}:{$address}"],
                    CURLOPT_FRESH_CONNECT => true,
                    CURLOPT_FORBID_REUSE => true,
                ];
                $options['on_stats'] = static function (TransferStats $stats) use (&$peer, &$tlsFailure, &$beforeSend): void {
                    $beforeSend = $stats->getHandlerStat('request_size') === 0
                        && in_array($stats->getHandlerErrorData(), [CURLE_COULDNT_CONNECT, CURLE_COULDNT_RESOLVE_HOST, CURLE_OPERATION_TIMEDOUT], true)
                        && $stats->getHandlerStat('pretransfer_time') === 0.0;
                    $tlsFailure = in_array($stats->getHandlerErrorData(), [CURLE_SSL_CACERT, CURLE_SSL_CACERT_BADFILE], true);
                    $peer = $stats->getHandlerStat('primary_ip');
                };
                if ($sink !== null) {
                    $options['sink'] = $sink;
                }

                try {
                    $promise = $transport($request, $options);
                } catch (TransferException) {
                    throw new ConnectionException('outbound_connection_failed');
                }

                return $promise->then(
                    static function (ResponseInterface $response) use (&$peer, $ip): ResponseInterface {
                        if (! is_string($peer) || @inet_pton($peer) !== inet_pton($ip)) {
                            throw new ConnectionException('outbound_peer_mismatch');
                        }

                        return $response;
                    },
                    static function () use ($sink, &$tlsFailure, &$beforeSend): never {
                        if ($beforeSend) {
                            throw new ConnectionException('outbound_before_send');
                        }

                        if ($tlsFailure) {
                            throw new ConnectionException('outbound_tls_verification_failed');
                        }

                        throw new ConnectionException($sink?->limitExceeded() ? 'snapshot_byte_limit' : 'outbound_connection_failed');
                    },
                );
            });
    }

    public static function requireSuccess(Response $response): void
    {
        if ($response->failed()) {
            throw new RequestException(new Response(new PsrResponse($response->status())));
        }
        if (! $response->successful()) {
            throw new UnexpectedValueException('outbound_unexpected_status');
        }
    }
}
