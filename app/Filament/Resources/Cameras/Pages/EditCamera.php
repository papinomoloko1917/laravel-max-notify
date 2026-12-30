<?php

namespace App\Filament\Resources\Cameras\Pages;

use App\Filament\Resources\Cameras\CameraActions;
use App\Filament\Resources\Cameras\CameraResource;
use App\Filament\Resources\Cameras\ConfirmsCameras;
use App\Models\Camera;
use App\Services\DahuaConfiguration;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditCamera extends EditRecord
{
    use ConfirmsCameras;

    protected static string $resource = CameraResource::class;

    protected function getHeaderActions(): array
    {
        return [ViewAction::make(), CameraActions::remove(redirect: true)];
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordUpdate(Model $record, array $data): Camera
    {
        /** @var Camera $record */
        return $this->record = app(DahuaConfiguration::class)->saveCamera($record, $data, 'data.channel', 'data.dahua_device_id', 'data.webhook_username');
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        unset($data['snapshot_base_url'], $data['snapshot_username']);

        return $data;
    }

    protected function afterSave(): void
    {
        unset($this->data['webhook_password']);
    }
}
