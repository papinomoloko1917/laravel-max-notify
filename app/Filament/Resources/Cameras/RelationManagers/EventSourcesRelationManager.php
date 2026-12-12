<?php

namespace App\Filament\Resources\Cameras\RelationManagers;

use App\Models\CameraEventSource;
use App\Models\DahuaDevice;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class EventSourcesRelationManager extends RelationManager
{
    protected static string $relationship = 'eventSources';

    protected static ?string $title = 'Источники событий';

    protected static ?string $modelLabel = 'источник событий';

    public function form(Schema $schema): Schema
    {
        $transports = Arr::except(CameraEventSource::TRANSPORTS, ['legacy_webhook']);

        return $schema->components([
            TextInput::make('name')->label('Название')->required()->maxLength(255),
            Select::make('transport')->label('Транспорт')->options($transports)
                ->required()->rule(Rule::in(array_keys($transports))),
            Select::make('analytics_origin')->label('Происхождение аналитики')
                ->options(CameraEventSource::ANALYTICS_ORIGINS)->default('unknown')->required(),
            Select::make('dahua_device_id')->label('Устройство-источник')
                ->options(fn (): array => DahuaDevice::query()->orderBy('name')->pluck('name', 'id')->all())
                ->searchable()->rule('integer')->exists(table: DahuaDevice::class, column: 'id'),
            TextInput::make('source_channel')->label('Канал источника')
                ->integer()->minValue(1)->maxValue(2147483647),
            Toggle::make('is_active')->label('Активен')->default(true),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table->defaultSort('id')
            ->columns([
                TextColumn::make('name')->label('Название'),
                TextColumn::make('camera.name')->label('Камера'),
                TextColumn::make('transport')->label('Транспорт')
                    ->formatStateUsing(fn (string $state): string => CameraEventSource::TRANSPORTS[$state]),
                TextColumn::make('dahuaDevice.name')->label('Устройство-источник')->placeholder('Неизвестно'),
                TextColumn::make('source_channel')->label('Канал источника')->placeholder('Не предоставлен'),
                TextColumn::make('analytics_origin')->label('Происхождение аналитики')
                    ->formatStateUsing(fn (string $state): string => CameraEventSource::ANALYTICS_ORIGINS[$state]),
                IconColumn::make('is_active')->label('Активен')->boolean(),
                TextColumn::make('integration')->label('Интеграция')
                    ->state(fn (CameraEventSource $record): string => $record->transport === 'legacy_webhook'
                        ? 'Системный источник' : 'Интеграция ещё не подключена'),
            ])
            ->headerActions([CreateAction::make()])
            ->recordActions([
                EditAction::make()->visible(fn (CameraEventSource $record): bool => $record->transport !== 'legacy_webhook')
                    ->using(function (CameraEventSource $record, array $data): CameraEventSource {
                        abort_if($record->transport === 'legacy_webhook', 403);
                        $record->update($data);

                        return $record;
                    }),
                DeleteAction::make()->visible(fn (CameraEventSource $record): bool => $record->transport !== 'legacy_webhook')
                    ->using(function (CameraEventSource $record): bool {
                        abort_if($record->transport === 'legacy_webhook', 403);

                        return (bool) $record->delete();
                    }),
            ]);
    }
}
