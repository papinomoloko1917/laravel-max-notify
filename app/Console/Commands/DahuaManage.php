<?php

namespace App\Console\Commands;

use App\Models\CameraEventSource;
use App\Services\DahuaCgi\ListenerControl;
use App\Services\DahuaCgi\ListenerStatus;
use App\Services\DahuaCgi\ManagedSession;
use App\Services\DahuaCgi\SourceRoute;
use App\Services\ProcessPulse;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Throwable;

final class DahuaManage extends Command
{
    protected $signature = 'dahua:manage {--health}';

    protected $description = 'Supervise explicitly requested CGI listeners';

    private bool $shutdown = false;

    /** @var array<int,array{process:Process,revision:int,signature:string}> */
    private array $children = [];

    private int $limit;

    public function handle(ListenerControl $control): int
    {
        if ($this->option('health')) {
            return ProcessPulse::status('manager', 30)[0] === 'ok' ? 0 : 1;
        }
        $this->limit = max(1, min(64, (int) config('services.dahua.max_listeners', 4)));
        $disk = Storage::disk('local');
        $disk->makeDirectory('dahua-listener');
        $path = $disk->path('dahua-listener/manager.lock');
        $lock = is_link($path) ? false : @fopen($path, 'ce');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            return self::FAILURE;
        }
        $this->trap([SIGTERM, SIGINT], function () {
            $this->shutdown = true;
        });
        try {
            while (! $this->shutdown) {
                try {
                    clearstatcache(true, $path);
                    if (@fileinode($path) !== (fstat($lock)['ino'] ?? null)) {
                        return self::FAILURE;
                    }
                    $this->tick($control);
                    ProcessPulse::beat('manager');
                } catch (Throwable $e) {
                    $this->warn('Control loop unavailable: ' . class_basename($e));
                    $this->stopAll();
                    DB::purge();
                    for ($i = 0; $i < 30 && ! $this->shutdown; $i++) {
                        usleep(100000);
                    }
                }
                for ($i = 0; $i < 20 && ! $this->shutdown; $i++) {
                    usleep(100000);
                }
            }
        } finally {
            $this->stopAll();
            $disk->delete(['monitor-manager', 'dahua-listener/manager.json']);
            fclose($lock);
        }

        return self::SUCCESS;
    }

    private function stopAll(): void
    {
        foreach ($this->children as $child) {
            try {
                if ($child['process']->isRunning()) {
                    $child['process']->signal(SIGTERM);
                }
            } catch (Throwable) {
            }
        }
        $deadline = microtime(true) + 6;
        foreach ($this->children as $child) {
            $child['process']->stop(max(0, $deadline - microtime(true)));
        }
        $this->children = [];
    }

    private function tick(ListenerControl $control): void
    {
        $rows = DB::table('listener_controls')->where('desired', 'running')->orWhere('state', '!=', 'stopped')->orderBy('source_id')->get()->keyBy('source_id');
        $sources = CameraEventSource::with(['camera.rules', 'dahuaDevice'])->whereIn('id', $rows->keys())->get()->keyBy('id');
        foreach ($this->children as $id => $child) {
            $r = $rows->get($id);
            $s = $sources->get($id);
            $proc = $child['process'];
            if (! $r || ! $s || $r->desired !== 'running' || $r->revision !== $child['revision'] || ($r->until_at && time() >= $r->until_at) || $child['signature'] !== SourceRoute::signature($s) || ! $control->valid($s, (bool) $r->until_at) || $r->state === 'authentication_failed') {
                $proc->stop(2);
                unset($this->children[$id]);
            } elseif (! $proc->isRunning()) {
                unset($this->children[$id]);
                $this->backoff($r);
                $rows->forget($id);
            }
        }
        foreach ($rows as $id => $row) {
            if ($this->shutdown) {
                break;
            }
            $source = $sources->get($id);
            if (! $source) {
                continue;
            }
            if ($row->desired === 'stopped' || ($row->until_at && time() >= $row->until_at)) {
                $this->transition($row, 'stopped', ['desired' => 'stopped', 'until_at' => null, 'next_at' => null, 'started_at' => null]);

                continue;
            }
            $signature = SourceRoute::signature($source);
            $changed = $signature !== $row->signature;
            if (! $changed && ($row->state === 'authentication_failed' || ManagedSession::blocked($id, $row->revision, $signature))) {
                $this->transition($row, 'authentication_failed', ['error' => 'cgi_authentication_failed', 'started_at' => null]);

                continue;
            }
            if (! $control->valid($source, (bool) $row->until_at)) {
                $this->transition($row, 'configuration_error', ['error' => 'cgi_configuration', 'signature' => $signature, 'started_at' => null]);

                continue;
            }
            if (isset($this->children[$id])) {
                $state = ListenerStatus::read($id);
                if ($state === 'connected') {
                    $this->transition($row, 'connected');
                } elseif ($state === 'disconnected') {
                    $this->transition($row, 'reconnecting');
                } elseif ($state === 'connecting') {
                    $this->transition($row, 'connecting');
                }

                continue;
            }
            if (! $changed && $row->next_at > time()) {
                continue;
            }
            if (ListenerStatus::hasOwner($id)) {
                $this->transition($row, 'external', ['started_at' => null]);

                continue;
            }
            if (count($this->children) >= $this->limit) {
                $this->transition($row, 'waiting', ['started_at' => null]);

                continue;
            }
            if (! $this->transition($row, 'starting', ['signature' => $signature, 'started_at' => time(), 'next_at' => null, 'error' => null])) {
                continue;
            }
            $row->state = 'starting';
            $args = [PHP_BINARY, '-d', 'memory_limit=192M', base_path('artisan'), 'dahua:listen', (string) $id, '--managed=' . $row->revision, '--parent=' . getmypid()];
            if ($row->until_at) {
                $args[] = '--diagnostic';
            }
            $process = new Process($args, base_path(), null, null, null);
            $process->disableOutput();
            try {
                $process->start();
            } catch (Throwable) {
                $this->backoff($row);

                continue;
            }
            $this->children[$id] = ['process' => $process, 'revision' => $row->revision, 'signature' => $signature];
        }
        $rss = 0;
        foreach ($this->children as $child) {
            $pid = $child['process']->getPid();
            if (! $pid || ! preg_match('/VmRSS:\s+(\d+)/', (string) @file_get_contents("/proc/$pid/status"), $match)) {
                $rss = null;
                break;
            }
            $rss += (int) $match[1];
        }
        $path = Storage::disk('local')->path('dahua-listener/manager.json');
        if (! is_link($path . '.part') && file_put_contents($path . '.part', json_encode(['count' => count($this->children), 'rss' => $rss, 'limit' => $this->limit], JSON_THROW_ON_ERROR), LOCK_EX) !== false) {
            rename($path . '.part', $path);
        }
    }

    private function backoff(\stdClass $row): void
    {
        $delay = min(300, 2 ** min(8, $row->failures + 1) + random_int(0, 5));
        $this->transition($row, 'backoff', ['next_at' => time() + $delay, 'started_at' => null, 'failures' => $row->failures + 1, 'crashes' => $row->crashes + 1, 'error' => 'child_exit']);
    }

    /** @param array<string,mixed> $values */
    private function transition(\stdClass $row, string $state, array $values = []): bool
    {
        if ($state !== 'starting' && $row->state === $state && $row->applied === $row->revision && (! isset($values['signature']) || $values['signature'] === $row->signature)) {
            return true;
        }

        return DB::transaction(function () use ($row, $state, $values) {
            $ok = DB::table('listener_controls')->where('source_id', $row->source_id)->where('revision', $row->revision)->where('state', $row->state)->update($values + ['state' => $state, 'applied' => $row->revision]);
            if ($ok) {
                DB::table('listener_commands')->where('source_id', $row->source_id)->where('revision', $row->revision)->whereIn('result', ListenerControl::PENDING)->update(['result' => $state]);
            }

            return (bool) $ok;
        });
    }
}
