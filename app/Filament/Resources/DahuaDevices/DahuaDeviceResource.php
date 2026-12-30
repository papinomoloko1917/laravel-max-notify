<?php

namespace App\Filament\Resources\DahuaDevices;

use App\Filament\Resources\DahuaDevices\Pages\CreateDahuaDevice;
use App\Filament\Resources\DahuaDevices\Pages\EditDahuaDevice;
use App\Filament\Resources\DahuaDevices\Pages\ListDahuaDevices;
use App\Filament\Resources\DahuaDevices\Pages\ViewDahuaDevice;
use App\Models\DahuaDevice;
use App\Services\CameraEvents\Images\DahuaJpegNormalizer;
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
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class DahuaDeviceResource extends Resource
{
    protected static ?int $navigationSort = 10;

    protected static ?string $model = DahuaDevice::class;

    protected static ?string $navigationLabel = 'Устройства';

    protected static ?string $modelLabel = 'устройство Dahua';

    protected static ?string $pluralModelLabel = 'устройства Dahua';

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedServer;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Устройство')
                ->columns(2)
                ->schema([
                    TextInput::make('name')->label('Название')->required()->rule('string')->maxLength(255),
                    Select::make('device_type')->label('Тип')->options(DahuaDevice::TYPES)->default('unknown')->required(),
                    TextInput::make('model')->label('Модель')->rule('string')->maxLength(255),
                    TextInput::make('firmware_version')->label('Версия прошивки')->rule('string')->maxLength(255),
                    Toggle::make('is_active')->label('Активно')->default(true),
                ]),
            Section::make('Получение снимков')
                ->columns(2)
                ->schema([
                    TextInput::make('snapshot_base_url')
                        ->label('Базовый URL устройства')
                        ->helperText('HTTP(S) адрес с необязательным портом.')
                        ->required()
                        ->rule('string')
                        ->maxLength(2048),
                    Select::make('snapshot_jpeg_profile')->label('Совместимость снимков JPEG')
                        ->options([DahuaJpegNormalizer::COM_PADDING => DahuaJpegNormalizer::COM_PADDING]),
                    TextInput::make('snapshot_username')->label('Логин Digest')->required()->rule('string')->maxLength(255),
                    TextInput::make('snapshot_password')
                        ->label('Новый пароль Digest')
                        ->password()
                        ->autocomplete('new-password')
                        ->required(fn (string $operation): bool => $operation === 'create')
                        ->rule('string')
                        ->maxLength(255)
                        ->dehydrated(fn (mixed $state): bool => filled($state)),
                ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            Section::make('Сведения об устройстве')->collapsed()->columnSpanFull()->columns(2)->schema([
                TextEntry::make('device_type')->label('Тип')->formatStateUsing(fn (string $state): string => DahuaDevice::TYPES[$state]),
                IconEntry::make('is_active')->label('Активно')->boolean(),
                TextEntry::make('model')->label('Модель')->placeholder('—'),
                TextEntry::make('firmware_version')->label('Версия прошивки')->placeholder('—'),
                TextEntry::make('snapshot_base_url')->label('Адрес'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')->columns([
            TextColumn::make('name')->label('Название')->searchable()->sortable(),
            TextColumn::make('device_type')->label('Тип')->formatStateUsing(fn (string $state): string => DahuaDevice::TYPES[$state]),
            TextColumn::make('model')->label('Модель')->searchable(),
            TextColumn::make('firmware_version')->label('Версия прошивки'),
            TextColumn::make('snapshot_base_url')->label('Базовый URL'),
            IconColumn::make('is_active')->label('Активно')->boolean(),
            TextColumn::make('cameras_count')->label('Камеры')->counts('cameras'),
        ])->recordActions([ViewAction::make(), EditAction::make()]);
    }

    public static function getRelations(): array
    {
        return [DeviceCameras::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDahuaDevices::route('/'),
            'create' => CreateDahuaDevice::route('/create'),
            'view' => ViewDahuaDevice::route('/{record}'),
            'edit' => EditDahuaDevice::route('/{record}/edit'),
        ];
    }
}
