<?php

namespace App\Filament\Resources\DahuaDevices\Pages;

use App\Filament\Resources\DahuaDevices\DahuaDeviceResource;
use App\Models\DahuaDevice;
use App\Services\DahuaConfiguration;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

/** @extends CreateRecord<DahuaDevice> */
class CreateDahuaDevice extends CreateRecord
{
    protected static string $resource = DahuaDeviceResource::class;

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): DahuaDevice
    {
        return app(DahuaConfiguration::class)->saveDevice(new DahuaDevice, $data, 'data.snapshot_base_url');
    }

    protected function afterCreate(): void
    {
        unset($this->data['snapshot_password']);
    }

    protected function onValidationError(ValidationException $exception): void
    {
        unset($this->data['snapshot_password']);

        parent::onValidationError($exception);
    }
}
