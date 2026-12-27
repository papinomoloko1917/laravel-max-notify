<?php

namespace App\Filament\Widgets;

use App\Services\OperatorMonitor;
use Filament\Widgets\Widget;
use Illuminate\Contracts\View\View;

class OverviewStats extends Widget
{
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    public function render(): View
    {
        return view('filament.overview', $this->getViewData());
    }

    public string $period = 'today';

    private bool $fresh = false;

    public function refreshPanel(): void
    {
        $this->fresh = true;
        $this->dispatch('monitor-refreshed');
    }

    protected function getViewData(): array
    {
        try {
            return app(OperatorMonitor::class)->read($this->period, $this->fresh);
        } catch (\Throwable) {
            return ['unavailable' => true];
        }
    }
}
