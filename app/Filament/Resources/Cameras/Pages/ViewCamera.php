<?php

namespace App\Filament\Resources\Cameras\Pages;

use App\Filament\Pages\Subscriptions;
use App\Filament\Resources\Cameras\CameraResource;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewCamera extends ViewRecord
{
    protected static string $resource = CameraResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('rules')
                ->label('Правила камеры')
                ->url(fn (): string => route('cameras.rules', $this->getRecord())),
            Action::make('subscriptions')->label('Подписки Dahua')->url(fn () => Subscriptions::getUrl(['camera' => $this->getRecord()->getKey()])), EditAction::make(),
        ];
    }
}
