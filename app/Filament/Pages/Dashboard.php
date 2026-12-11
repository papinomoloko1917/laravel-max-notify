<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\LatestCameraEvents;
use App\Filament\Widgets\OverviewStats;
use Filament\Pages\Dashboard as BaseDashboard;

class Dashboard extends BaseDashboard
{
    protected static ?string $title = 'Обзор';

    public function getWidgets(): array
    {
        return [
            OverviewStats::class,
            LatestCameraEvents::class,
        ];
    }
}
