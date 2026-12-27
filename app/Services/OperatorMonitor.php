<?php

namespace App\Services;

use App\Models\Camera;
use App\Models\CameraEventSource;
use App\Models\MaxBotSetting;
use App\Services\DahuaCgi\ListenerStatus;
use App\Services\DahuaCgi\SourceRoute;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class OperatorMonitor
{
    public const PERIODS = ['today' => 'Сегодня', 'day' => '24 часа', 'week' => '7 дней', 'month' => '30 дней'];

    /** @return array<string,mixed> */
    public function history(string $period): array
    {
        $now = now();
        $from = match ($period) {
            'day' => $now->copy()->subSeconds(86400),
            'week' => $now->copy()->startOfDay()->subDays(6),
            'month' => $now->copy()->startOfDay()->subDays(29),
            default => $now->copy()->startOfDay(),
        };
        $hourly = in_array($period, ['today', 'day'], true);
        $format = $hourly ? 'd.m H:00' : 'd.m';
        $unit = $hourly ? 'hour' : 'day';
        $bucket = "date_trunc('$unit',created_at)";
        $base = DB::table('camera_events')->whereBetween('created_at', [$from, $now]);
        $events = (clone $base)->selectRaw("$bucket as slot,count(*) as n")->groupBy('slot')->pluck('n', 'slot');
        $top = (clone $base)->selectRaw('camera_id,(select name from cameras where cameras.id=camera_events.camera_id) as name,count(*) as n')->whereNotNull('camera_id')->groupBy('camera_id')->orderByDesc('n')->limit(6)->get()->map(fn ($row) => (array) $row)->all();
        $bucket = "date_trunc('$unit',e.created_at)";
        $deliveries = DB::table('max_deliveries as d')->join('camera_events as e', 'e.id', '=', 'd.camera_event_id')->whereBetween('e.created_at', [$from, $now])
            ->selectRaw("$bucket as slot,count(*) filter(where d.status='sent') as sent,count(*) filter(where d.status='failed') as failed, avg(delivered_at - extract(epoch from (e.created_at at time zone ?))) filter(where d.status='sent') as lag", [config('app.timezone')])->groupBy('slot')->get()->keyBy('slot');
        $series = [];
        for ($at = $from->copy()->startOfHour(); $at <= $now; $at = $at->copy()->addUnit($unit)) {
            $key = $at->toDateTimeString();
            $row = $deliveries->get($key);
            $series[] = ['time' => $at->format($format), 'events' => $events[$key] ?? 0, 'sent' => $row->sent ?? 0, 'failed' => $row->failed ?? 0, 'lag' => isset($row->lag) && $row->lag >= 0 ? round((float) $row->lag, 1) : null];
        }

        return compact('series', 'top') + ['asOf' => $now->format('H:i:s')];
    }

    /** @return array<string,mixed> */
    public function totals(): array
    {
        $now = now();
        $events = DB::table('camera_events')->selectRaw("count(*) total,count(*) filter(where created_at>=?) today,count(*) filter(where created_at>=?) recent,count(*) filter(where status='pending') pending,count(*) filter(where status='completed') completed,count(*) filter(where status='failed') failed,count(*) filter(where status='skipped') skipped", [$now->copy()->startOfDay(), $now->copy()->subSeconds(86400)])->first();
        $events = (array) $events;
        $counts = DB::table('max_deliveries')->selectRaw('status,count(*) n,extract(epoch from min(created_at)::timestamptz) oldest,max(updated_at) latest,max(delivered_at) last_sent,count(*) filter(where next_attempt_at>?) future', [$now->timestamp])->groupBy('status')->get()->keyBy('status');
        $delivery = $counts->pluck('n', 'status')->all();
        $waiting = $counts->only(['pending', 'retry', 'preparing', 'sending']);
        $oldest = $waiting->min('oldest');
        $since = $oldest ? now()->setTimestamp((int) $oldest)->diffForHumans() : null;
        $future = $counts->get('retry')->future ?? 0;
        $last = $counts->get('sent')->last_sent ?? null;
        $pending = $waiting->sum('n');
        $botId = MaxBotSetting::whereKey(MaxBotSetting::CURRENT_ID)->whereNotNull('token')->value('bot_user_id');
        $bot = $botId !== null || filled(config('services.max.token'));
        $confirmed = $botId && $last && $last <= time() && $last >= time() - 900 && DB::table('max_deliveries as d')->join('camera_events as e', 'e.id', '=', 'd.camera_event_id')->where('d.delivered_at', $last)->where('e.delivery_bot', 'bot:' . $botId)->exists();
        $recent = $counts->only(['retry', 'failed', 'unknown'])->max('latest');
        $api = $recent !== null && $recent >= $now->copy()->subMinutes(15)->toDateTimeString();

        return compact('delivery', 'events', 'since', 'pending', 'future', 'last', 'bot', 'api', 'confirmed');
    }

    /** @return array<string,mixed> */
    public function overview(): array
    {
        $issues = [];
        $sources = [];
        $network = app(DahuaNetworkPolicy::class);
        $clients = DB::table('clients')->where('is_active', true)->count();
        $devices = DB::table('dahua_devices')->selectRaw('count(*) total,count(*) filter(where is_active) active')->first();
        $cameras = Camera::with(['dahuaDevice', 'rules', 'eventSources' => fn ($q) => $q->with(['dahuaDevice', 'latestObservation'])])->withCount(['clients' => fn ($q) => $q->where('clients.is_active', true)])->get();
        $active = $cameras->where('is_active', true)->count();
        $total = $cameras->count();
        foreach ($cameras as $camera) {
            $problems = [];
            $cgi = false;
            foreach ($camera->eventSources as $source) {
                if ($source->transport !== 'cgi') {
                    continue;
                }
                $summary = ListenerStatus::summary($source->id);
                if ($source->mode !== 'disabled') {
                    try {
                        $source->setRelation('camera', $camera);
                        app(SourceRoute::class)->checkConfiguration($source);
                        $cgi = $cgi || $source->mode === 'active';
                    } catch (Throwable) {
                        $problems[] = 'Проверьте настройки CGI';
                    }
                    if ($summary['state'] !== 'connected') {
                        $problems[] = $summary['state'] === 'authentication_failed' ? 'Ошибка авторизации Dahua' : 'Нет свежего heartbeat CGI';
                    }
                }
                $sources[] = $summary + ['camera' => $camera->name, 'id' => $camera->id, 'device' => $source->dahuaDevice?->name, 'channel' => $source->source_channel, 'mode' => $source->mode, 'origin' => CameraEventSource::ANALYTICS_ORIGINS[$source->analytics_origin], 'event' => $source->latestObservation?->received_at?->format('d.m H:i:s')];
            }
            if ($camera->is_active) {
                if (! $camera->clients_count) {
                    $problems[] = 'Нет активных получателей';
                }
                if (! $camera->dahua_device_id && $cgi) {
                    $problems[] = 'Камера без устройства';
                }
                if (! $cgi) {
                    $link = $camera->dahuaDevice ?? $camera;
                    try {
                        if (! $link->is_active || ! $camera->channel || ! filled($link->snapshot_username) || ! filled($link->snapshot_password)) {
                            throw new \UnexpectedValueException;
                        }
                        $network->check($link->snapshot_base_url, resolve: false);
                    } catch (Throwable) {
                        $problems[] = $camera->dahua_device_id ? 'Проверьте источник снимков' : 'Нет устройства и корректного legacy-снимка';
                    }
                }
            }
            if ($problems) {
                $issues[$camera->id] = $camera->name . ' · ' . implode(' · ', array_unique($problems));
            }
        }

        return compact('total', 'active', 'devices', 'clients', 'sources', 'issues');
    }

    /** @return array<string,mixed> */
    public function read(string $period, bool $refresh): array
    {
        $period = array_key_exists($period, self::PERIODS) ? $period : 'today';
        $key = 'monitor:v2:' . $period . ':' . today()->toDateString();
        if ($refresh) {
            Cache::forget($key);
            Cache::forget('monitor:v2:totals');
        }
        $stats = Cache::remember('monitor:v2:totals', 15, fn () => $this->totals());
        $history = Cache::remember($key, 180, fn () => $this->history($period));
        $stats['events'] = (object) $stats['events'];
        $queue = DB::table(config('queue.connections.database.table'))->selectRaw('count(*) n,min(available_at) oldest')->first();
        $jobs = (int) $queue->n;
        $backlog = $jobs >= 100 || ($jobs && $queue->oldest <= time() - 300);
        $failed = DB::table(config('queue.failed.table'))->count();
        $path = Storage::disk('local')->path('');
        $space = @disk_free_space($path);
        $disk = $space === false ? 'unknown' : ($space < 1073741824 ? 'warning' : 'ok');
        $storage = is_dir($path) && is_readable($path) && is_writable($path);
        $overview = $this->overview();
        /** @var list<array<string,mixed>> $sourceRows */
        $sourceRows = $overview['sources'];
        $rows = collect($sourceRows);
        $online = $rows->where('state', 'connected')->count();
        $errors = $rows->whereIn('state', ['authentication_failed', 'disconnected', 'stale', 'stopped'])->count();
        $expected = $rows->where('mode', '!=', 'disabled');
        $cgi = $expected->isEmpty() ? 'disabled' : ($expected->every(fn ($r) => $r['state'] === 'connected') ? 'ok' : 'warning');
        $apiStatus = match (true) {
            ! $stats['bot'] => 'disabled',
            $stats['api'] => 'warning',
            (bool) $stats['confirmed'] => 'ok',
            $stats['last'] && $stats['last'] < time() - 900 => 'stale',
            default => 'unknown',
        };
        $managed = DB::table('listener_controls')->selectRaw("count(*) filter(where desired='running') expected,count(*) filter(where state in ('authentication_failed','configuration_error','backoff')) faults,coalesce(sum(crashes),0) crashes")->first();
        [$managerState,$managerAt] = ProcessPulse::status('manager', 30);
        $snapshot = json_decode((string) Storage::disk('local')->get('dahua-listener/manager.json'), true);
        $running = $managerState === 'ok' ? (int) ($snapshot['count'] ?? 0) : '—';
        $rss = $managerState === 'ok' && isset($snapshot['rss']) ? round($snapshot['rss'] / 1024) . ' МиБ' : '—';
        $components = [
            'Менеджер CGI' => [! $managed->expected && $managerState === 'unknown' ? 'disabled' : $managerState, "$managerAt · Запрошено $managed->expected · Процессов $running · Ошибок $managed->faults · Аварий $managed->crashes · RSS $rss"],
            'Laravel' => ['ok', 'Запрос выполнен'],
            'PostgreSQL' => ['ok', 'Запросы выполнены'],
            'Очередь БД' => [$failed || $backlog ? 'warning' : (config('queue.default') === 'database' ? 'ok' : 'disabled'), "$jobs заданий · $failed ошибок"],
            'Worker' => ProcessPulse::status('worker', 120),
            'Scheduler' => ProcessPulse::status('scheduler', 150),
            'Dahua CGI' => [$cgi, "Подключено · $online"],
            'MAX Bot API' => [$apiStatus, ! $stats['bot'] ? 'Бот не настроен' : ($stats['api'] ? 'Проверьте доставки' : 'По истории отправок')],
            'Приватный архив' => [$storage ? 'ok' : 'error', $storage ? 'Чтение и запись' : 'Нет доступа'],
            'Диск' => [$disk, $space === false ? '—' : round($space / 1073741824, 1) . ' ГиБ свободно'],
        ];

        return $overview + $stats + $history + compact('backlog', 'jobs', 'failed', 'components', 'online', 'errors');
    }
}
