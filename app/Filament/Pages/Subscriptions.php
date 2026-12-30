<?php

namespace App\Filament\Pages;

use App\Models\CameraEventSource;
use App\Services\DahuaCgi\ListenerAction;
use App\Services\DahuaCgi\ListenerControl;
use App\Services\DahuaCgi\ListenerStatus;
use App\Services\ProcessPulse;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;

class Subscriptions extends Page
{
    protected static string|\UnitEnum|null $navigationGroup = 'Дополнительно';

    protected static ?string $title = 'Подписки Dahua';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-signal';

    protected string $view = 'filament.subscriptions';

    #[Url]
    public int $camera = 0;

    #[Url]
    public int $device = 0;

    public int $minutes = 3;

    public bool $first = true;

    public string $notice = '';

    public function command(int $id, string $operation, int $revision, ListenerControl $control): void
    {
        $action = ListenerAction::tryFrom($operation);
        abort_unless($action && auth()->check(), 403);
        $result = $control->request($id, $action, (int) auth()->id(), $revision, $this->minutes, $this->first);
        $this->notice = "№$id · " . match ($result) {
            'queued' => 'Запрос записан. Ожидается подтверждение менеджера.',
            'valid' => 'Настройки и сетевая политика проверены без подключения.',
            'configuration_error' => 'Проверьте режим маршрута, камеру, правило, устройство и разрешённые сети.',
            'busy' => 'Источник уже занят. Перед диагностикой отдельно остановите рабочую подписку.',
            default => 'Команда отклонена. Проверьте текущее состояние и длительность.'
        };
    }

    protected function getViewData(): array
    {
        $controls = DB::table('listener_controls')->get()->keyBy('source_id');
        $sources = CameraEventSource::with(['camera', 'dahuaDevice', 'latestObservation'])->where('transport', 'cgi')
            ->when($this->camera, fn ($q) => $q->where('camera_id', $this->camera))
            ->when($this->device, fn ($q) => $q->where('dahua_device_id', $this->device))->orderBy('id')->get();
        $rows = [];
        foreach ($sources as $s) {
            $c = $controls->get($s->id);
            $metrics = ListenerStatus::summary($s->id);
            $actual = $metrics['state'];
            $owner = ListenerStatus::hasOwner($s->id);
            if ($c) {
                if (in_array($c->state, ['starting', 'stopping', 'waiting', 'configuration_error', 'authentication_failed', 'backoff', 'external'], true)) {
                    $actual = $c->state;
                } elseif (! $owner && $c->state === 'stopped') {
                    $actual = 'stopped';
                } elseif (! $owner && $c->desired === 'running') {
                    $actual = 'stale';
                } elseif ($actual === 'disconnected' && $c->state === 'reconnecting') {
                    $actual = 'reconnecting';
                }
            }
            $rows[] = compact('s', 'c', 'actual', 'metrics', 'owner') + ['report' => json_decode($c->report ?? '{}', true)];
        }

        return ['rows' => $rows, 'pulse' => ProcessPulse::status('manager', 30)];
    }
}
