<?php

namespace App\Filament\Resources\Cameras\Pages;

use App\Filament\Resources\Cameras\CameraResource;
use App\Models\Camera;
use Filament\Resources\Pages\CreateRecord;

/** @extends CreateRecord<Camera> */
class CreateCamera extends CreateRecord
{
    protected static string $resource = CameraResource::class;

    protected function afterCreate(): void
    {
        unset($this->data['snapshot_password'], $this->data['webhook_password']);
    }
}
