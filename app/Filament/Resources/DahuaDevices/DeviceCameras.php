<?php

namespace App\Filament\Resources\DahuaDevices;

use App\Filament\Resources\Cameras\CameraResource;
use App\Filament\Resources\Cameras\ConfirmsCameras;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;

class DeviceCameras extends RelationManager
{
    use ConfirmsCameras;

    protected static bool $isLazy = false;

    protected static string $relationship = 'cameras';

    protected static ?string $title = 'Камеры';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return CameraResource::listing($table, true);
    }
}
