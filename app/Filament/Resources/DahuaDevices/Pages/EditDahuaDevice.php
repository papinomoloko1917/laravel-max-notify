<?php

namespace App\Filament\Resources\DahuaDevices\Pages;

use App\Filament\Resources\DahuaDevices\DahuaDeviceResource;
use App\Models\DahuaDevice;
use App\Services\DahuaConfiguration;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditDahuaDevice extends EditRecord
{
    protected static string $resource = DahuaDeviceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make()
                ->disabled(fn (DahuaDevice $record): bool => $record->cameras()->exists())
                ->tooltip(fn (DahuaDevice $record): ?string => $record->cameras()->exists() ? 'Сначала отвяжите камеры.' : null)
                ->failureNotificationTitle('Устройство используется камерами.')
                ->using(fn (DahuaDevice $record): bool => app(DahuaConfiguration::class)->deleteDevice($record)),
        ];
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordUpdate(Model $record, array $data): DahuaDevice
    {
        /** @var DahuaDevice $record */
        return $this->record = app(DahuaConfiguration::class)->saveDevice($record, $data, 'data.snapshot_base_url');
    }

    protected function afterSave(): void
    {
        unset($this->data['snapshot_password']);
    }

    protected function onValidationError(ValidationException $exception): void
    {
        unset($this->data['snapshot_password']);

        parent::onValidationError($exception);
    }
}
