<?php

namespace App\Filament\Widgets;

use App\Models\Camera;
use App\Models\CameraEvent;
use App\Models\Client;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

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
            Stat::make('События', CameraEvent::count()),
            Stat::make('События сегодня', CameraEvent::query()->where('created_at', '>=', today())->count()),
            Stat::make('Ожидают обработки', CameraEvent::query()->where('status', 'pending')->count()),
            Stat::make('Ошибки обработки', CameraEvent::query()->where('status', 'failed')->count()),
        ];
    }
}
