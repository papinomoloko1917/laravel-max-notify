<?php

namespace App\Services;

use App\Models\Camera;
use App\Models\CameraEvent;
use App\Models\CameraEventSource;
use App\Models\Client;
use App\Services\DahuaCgi\ListenerControl;
use App\Services\DahuaCgi\SourceRoute;
use App\Services\MaxDelivery\DeliveryLedger;
use DomainException;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

final class CameraOperations
{
    /** Snapshot the concrete selection at modal open. Never repeat a filter to expand it.
     * @param  list<int>  $ids
     */
    public static function stamp(array $ids): string
    {
        return hash('sha256', serialize([
            DB::table('cameras')->whereIn('id', $ids)->orderBy('id')->selectRaw('id, xmin::text as version')->get()->all(),
            DB::table('camera_client')->whereIn('camera_id', $ids)->orderBy('id')->pluck('id')->all(),
            DB::table('camera_event_sources')->whereIn('camera_id', $ids)->orderBy('id')->selectRaw('id, xmin::text as version')->get()->all(),
        ]));
    }

    /** @param list<int> $ids
     * @param  list<int>  $clients
     */
    public function apply(string $operation, array $ids, string $stamp, array $clients = [], bool $confirmAll = false): void
    {
        abort_unless(auth()->check(), 403);
        if (! $ids || ! in_array($operation, ['enable', 'disable', 'delete', 'add', 'remove', 'replace'], true)) {
            throw new DomainException('Выберите камеры.');
        }
        DB::transaction(function () use ($operation, $ids, $stamp, $clients, $confirmAll) {
            if ($operation === 'delete') {
                // Serialize the last-camera check even for two disjoint concurrent selections.
                DB::select('SELECT pg_advisory_xact_lock(741, 1)');
            }
            $cameras = Camera::whereKey($ids)->orderBy('id')->lockForUpdate()->get();
            $sources = CameraEventSource::whereIn('camera_id', $ids)->orderBy('id')->lockForUpdate()->get();
            DB::table('camera_client')->whereIn('camera_id', $ids)->orderBy('id')->lockForUpdate()->get();
            if (count($ids) !== $cameras->count() || ! hash_equals(self::stamp($ids), $stamp)) {
                throw new DomainException('Список изменился. Обновите страницу и выберите камеры заново.');
            }
            if ($operation === 'delete' && ! $confirmAll && Camera::count() === count($ids)) {
                throw new DomainException('Подтвердите удаление всех камер приложения.');
            }
            if (in_array($operation, ['add', 'remove', 'replace'], true)) {
                $valid = Client::whereKey($clients)->when($operation !== 'remove', fn ($q) => $q->where('is_active', true))->orderBy('id')->sharedLock()->pluck('id')->all();
                if (! $clients || count($valid) !== count($clients)) {
                    throw new DomainException('Выберите доступных получателей.');
                }
            }
            if ($operation === 'enable') {
                $cameras->load(['dahuaDevice', 'eventSources.dahuaDevice', 'rules'])->loadCount(['clients' => fn ($q) => $q->where('clients.is_active', true)]);
                if (app(MaxBotToken::class)->identity() === 'missing') {
                    throw new DomainException('Подключите бота в настройках MAX.');
                }
                foreach ($cameras as $camera) {
                    $this->check($camera);
                }
            }
            if (in_array($operation, ['disable', 'delete'], true)) {
                $this->stop(array_values(array_map('intval', $sources->modelKeys())));
            }
            if ($operation === 'delete') {
                $this->cancel($ids);
                // Foreign keys keep the event, observation, JPEG and delivery history.
                Camera::whereKey($ids)->delete();
            } elseif (in_array($operation, ['enable', 'disable'], true)) {
                Camera::whereKey($ids)->update(['is_active' => $operation === 'enable']);
            } else {
                foreach ($cameras as $camera) {
                    $links = $camera->clients();
                    if ($operation === 'remove') {
                        $links->detach($clients);

                        continue;
                    }
                    $existing = $links->allRelatedIds()->all();
                    if ($operation === 'replace') {
                        $links->detach(array_diff($existing, $clients));
                    }
                    $links->attach(array_diff($clients, $existing));
                }
            }
            DB::table('camera_operations')->insert(['operator_id' => auth()->id(), 'operation' => $operation, 'camera_ids' => json_encode($ids, JSON_THROW_ON_ERROR), 'client_ids' => json_encode($clients, JSON_THROW_ON_ERROR)]);
        });
    }

    private function check(Camera $camera): void
    {
        $prefix = $camera->name . ' — ';
        if (! $camera->getAttribute('clients_count')) {
            throw new DomainException($prefix . 'выберите получателей.');
        }
        $source = $camera->eventSources->firstWhere('mode', 'active');
        if (! $source?->is_active) {
            throw new DomainException($prefix . 'выберите источник событий.');
        }
        try {
            if ($source->transport === 'cgi') {
                $source->setRelation('camera', $camera);
                app(SourceRoute::class)->checkConfiguration($source);
            } else {
                $device = $camera->dahuaDevice ?? $camera;
                if ($source->transport !== 'legacy_webhook' || ! $camera->channel || ($camera->dahuaDevice && ! $device->is_active) || ! filled($device->snapshot_username) || ! filled($device->snapshot_password) || ! filled($camera->webhook_token)) {
                    throw new UnexpectedValueException;
                }
                app(DahuaNetworkPolicy::class)->check((string) $device->snapshot_base_url, resolve: false);
            }
        } catch (UnexpectedValueException) {
            throw new DomainException($prefix . 'проверьте устройство, канал и настройки событий.');
        }
    }

    /** @param list<int> $sources */
    private function stop(array $sources): void
    {
        $controls = DB::table('listener_controls')->whereIn('source_id', $sources)->where('desired', 'running')->lockForUpdate()->get();
        foreach ($controls as $control) {
            DB::table('listener_commands')->where('source_id', $control->source_id)->whereIn('result', ListenerControl::PENDING)->update(['result' => 'superseded']);
            ListenerControl::update($control->source_id, $control->revision, ['desired' => 'stopped', 'revision' => $control->revision + 1, 'operator_id' => auth()->id(), 'state' => 'stopping', 'until_at' => null, 'next_at' => null, 'updated_at' => now()]);
        }
    }

    /** @param list<int> $ids */
    private function cancel(array $ids): void
    {
        foreach (CameraEvent::whereIn('camera_id', $ids)->where('status', 'pending')->orderBy('id')->lockForUpdate()->get() as $event) {
            if ($event->ingestion_status === 'capturing') {
                $event->update(['ingestion_status' => 'failed', 'status' => 'failed', 'processed_at' => now(), 'failure_type' => 'camera_missing']);

                continue;
            }
            $event->deliveries()->whereIn('status', ['pending', 'preparing', 'retry'])->update(['status' => 'cancelled', 'error_code' => 'camera_missing', 'next_attempt_at' => null]);
            // A POST already authorised at the sending boundary cannot be revoked.
            $event->deliveries()->where('status', 'sending')->update(['status' => 'unknown', 'error_code' => 'worker_interrupted']);
            if (! $event->uses_image_archive) {
                // A pre-archive job may already have passed the send boundary.
                $event->forceFill(['status' => $event->delivery_owner ? 'failed' : 'skipped', 'failure_type' => $event->delivery_owner ? 'legacy_progress_unknown' : 'camera_missing', 'processed_at' => now(), 'delivery_owner' => null])->save();

                continue;
            }
            DeliveryLedger::finish($event);
        }
    }
}
