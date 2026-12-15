<?php

namespace App\Console\Commands;

use App\Models\CameraEventSource;
use App\Services\CameraEvents\CameraEventIngestion;
use App\Services\CameraEvents\Images\DahuaJpegNormalizer;
use App\Services\CameraEvents\IngestionResult;
use App\Services\DahuaCgi\SnapEvent;
use App\Services\DahuaCgi\SnapSubscription;
use App\Services\DahuaCgi\SourceRoute;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;
use UnexpectedValueException;

class DahuaListen extends Command
{
    protected $signature = 'dahua:listen {source : CGI source ID} {--dry-run : Validate configuration and network policy without HTTP} {--diagnostic : Receive without creating events or jobs}';

    protected $description = 'Listen to one Dahua CGI Snap Manager source';

    public static function statusKey(int $sourceId): string
    {
        return "dahua-listener-status:{$sourceId}";
    }

    public function handle(SnapSubscription $subscription, CameraEventIngestion $ingestion, SourceRoute $route, DahuaJpegNormalizer $normalizer): int
    {
        $sourceId = filter_var($this->argument('source'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($sourceId === false) {
            $this->error('Invalid source ID.');

            return self::FAILURE;
        }
        if ($this->option('dry-run')) {
            try {
                $source = $this->source($sourceId, allowDisabled: true);
                $route->checkConfiguration($source);
                $this->info("CGI source #{$sourceId} configuration passed.");

                return self::SUCCESS;
            } catch (Throwable) {
                $this->error('CGI source or network configuration is invalid.');

                return self::FAILURE;
            }
        }

        $directory = Storage::disk('local')->path('dahua-listener');
        if (is_link($directory) || (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory))) {
            return self::FAILURE;
        }
        $path = "{$directory}/{$sourceId}.lock";
        $lock = is_link($path) ? false : @fopen($path, 'c');
        if ($lock === false) {
            return self::FAILURE;
        }
        $lockLost = false;
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                $this->error('A listener already owns this source.');

                return self::FAILURE;
            }

            $stopping = false;
            $this->trap([SIGINT, SIGTERM], function () use (&$stopping): void {
                $stopping = true;
            });
            $attempt = 0;
            while (! $stopping) {
                $delay = min(60, 2 ** min(6, $attempt));
                $heartbeat = false;
                $sessionStarted = hrtime(true);
                try {
                    $source = $this->source($sourceId);
                    $signature = SourceRoute::signature($source);
                    $metadata = null;
                    $nextCheck = 0;
                    $this->setStatus($sourceId, 'connecting');
                    $subscription->run(
                        $source,
                        function () use (&$stopping, &$lockLost, &$nextCheck, $sourceId, $signature, $lock, $path): bool {
                            if ($stopping) {
                                return false;
                            }
                            clearstatcache(true, $path);
                            $file = @stat($path);
                            $owner = fstat($lock);
                            if ($file === false || $owner === false || $file['ino'] !== $owner['ino'] || $file['dev'] !== $owner['dev']) {
                                $stopping = $lockLost = true;
                                throw new UnexpectedValueException('cgi_lock_lost');
                            }

                            if (hrtime(true) < $nextCheck) {
                                return true;
                            }
                            $nextCheck = hrtime(true) + 2_000_000_000;

                            $current = $this->source($sourceId);
                            if (! hash_equals($signature, SourceRoute::signature($current))) {
                                return false;
                            }
                            SourceRoute::configuredOrigin($current);

                            return true;
                        },
                        function (string $type, string $body) use ($source, $sourceId, $signature, $ingestion, $normalizer, &$metadata, &$heartbeat): void {
                            if ($type === 'text/plain' && strcasecmp(trim($body), 'heartbeat') === 0) {
                                if ($metadata !== null) {
                                    throw new UnexpectedValueException('cgi_part_sequence');
                                }
                                $heartbeat = true;
                                $this->setStatus($sourceId, 'connected');

                                return;
                            }
                            if ($type === 'text/plain' && $metadata === null) {
                                $metadata = SnapEvent::metadata($body);

                                return;
                            }
                            if ($type !== 'image/jpeg' || $metadata === null) {
                                throw new UnexpectedValueException('cgi_part_sequence');
                            }
                            $message = SnapEvent::normalize($source, $metadata, $body);
                            $metadata = null;
                            if ($message === null) {
                                return;
                            }
                            [$input, $images] = $message;
                            if ($source->mode !== 'active' || $this->option('diagnostic')) {
                                // The diagnostic path exercises strict image validation without touching the event journal.
                                $overview = $normalizer->verify($images->overview ?? '', $source->jpeg_profile);
                                if ($images->target !== null) {
                                    $normalizer->verify($images->target, null);
                                }
                                $this->info(sprintf('Source #%d: event validated, correction=%s, target=%s',
                                    $sourceId, $overview->correctionProfile ?? 'none', $images->target === null ? 'no' : 'yes'));

                                return;
                            }
                            $result = $ingestion->ingest($sourceId, $input, CarbonImmutable::now(), $source->camera_id, images: $images, cgiConfiguration: $signature);
                            if ($result === IngestionResult::Unavailable) {
                                throw new UnexpectedValueException('cgi_ingestion_unavailable');
                            }
                        },
                    );
                } catch (Throwable $exception) {
                    $reason = $exception instanceof UnexpectedValueException && preg_match('/\A(?:cgi|jpeg)_[a-z_]+\z/D', $exception->getMessage()) === 1
                        ? $exception->getMessage() : 'cgi_unavailable';
                    if (! $lockLost) {
                        $this->setStatus($sourceId, $reason === 'cgi_authentication_failed' ? 'authentication_failed' : 'disconnected');
                    }
                    Log::warning('Dahua CGI subscription ended', [
                        'source_id' => $sourceId,
                        'reason' => $reason,
                        'buffered_data_discarded' => in_array($reason, ['cgi_backlog_limit', 'cgi_buffer_limit'], true),
                    ]);
                    // A disabled, incomplete or removed source needs explicit operator action.
                    if ($reason === 'cgi_source_disabled') {
                        return self::SUCCESS;
                    }
                }
                $stable = $heartbeat && hrtime(true) - $sessionStarted >= 30_000_000_000;
                $attempt = $stable ? 0 : min(6, $attempt + 1);
                if ($stable) {
                    $delay = 1;
                }
                if (($reason ?? '') === 'cgi_authentication_failed') {
                    $delay = 60;
                }
                unset($reason);
                $until = hrtime(true) + ($delay * 1000 + random_int(0, 1000)) * 1_000_000;
                while (! $stopping && hrtime(true) < $until) {
                    usleep(100000);
                }
            }

            return self::SUCCESS;
        } finally {
            if (isset($stopping) && ! $lockLost) {
                $this->setStatus($sourceId, 'disconnected');
            }
            fclose($lock);
        }
    }

    private function source(int $sourceId, bool $allowDisabled = false): CameraEventSource
    {
        $source = CameraEventSource::query()->with('dahuaDevice')->where('transport', 'cgi')->find($sourceId);
        if ($source === null || ! $source->is_active || ! $source->dahuaDevice?->is_active
            || (! $allowDisabled && ! in_array($source->mode, ['active', 'diagnostic'], true))) {
            throw new UnexpectedValueException('cgi_source_disabled');
        }

        return $source;
    }

    private function setStatus(int $sourceId, string $status): void
    {
        try {
            Cache::store('database')->put(self::statusKey($sourceId), $status, 25);
        } catch (Throwable) {
            // Diagnostics must not retain an expired status during a database outage.
        }
    }
}
