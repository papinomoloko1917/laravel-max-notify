<?php

namespace App\Filament\Resources\DahuaDevices\Pages;

use App\Filament\Pages\ConnectDevice;
use App\Filament\Pages\Subscriptions;
use App\Filament\Resources\DahuaDevices\DahuaDeviceResource;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewDahuaDevice extends ViewRecord
{
    protected static string $resource = DahuaDeviceResource::class;

    public function getTitle(): string
    {
        return (string) $this->getRecord()->getAttribute('name');
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('addCameras')->label('Добавить камеры')->icon('heroicon-o-plus')
            ->visible(fn () => $this->getRecord()->getAttribute('device_type') === 'nvr')
            ->url(fn () => ConnectDevice::getUrl(['device' => $this->getRecord()->getKey()])),
            Action::make('subscriptions')->color('gray')->label('Подписки')->url(fn () => Subscriptions::getUrl(['device' => $this->getRecord()->getKey()])), EditAction::make()->color('gray')];
    }
}
