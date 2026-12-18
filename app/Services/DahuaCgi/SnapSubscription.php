<?php

namespace App\Services\DahuaCgi;

use App\Models\CameraEventSource;
use App\Services\DahuaNetworkPolicy;
use CurlHandle;
use RuntimeException;
use UnexpectedValueException;

final readonly class SnapSubscription
{
    public function __construct(private DahuaNetworkPolicy $network) {}

    /**
     * Only framing and bounded buffering run inside cURL callbacks.
     *
     * @param  callable(): bool  $continue
     * @param  callable(string, string, int): void  $consume
     * @param  (callable(int, bool): void)|null  $connected
     */
    public function run(CameraEventSource $source, callable $continue, callable $consume, bool $discoverRule = false, ?callable $connected = null): void
    {
        $device = $source->dahuaDevice;
        $origin = SourceRoute::configuredOrigin($source, $discoverRule);
        $credentials = $device?->snapshot_password;
        $username = $device?->snapshot_username;
        if ($username === null || $username === '' || $credentials === null || $credentials === '') {
            throw new UnexpectedValueException('cgi_configuration');
        }
        $ip = $this->network->check($origin) ?? throw new UnexpectedValueException('cgi_destination');
        $host = parse_url($origin, PHP_URL_HOST);
        $port = parse_url($origin, PHP_URL_PORT) ?? (str_starts_with($origin, 'https:') ? 443 : 80);
        // Keep the bracketed key shape accepted by the confirmed CGI endpoints.
        $url = $origin . '/cgi-bin/snapManager.cgi?action=attachFileProc&channel=' . $source->source_channel
            . '&heartbeat=5&Flags[0]=Event&Events=[' . $source->event_code . ']';

        $handle = curl_init($url);
        if ($handle === false) {
            throw new RuntimeException('cgi_curl_init');
        }
        $multi = curl_multi_init();
        $parser = null;
        $headers = [];
        $headerBytes = 0;
        $status = 0;
        $responseAt = null;
        $digestChallenge = false;
        $error = null;
        $parts = [];
        $received = 0;
        $lastPart = hrtime(true);
        $configured = curl_setopt_array($handle, [
            CURLOPT_HTTPAUTH => CURLAUTH_DIGEST,
            CURLOPT_USERNAME => $username,
            CURLOPT_PASSWORD => $credentials,
            CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"],
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS_STR => 'HTTP,HTTPS',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => max(1, (int) config('services.dahua.connect_timeout')),
            CURLOPT_TIMEOUT => 900,
            CURLOPT_HTTP_CONTENT_DECODING => false,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HEADERFUNCTION => function (CurlHandle $curl, string $line) use (&$headers, &$headerBytes, &$status, &$parser, &$error, &$responseAt, &$digestChallenge, $ip): int {
                $headerBytes += strlen($line);
                if ($headerBytes > 32768) {
                    $error = 'cgi_response_headers_limit';

                    return 0;
                }
                if (preg_match('~\AHTTP/\S+ ([0-9]{3})~D', $line, $match) === 1) {
                    $status = (int) $match[1];
                    $headers = [];
                } elseif ($line === "\r\n" && $status === 200) {
                    try {
                        if (curl_getinfo($curl, CURLINFO_PRIMARY_IP) !== $ip
                            || ! in_array(strtolower($headers['content-encoding'] ?? ''), ['', 'identity'], true)) {
                            throw new UnexpectedValueException('cgi_response_peer_or_encoding');
                        }
                        $parser = new SnapMultipart($headers['content-type'] ?? '');
                        $responseAt = (int) hrtime(true);
                    } catch (UnexpectedValueException $exception) {
                        $error = $exception->getMessage();

                        return 0;
                    }
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $name = strtolower($name);
                    if ($status === 401 && $name === 'www-authenticate' && preg_match('/\ADigest\s/i', ltrim($value)) === 1) {
                        $digestChallenge = true;
                    }
                    if (in_array($name, ['content-type', 'content-encoding'], true)) {
                        if (isset($headers[$name])) {
                            $error = 'cgi_duplicate_response_header';

                            return 0;
                        }
                        $headers[$name] = trim($value);
                    }
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function (CurlHandle $curl, string $bytes) use (&$parser, &$parts, &$error, &$status, &$lastPart, &$received): int {
                $received += strlen($bytes);
                if ($status !== 200 || $parser === null) {
                    return $received <= 32768 ? strlen($bytes) : 0;
                }

                try {
                    $parser->push($bytes, function (string $type, string $body) use (&$parts, &$lastPart): void {
                        if (count($parts) >= 16) {
                            throw new UnexpectedValueException('cgi_backlog_limit');
                        }
                        $lastPart = hrtime(true);
                        $parts[] = [$type, $body, $lastPart];
                    });
                    $pendingBytes = array_sum(array_map(static fn (array $part): int => strlen($part[1]), $parts));
                    if ($pendingBytes > 24 * 1024 * 1024) {
                        throw new UnexpectedValueException('cgi_backlog_limit');
                    }
                } catch (UnexpectedValueException $exception) {
                    $error = $exception->getMessage();

                    return 0;
                }

                return strlen($bytes);
            },
        ]);

        if (! $configured) {
            throw new RuntimeException('cgi_curl_configuration');
        }
        if (curl_multi_add_handle($multi, $handle) !== CURLM_OK) {
            throw new RuntimeException('cgi_curl_add');
        }

        try {
            do {
                if (! $continue()) {
                    return;
                }
                $result = curl_multi_exec($multi, $running);
                if ($error !== null || $result !== CURLM_OK) {
                    throw new UnexpectedValueException($error ?? 'cgi_curl_multi');
                }
                if ($responseAt !== null && $connected !== null) {
                    $connected($responseAt, $digestChallenge);
                    $connected = null;
                }
                if (! $this->drain($parts, $continue, $consume)) {
                    return;
                }
                $parts = [];
                if ($running === 0) {
                    $info = curl_multi_info_read($multi);
                    throw new UnexpectedValueException(match ($status) {
                        401, 403 => 'cgi_authentication_failed',
                        200 => ($info['result'] ?? null) === CURLE_OPERATION_TIMEDOUT ? 'cgi_session_expired' : 'cgi_stream_closed',
                        default => 'cgi_connection_failed',
                    });
                }
                if (hrtime(true) - $lastPart > 20_000_000_000) {
                    throw new UnexpectedValueException('cgi_heartbeat_timeout');
                }
                if (curl_multi_select($multi, 0.25) < 0) {
                    usleep(10000);
                }
            } while (true);
        } finally {
            curl_multi_remove_handle($multi, $handle);
        }
    }

    /**
     * @param  list<array{string, string, int}>  $parts
     * @param  callable(): bool  $continue
     * @param  callable(string, string, int): void  $consume
     */
    private function drain(array $parts, callable $continue, callable $consume): bool
    {
        foreach ($parts as [$type, $body, $received]) {
            if (! $continue()) {
                return false;
            }
            $consume($type, $body, $received);
        }

        return true;
    }
}
