<?php

namespace App\Console\Commands;

use App\Models\CameraEventSource;
use App\Services\CameraEvents\CameraEventIngestion;
use App\Services\CameraEvents\Images\DahuaJpegNormalizer;
use App\Services\CameraEvents\IngestionResult;
use App\Services\DahuaCgi\DiagnosticFrame;
use App\Services\DahuaCgi\ListenerStatus;
use App\Services\DahuaCgi\ManagedSession;
use App\Services\DahuaCgi\SnapEvent;
use App\Services\DahuaCgi\SnapEventPair;
use App\Services\DahuaCgi\SnapSubscription;
use App\Services\DahuaCgi\SourceRoute;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Throwable;
use UnexpectedValueException;

class DahuaListen extends Command implements SignalableCommandInterface
{
    private bool $stopping = false;

    protected $signature = 'dahua:listen {--standalone : Reserve the legacy Compose service slot} {--managed=} {--parent=} {source : CGI source ID} {--dry-run : Validate configuration and network policy without HTTP} {--diagnostic : Receive without creating events or jobs} {--discover-rule : Inspect RuleID for the configured code and channel in diagnostic mode} {--event-refs : Emit per-run opaque event references for acceptance counting}';

    protected $description = 'Listen to one Dahua CGI Snap Manager source';

    /** @return list<int> */
    public function getSubscribedSignals(): array
    {
        return function_exists('pcntl_signal') ? [SIGINT, SIGTERM] : [];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->stopping = true;

        // Let the loop close cURL and publish its final status before exit.
        return false;
    }

    public function handle(SnapSubscription $subscription, CameraEventIngestion $ingestion, SourceRoute $route, DahuaJpegNormalizer $normalizer): int
    {
        $this->stopping = false;
        $sourceId = filter_var($this->argument('source'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($sourceId === false) {
            $this->error('Invalid source ID.');

            return self::FAILURE;
        }
        $discoverRule = (bool) $this->option('discover-rule');
        if ($discoverRule && ! $this->option('diagnostic')) {
            $this->error('Rule discovery requires --diagnostic.');

            return self::FAILURE;
        }
        if ($this->option('dry-run')) {
            try {
                $source = $this->source($sourceId, allowDisabled: true);
                $route->checkConfiguration($source, $discoverRule);
                $this->info("CGI source #{$sourceId} configuration passed.");

                return self::SUCCESS;
            } catch (Throwable) {
                $this->error('CGI source or network configuration is invalid.');

                return self::FAILURE;
            }
        }

        $session = $this->option('managed') === null ? null : new ManagedSession($sourceId, (int) $this->option('managed'), (int) $this->option('parent'), (bool) $this->option('diagnostic'));
        $directory = Storage::disk('local')->path('dahua-listener');
        if (is_link($directory) || (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory))) {
            return self::FAILURE;
        }
        // The optional legacy Compose daemon must never compete with a supervisor.
        // Manual CLI diagnostics still use only the individual source lock.
        if ($this->option('standalone')) {
            $gate = $directory . '/manager.lock';
            $standalone = is_link($gate) ? false : @fopen($gate, 'ce');
            if (! $standalone || ! flock($standalone, LOCK_SH | LOCK_NB)) {
                $this->warn('Manager slot unavailable. Standalone service stopped.');

                return self::SUCCESS;
            }
        }
        $path = Storage::disk('local')->path(ListenerStatus::lockPath($sourceId));
        $lock = is_link($path) ? false : @fopen($path, 'ce');
        if ($lock === false) {
            return self::FAILURE;
        }
        $lockLost = false;
        $ownsLock = false;
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                $this->error('A listener already owns this source.');

                return self::FAILURE;
            }

            $ownsLock = true;
            $attempt = 0;
            $referenceKey = $this->option('event-refs') ? random_bytes(32) : null;
            $heartbeatAt = null;
            $lastError = null;
            $counter = array_fill_keys(['accepted', 'ignored', 'invalid', 'conflict', 'unavailable', 'filtered',
                'malformed', 'corrected', 'original_target', 'reconnect', 'dropped'], 0);
            while (! $this->stopping && (! $session || $session->alive())) {
                $delay = min(60, 2 ** min(6, $attempt));
                $heartbeat = false;
                $sessionStarted = hrtime(true);
                $lastHeartbeat = null;
                $pair = new SnapEventPair;
                try {
                    $source = $this->source($sourceId, allowDisabled: $discoverRule);
                    $signature = SourceRoute::signature($source);
                    if ($session && ! $session->current($signature)) {
                        return self::SUCCESS;
                    }
                    $nextCheck = 0;
                    ListenerStatus::metrics($sourceId, $counter, $heartbeatAt, $lastError);
                    ListenerStatus::store($sourceId, 'connecting');
                    $subscription->run(
                        $source,
                        function () use ($session, $sessionStarted, &$lockLost, &$nextCheck, $sourceId, $signature, $lock, $path, $pair, $discoverRule): bool {
                            if ($this->stopping || ($session && ! $session->alive())) {
                                return false;
                            }
                            $session?->checkDeadline($sessionStarted);
                            $pair->checkDeadline(hrtime(true));
                            clearstatcache(true, $path);
                            $file = @stat($path);
                            $owner = fstat($lock);
                            if ($file === false || $owner === false || $file['ino'] !== $owner['ino'] || $file['dev'] !== $owner['dev']) {
                                $this->stopping = $lockLost = true;
                                throw new UnexpectedValueException('cgi_lock_lost');
                            }

                            if (hrtime(true) < $nextCheck) {
                                return true;
                            }
                            $nextCheck = hrtime(true) + 2_000_000_000;

                            $current = $this->source($sourceId, allowDisabled: $discoverRule);
                            if (($session && ! $session->current($signature)) || ! hash_equals($signature, SourceRoute::signature($current))) {
                                return false;
                            }
                            SourceRoute::configuredOrigin($current, $discoverRule);

                            return true;
                        },
                        function (string $type, string $body, int $received) use ($session, $source, $sourceId, $signature, $ingestion, $normalizer, $pair, $discoverRule, $sessionStarted, $referenceKey, &$lastHeartbeat, &$heartbeatAt, &$lastError, &$heartbeat, &$counter): void {
                            $fields = $pair->accept($type, $body, $received);
                            if (SnapEventPair::heartbeat($type, $body)) {
                                $session?->heartbeat();
                                $heartbeat = true;
                                $heartbeatAt = time();
                                ListenerStatus::metrics($sourceId, $counter, $heartbeatAt, $lastError);
                                ListenerStatus::store($sourceId, 'connected');
                                if ($lastHeartbeat === null || $this->option('diagnostic') || $source->mode !== 'active') {
                                    $this->metrics($sourceId, $lastHeartbeat === null
                                        ? ['first_heartbeat_ms' => self::ms($received - $sessionStarted)]
                                        : ['heartbeat_interval_ms' => self::ms($received - $lastHeartbeat)]);
                                }
                                $lastHeartbeat = $received;

                                return;
                            }
                            if ($fields === null) {
                                return;
                            }
                            $start = hrtime(true);
                            $message = SnapEvent::normalize($source, $fields, $body, $discoverRule);
                            $metrics = [
                                'parse_extract_ms' => self::ms(hrtime(true) - $start),
                                'binary_complete_ms' => self::ms($received - $sessionStarted),
                                'binary_bytes' => strlen($body),
                            ];
                            $metrics += [
                                'phase' => ($fields['EventBaseInfo.Action'] ?? null) === 'Start' ? 'Start' : 'other',
                                'event_action' => self::action($fields['Action'] ?? null),
                                'object_action' => self::action($fields['Object.Action'] ?? null),
                            ];
                            if ($discoverRule && $message !== null) {
                                $metrics['hardware_rule_id'] = SnapEvent::number($fields['RuleID']);
                            }
                            if ($referenceKey !== null && preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/D', $fields['EventID'] ?? '') === 1) {
                                $metrics['event_ref'] = hash_hmac('sha256', $fields['EventID'], $referenceKey);
                            }
                            if ($message === null) {
                                $counter['filtered']++;
                                $this->metrics($sourceId, $metrics + ['result' => 'filtered']);

                                return;
                            }
                            [$input, $images] = $message;
                            if ($source->mode !== 'active' || $this->option('diagnostic')) {
                                // The diagnostic path exercises strict image validation without touching the event journal.
                                $verifyStarted = hrtime(true);
                                $overview = $normalizer->verify($images->overview ?? '', $source->jpeg_profile);
                                $overviewMs = self::ms(hrtime(true) - $verifyStarted);
                                $target = $images->target === null ? null : $normalizer->verify($images->target, null);
                                if ($session?->report(['code' => $fields['EventBaseInfo.Code'], 'channel' => $source->hardware_channel, 'rule' => $source->hardware_rule_id, 'action' => $metrics['event_action'], 'object' => $metrics['object_action'], 'overview' => [$overview->info['width'], $overview->info['height']], 'target' => $target ? [$target->info['width'], $target->info['height']] : null, 'corrected' => $overview->correctionProfile !== null])) {
                                    $this->stopping = true;
                                }
                                event(new DiagnosticFrame($sourceId, array_intersect_key($fields, array_flip([
                                    'EventBaseInfo.Code', 'EventBaseInfo.Action', 'EventID', 'GroupID', 'Object.ObjectID',
                                    'Action', 'Object.Action', 'Channel', 'RuleID', 'Name', 'RuleName',
                                ])), $images));
                                $counter['corrected'] += (int) ($overview->correctionProfile !== null);
                                $counter['original_target'] += (int) ($target !== null);
                                $this->info(sprintf('Source #%d: event validated, correction=%s, target=%s',
                                    $sourceId, $overview->correctionProfile ?? 'none', $target === null ? 'no' : 'yes'));
                                $this->metrics($sourceId, $metrics + [
                                    'result' => 'diagnostic_valid',
                                    'overview_verify_ms' => $overviewMs,
                                    'verify_ms' => self::ms(hrtime(true) - $verifyStarted),
                                    'overview' => [$overview->info['width'], $overview->info['height']],
                                    'target' => $target === null ? null : [$target->info['width'], $target->info['height']],
                                ]);

                                return;
                            }
                            $ingestStarted = hrtime(true);
                            $result = $ingestion->ingest($sourceId, $input, CarbonImmutable::now(), $source->camera_id, images: $images, cgiConfiguration: $signature);
                            $metrics['ingestion_ms'] = self::ms(hrtime(true) - $ingestStarted);
                            $counter[strtolower($result->name)]++;
                            if (in_array($result, [IngestionResult::Invalid, IngestionResult::Conflict, IngestionResult::Unavailable], true)) {
                                $lastError = 'cgi_' . strtolower($result->name);
                            }
                            if ($result === IngestionResult::Accepted) {
                                $record = $source->observations()->where('request_id', $input['request_id'])->first();
                                $verified = $record?->metadata['cgi_images'] ?? [];
                                $counter['corrected'] += (int) isset($verified['overview_correction']);
                                $counter['original_target'] += (int) ($verified['original_target'] ?? false);
                            }
                            ListenerStatus::metrics($sourceId, $counter, $heartbeatAt, $lastError);
                            $this->metrics($sourceId, $metrics + ['result' => strtolower($result->name)]);
                            if ($result === IngestionResult::Unavailable) {
                                throw new UnexpectedValueException('cgi_ingestion_unavailable');
                            }
                        },
                        $discoverRule,
                        function (int $received, bool $digest) use ($session, $sourceId, $sessionStarted): void {
                            $session?->headers($digest);
                            $this->metrics($sourceId, [
                                'headers_ms' => self::ms($received - $sessionStarted),
                                'digest_challenge' => $digest,
                            ]);
                        },
                    );
                } catch (Throwable $exception) {
                    $reason = $exception instanceof UnexpectedValueException && preg_match('/\A(?:cgi|jpeg)_[a-z_]+\z/D', $exception->getMessage()) === 1
                        ? $exception->getMessage() : 'cgi_unavailable';
                    if (preg_match('/\A(?:jpeg_|cgi_(?:part_|boundary|metadata|image_|code|integer|event_group))/', $reason) === 1) {
                        $counter['malformed']++;
                    }
                    if ($pair->isPending() || in_array($reason, ['cgi_backlog_limit', 'cgi_buffer_limit'], true)) {
                        $counter['dropped']++;
                    }
                    if (! $lockLost) {
                        $lastError = $reason;
                        ListenerStatus::metrics($sourceId, $counter, $heartbeatAt, $lastError);
                        ListenerStatus::store($sourceId, $reason === 'cgi_authentication_failed' ? 'authentication_failed' : 'disconnected');
                    }
                    Log::warning('Dahua CGI subscription ended', [
                        'source_id' => $sourceId,
                        'reason' => $reason,
                        'buffered_data_discarded' => in_array($reason, ['cgi_backlog_limit', 'cgi_buffer_limit'], true),
                    ]);
                    if ($exception instanceof QueryException && $session) {
                        return self::FAILURE;
                    }
                    $session?->failure($reason);
                    if ($reason === 'cgi_authentication_failed') {
                        return self::SUCCESS;
                    }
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

                unset($reason);
                if (! $this->stopping) {
                    $counter['reconnect']++;
                }
                if (! $lockLost) {
                    ListenerStatus::metrics($sourceId, $counter, $heartbeatAt, $lastError);
                }
                $this->metrics($sourceId, ['counters' => $counter]);
                $until = hrtime(true) + ($delay * 1000 + random_int(0, 1000)) * 1_000_000;
                while (! $this->stopping && (! $session || $session->alive()) && hrtime(true) < $until) {
                    usleep(100000);
                }
            }

            return self::SUCCESS;
        } finally {
            if ($ownsLock && ! $lockLost) {
                ListenerStatus::store($sourceId, 'disconnected');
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

    private static function ms(int $ns): float
    {
        return round($ns / 1e6, 3);
    }

    private static function action(?string $value): ?string
    {
        return $value === null || in_array($value, ['Appear', 'Cross', 'Stay', 'Move'], true) ? $value : 'other';
    }

    /** @param array<string, mixed> $data */
    private function metrics(int $sourceId, array $data): void
    {
        $this->line(json_encode(['source_id' => $sourceId] + $data, JSON_THROW_ON_ERROR));
    }
}
