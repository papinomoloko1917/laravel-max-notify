<?php

namespace App\Filament\Resources\Cameras;

use App\Filament\Resources\Cameras\Pages\CreateCamera;
use App\Filament\Resources\Cameras\Pages\EditCamera;
use App\Filament\Resources\Cameras\Pages\ListCameras;
use App\Filament\Resources\Cameras\Pages\ViewCamera;
use App\Filament\Resources\Cameras\RelationManagers\EventSourcesRelationManager;
use App\Models\Camera;
use App\Models\DahuaDevice;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class CameraResource extends Resource
{
    protected static ?string $model = Camera::class;

    protected static ?string $modelLabel = 'камера';

    protected static ?string $pluralModelLabel = 'камеры';

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedVideoCamera;

    /** @return array<string> */
    public static function getNavigationItemActiveRoutePattern(): array
    {
        return [static::getRouteBaseName() . '.*', 'cameras.rules'];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Камера')
                ->columns(2)
                ->schema([
                    TextInput::make('name')->label('Название')->required()->maxLength(255),
                    Toggle::make('is_active')->label('Активна')->default(true),
                    Select::make('clients')
                        ->label('Получатели MAX')
                        ->multiple()
                        ->relationship('clients', 'name')
                        ->searchable()
                        ->rules(['array'])
                        ->nestedRecursiveRules(['integer', 'exists:clients,id'])
                        ->columnSpanFull(),
                ]),
            Section::make('Получение снимков')
                ->columns(2)
                ->schema([
                    Select::make('dahua_device_id')
                        ->label('Устройство Dahua')
                        ->options(fn (): array => DahuaDevice::query()->orderBy('name')->get(['id', 'name', 'device_type'])
                            ->mapWithKeys(fn (DahuaDevice $device): array => [$device->id => $device->name . ' · ' . $device->typeLabel()])
                            ->all())
                        ->searchable()
                        ->rule('integer')
                        ->exists(table: DahuaDevice::class, column: 'id')
                        ->required(fn (string $operation): bool => $operation === 'create'),
                    TextInput::make('channel')
                        ->label('Канал устройства')
                        ->required(fn (string $operation): bool => $operation === 'create')
                        ->integer()
                        ->minValue(1)
                        ->maxValue(2147483647),
                    Text::make('Устройство не привязано. Для снимков используется legacy-конфигурация камеры.')
                        ->color('warning')
                        ->visible(fn (?Camera $record, Get $get): bool => $record !== null && blank($get('dahua_device_id')))
                        ->columnSpanFull(),
                ]),
            Section::make('Basic Auth для webhook')
                ->columns(2)
                ->schema([
                    TextInput::make('webhook_username')
                        ->label('Логин webhook')
                        ->required(fn (?Camera $record, Get $get): bool => $record?->getRawOriginal('webhook_password') !== null || filled($get('webhook_password')))
                        ->maxLength(255)
                        ->unique(),
                    TextInput::make('webhook_password')
                        ->label('Новый пароль webhook')
                        ->password()
                        ->autocomplete('new-password')
                        ->required(fn (?Camera $record, Get $get): bool => $record?->getRawOriginal('webhook_password') === null && filled($get('webhook_username')))
                        ->minLength(12)
                        ->maxLength(72)
                        ->dehydrated(fn (mixed $state): bool => filled($state)),
                ]),
            Section::make('Окно уведомлений')
                ->columns(2)
                ->schema([
                    TextInput::make('notify_from')
                        ->label('Начало')
                        ->type('time')
                        ->formatStateUsing(fn (?string $state): ?string => $state === null ? null : substr($state, 0, 5))
                        ->rule('date_format:H:i')
                        ->requiredWith('notify_until')
                        ->different('notify_until'),
                    TextInput::make('notify_until')
                        ->label('Конец')
                        ->type('time')
                        ->formatStateUsing(fn (?string $state): ?string => $state === null ? null : substr($state, 0, 5))
                        ->rule('date_format:H:i')
                        ->requiredWith('notify_from'),
                ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextEntry::make('name')->label('Название'),
                IconEntry::make('is_active')->label('Активна')->boolean(),
                TextEntry::make('dahuaDevice.name')->label('Устройство')->placeholder('Только legacy-конфигурация'),
                TextEntry::make('dahuaDevice.device_type')->label('Тип устройства')
                    ->formatStateUsing(fn (string $state): string => DahuaDevice::TYPES[$state]),
                TextEntry::make('channel')->label('Канал')->placeholder('—'),
                TextEntry::make('notify_from')->label('Начало уведомлений')->placeholder('—'),
                TextEntry::make('notify_until')->label('Конец уведомлений')->placeholder('—'),
                TextEntry::make('clients.name')->label('Получатели MAX')->listWithLineBreaks()->placeholder('—'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Название')->searchable()->sortable(),
                TextColumn::make('dahuaDevice.name')->label('Устройство')->placeholder('Legacy-конфигурация'),
                TextColumn::make('dahuaDevice.device_type')->label('Тип устройства')
                    ->formatStateUsing(fn (string $state): string => DahuaDevice::TYPES[$state]),
                TextColumn::make('channel')->label('Канал'),
                IconColumn::make('is_active')->label('Активна')->boolean(),
                TextColumn::make('clients_count')->label('Получатели')->counts('clients'),
            ])
            ->filters([TernaryFilter::make('is_active')->label('Активна')])
            ->recordActions([ViewAction::make(), EditAction::make()]);
    }

    public static function getRelations(): array
    {
        return [EventSourcesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCameras::route('/'),
            'create' => CreateCamera::route('/create'),
            'view' => ViewCamera::route('/{record}'),
            'edit' => EditCamera::route('/{record}/edit'),
        ];
    }
}
