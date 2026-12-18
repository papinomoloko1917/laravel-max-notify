<?php

namespace App\Filament\Widgets;

use App\Models\Camera;
use App\Models\CameraEvent;
use App\Models\Client;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;

class OverviewStats extends StatsOverviewWidget
{
    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected function getStats(): array
    {
        return [
            Stat::make('Камеры', Camera::count())
                ->description('Активные · ' . Camera::query()->where('is_active', true)->count()),
            Stat::make('Клиенты MAX', Client::count()),
            Stat::make('События', CameraEvent::count())
                ->description('Обработано · ' . CameraEvent::where('status', 'completed')->count()
                    . ' · Пропущено · ' . CameraEvent::where('status', 'skipped')->count()),
            Stat::make('События сегодня', CameraEvent::query()->where('created_at', '>=', today())->count()),
            Stat::make('Ожидают обработки', CameraEvent::query()->where('status', 'pending')->count())
                ->description('Задания в очереди · ' . DB::connection(config('queue.connections.database.connection'))
                    ->table(config('queue.connections.database.table'))->count()),
            Stat::make('Ошибки обработки', CameraEvent::query()->where('status', 'failed')->count())
                ->description('Неудачные задания · ' . DB::connection(config('queue.failed.database'))
                    ->table(config('queue.failed.table'))->count()),
        ];
    }
}
