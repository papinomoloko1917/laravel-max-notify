<?php

namespace App\Services\DahuaCgi;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class ManagedSession
{
    private string $signature = '';

    private ?int $until = null;

    private bool $first = false;

    private bool $digest = false;

    private ?int $heartbeat = null;

    public function __construct(private readonly int $id, private readonly int $revision, private readonly int $parent, private readonly bool $diagnostic) {}

    public function alive(): bool
    {
        return posix_getppid() === $this->parent && (! $this->until || time() < $this->until);
    }

    public function current(string $signature): bool
    {
        $row = DB::table('listener_controls')->where('source_id', $this->id)->where('revision', $this->revision)->where('desired', 'running')->first();
        if (! $row || $row->signature !== $signature || $this->diagnostic !== ($row->until_at !== null) || $row->state === 'authentication_failed') {
            return false;
        }
        $this->signature = $signature;
        $this->until = $row->until_at;
        $this->first = $row->first_only;

        return $this->alive();
    }

    public function headers(bool $digest): void
    {
        $this->digest = $digest;
        $this->heartbeat = null;
        if ($this->diagnostic) {
            $this->report([]);
        }
    }

    public function checkDeadline(int $start): void
    {
        if (hrtime(true) - max($start, $this->heartbeat ?? 0) > 20_000_000_000) {
            throw new \UnexpectedValueException('cgi_heartbeat_timeout');
        }
    }

    public function heartbeat(): void
    {
        $first = $this->heartbeat === null;
        $this->heartbeat = hrtime(true);
        if (! $first) {
            return;
        }
        $this->save(['connected_at' => time(), 'failures' => 0]);
        if ($this->diagnostic) {
            $this->report([]);
        }
    }

    /** @param array<string,mixed> $fields */
    public function report(array $fields): bool
    {
        $done = $this->first && isset($fields['overview']);
        $this->save(['report' => json_encode(['digest' => $this->digest, 'heartbeat' => $this->heartbeat !== null] + $fields, JSON_THROW_ON_ERROR)] + ($done ? ['desired' => 'stopped', 'until_at' => null, 'state' => 'stopping'] : []));

        return $done;
    }

    public function failure(string $reason): void
    {
        $auth = $reason === 'cgi_authentication_failed';
        if ($auth) {
            // Keep the rejection across a simultaneous loss of the control database.
            Storage::disk('local')->put("dahua-listener/{$this->id}.denied", $this->revision . ':' . $this->signature);
        }
        $this->save(['error' => $reason] + ($auth ? ['state' => 'authentication_failed'] : []));
    }

    public static function blocked(int $id, int $revision, string $signature): bool
    {
        $path = Storage::disk('local')->path("dahua-listener/$id.denied");

        return is_file($path) && ! is_link($path) && @file_get_contents($path, false, null, 0, 100) === $revision . ':' . $signature;
    }

    /** @param array<string,mixed> $fields */
    private function save(array $fields): void
    {
        DB::transaction(function () use ($fields) {
            if (! ListenerControl::update($this->id, $this->revision, $fields)) {
                throw new \UnexpectedValueException('cgi_source_disabled');
            }
            if (isset($fields['state'])) {
                DB::table('listener_commands')->where('source_id', $this->id)->where('revision', $this->revision)
                    ->whereIn('result', ListenerControl::PENDING)->update(['result' => $fields['state'] === 'stopping' ? 'completed' : $fields['state']]);
            }
        });
    }
}
