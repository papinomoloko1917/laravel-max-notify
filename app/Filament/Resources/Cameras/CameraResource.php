<?php

namespace App\Filament\Resources\Cameras;

use App\Filament\Resources\Cameras\Pages\CreateCamera;
use App\Filament\Resources\Cameras\Pages\EditCamera;
use App\Filament\Resources\Cameras\Pages\ListCameras;
use App\Filament\Resources\Cameras\Pages\ViewCamera;
use App\Models\Camera;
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
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;

class CameraResource extends Resource
{
    protected static ?string $model = Camera::class;

    protected static ?string $modelLabel = 'камера';

    protected static ?string $pluralModelLabel = 'камеры';

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedVideoCamera;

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
                    TextInput::make('snapshot_base_url')
                        ->label('Базовый URL устройства')
                        ->required()
                        ->maxLength(2048)
                        ->rules(['string', 'url:http,https', 'regex:/\Ahttps?:\/\/[^\/?#]+\z/i', 'not_regex:/@/'])
                        ->mutateStateForValidationUsing(self::normalizeOrigin(...))
                        ->dehydrateStateUsing(self::normalizeOrigin(...)),
                    TextInput::make('channel')
                        ->label('Канал регистратора')
                        ->required(fn (string $operation): bool => $operation === 'create')
                        ->integer()
                        ->minValue(1)
                        ->maxValue(2147483647)
                        ->unique(modifyRuleUsing: function (Unique $rule, Get $get): Unique {
                            $origin = self::normalizeOrigin($get('snapshot_base_url'));

                            return $rule->where('snapshot_base_url', is_string($origin) ? $origin : null);
                        }),
                    TextInput::make('snapshot_username')->label('Логин Digest')->required()->maxLength(255),
                    TextInput::make('snapshot_password')
                        ->label('Новый пароль Digest')
                        ->password()
                        ->autocomplete('new-password')
                        ->required(fn (?Camera $record): bool => $record?->getRawOriginal('snapshot_password') === null)
                        ->maxLength(255)
                        ->dehydrated(fn (mixed $state): bool => filled($state)),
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

    private static function normalizeOrigin(mixed $state): mixed
    {
        return is_string($state) ? rtrim($state, '/') : $state;
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextEntry::make('name')->label('Название'),
                IconEntry::make('is_active')->label('Активна')->boolean(),
                TextEntry::make('snapshot_base_url')->label('Базовый URL')->placeholder('—'),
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
                TextColumn::make('channel')->label('Канал'),
                IconColumn::make('is_active')->label('Активна')->boolean(),
                TextColumn::make('clients_count')->label('Получатели')->counts('clients'),
            ])
            ->filters([TernaryFilter::make('is_active')->label('Активна')])
            ->recordActions([ViewAction::make(), EditAction::make()]);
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
