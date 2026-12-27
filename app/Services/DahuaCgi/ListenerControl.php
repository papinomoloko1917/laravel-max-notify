<?php

namespace App\Services\DahuaCgi;

use App\Models\CameraEventSource;
use Illuminate\Support\Facades\DB;
use Throwable;

final readonly class ListenerControl
{
    public const PENDING = ['queued', 'starting', 'connecting', 'waiting', 'external', 'reconnecting'];

    public function __construct(private SourceRoute $route) {}

    public function valid(CameraEventSource $source, bool $diagnostic): bool
    {
        try {
            if (! $source->camera?->is_active || ! in_array($source->mode, $diagnostic ? ['active', 'diagnostic'] : ['active'], true)) {
                return false;
            }
            $this->route->checkConfiguration($source);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function request(int $id, ListenerAction $action, int $operator, int $version, int $minutes = 3, bool $first = true): string
    {
        return DB::transaction(function () use ($id, $action, $operator, $version, $minutes, $first) {
            $source = CameraEventSource::with(['camera', 'dahuaDevice'])->where('transport', 'cgi')->lockForUpdate()->findOrFail($id);
            $row = DB::table('listener_controls')->where('source_id', $id)->lockForUpdate()->first();
            $rev = (int) ($row->revision ?? 0);
            $previous = ($row->until_at ?? null) ? 'diagnostic' : ($row->desired ?? 'stopped');
            $requested = match ($action) {
                ListenerAction::Diagnose => 'diagnostic',
                ListenerAction::Check => $previous,
                ListenerAction::Stop, ListenerAction::End => 'stopped',
                default => 'running',
            };
            $diag = $requested === 'diagnostic';
            $result = match (true) {
                $rev !== $version => 'stale_command',
                $action === ListenerAction::Check => $this->valid($source, true) ? 'valid' : 'configuration_error',
                $action === ListenerAction::End && $previous !== 'diagnostic' => 'conflict',
                $action === ListenerAction::Stop && $previous !== 'running' => 'conflict',
                $action === ListenerAction::Restart && $previous !== 'running' => 'conflict',
                in_array($action, [ListenerAction::Start, ListenerAction::Diagnose], true) && ($previous !== 'stopped' || ListenerStatus::hasOwner($id)) => 'busy',
                $diag && ! in_array($minutes, [1, 3, 5, 10], true) => 'invalid_duration',
                $requested !== 'stopped' && ! $this->valid($source, $diag) => 'configuration_error',
                default => 'queued'
            };
            if ($result === 'queued') {
                $now = now();
                DB::table('listener_commands')->where('source_id', $id)->whereIn('result', self::PENDING)->update(['result' => 'superseded']);
                DB::table('listener_controls')->updateOrInsert(['source_id' => $id], [
                    'revision' => ++$rev, 'desired' => $requested === 'stopped' ? 'stopped' : 'running', 'operator_id' => $operator,
                    'until_at' => $diag ? time() + $minutes * 60 : null, 'first_only' => $diag && $first, 'state' => $requested === 'stopped' ? 'stopping' : 'starting',
                    'error' => null, 'next_at' => null, 'failures' => 0, 'signature' => SourceRoute::signature($source), 'report' => null, 'created_at' => $row->created_at ?? $now, 'updated_at' => $now]);
            }
            DB::table('listener_commands')->insert(compact('previous', 'requested', 'result') + ['action' => $action->value, 'operator_id' => $operator, 'source_id' => $id, 'revision' => $rev]);

            return $result;
        });
    }

    /** @param array<string,mixed> $values */
    public static function update(int $id, int $revision, array $values): bool
    {
        return DB::table('listener_controls')->where('source_id', $id)->where('revision', $revision)->update($values) > 0;
    }
}
