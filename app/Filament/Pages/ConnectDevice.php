<?php

namespace App\Filament\Pages;

use Filament\Actions\Action;
use Filament\Pages\Page;

class ConnectDevice extends Page
{
    protected static ?string $title = 'Подключить устройство';

    protected static bool $shouldRegisterNavigation = false;

    protected ?string $heading = '';

    protected string $view = 'filament.connect-device';

    public static function connectAction(): Action
    {
        return Action::make('connectDevice')->label('Подключить устройство')->icon('heroicon-o-plus')->url(static::getUrl());
    }
}
