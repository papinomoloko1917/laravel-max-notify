<?php

namespace App\Filament\Resources\Cameras\Pages;

use App\Filament\Pages\ConnectDevice;
use App\Filament\Resources\Cameras\CameraResource;
use App\Filament\Resources\Cameras\ConfirmsCameras;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListCameras extends ListRecords
{
    use ConfirmsCameras;

    protected static string $resource = CameraResource::class;

    protected function getHeaderActions(): array
    {
        return [Action::make('connect')->label('Добавить камеру')->icon('heroicon-o-plus')->url(ConnectDevice::getUrl(['choose' => 1]))];
    }
}
