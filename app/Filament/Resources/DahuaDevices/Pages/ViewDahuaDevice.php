<?php

namespace App\Filament\Resources\DahuaDevices\Pages;

use App\Filament\Resources\DahuaDevices\DahuaDeviceResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewDahuaDevice extends ViewRecord
{
    protected static string $resource = DahuaDeviceResource::class;

    protected function getHeaderActions(): array
    {
        return [EditAction::make()];
    }
}
