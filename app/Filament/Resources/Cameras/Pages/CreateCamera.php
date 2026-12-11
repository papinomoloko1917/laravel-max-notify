<?php

namespace App\Filament\Resources\Cameras\Pages;

use App\Filament\Resources\Cameras\CameraResource;
use App\Models\Camera;
use App\Services\DahuaConfiguration;
use Filament\Resources\Pages\CreateRecord;

/** @extends CreateRecord<Camera> */
class CreateCamera extends CreateRecord
{
    protected static string $resource = CameraResource::class;

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): Camera
    {
        return app(DahuaConfiguration::class)->saveCamera(new Camera, $data, 'data.channel', 'data.dahua_device_id', 'data.webhook_username');
    }

    protected function afterCreate(): void
    {
        unset($this->data['webhook_password']);
    }
}
