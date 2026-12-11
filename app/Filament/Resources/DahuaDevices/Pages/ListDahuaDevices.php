<?php

namespace App\Filament\Resources\DahuaDevices\Pages;

use App\Filament\Resources\DahuaDevices\DahuaDeviceResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListDahuaDevices extends ListRecords
{
    protected static string $resource = DahuaDeviceResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Добавить устройство')];
    }
}
