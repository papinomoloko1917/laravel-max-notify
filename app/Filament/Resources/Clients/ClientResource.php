<?php

namespace App\Filament\Resources\Clients;

use App\Filament\Resources\Clients\Pages\CreateClient;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Models\Client;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ClientResource extends Resource
{
    protected static ?int $navigationSort = 30;

    protected static ?string $model = Client::class;

    protected static ?string $modelLabel = 'получатель';

    protected static ?string $pluralModelLabel = 'получатели';

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('Название')->required()->maxLength(255),
            TextInput::make('max_chat_id')
                ->label('MAX chat ID')
                ->required()
                ->rule('integer')
                ->unique()
                ->formatStateUsing(fn (mixed $state): ?string => $state === null ? null : (string) $state),
            Toggle::make('is_active')->label('Получать уведомления')->default(true),
            Select::make('cameras')
                ->label('Назначенные камеры')
                ->multiple()
                ->relationship('cameras', 'name')
                ->searchable()
                ->rules(['array'])
                ->nestedRecursiveRules(['integer', 'exists:cameras,id']),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('name')->label('Название'),
            TextEntry::make('max_chat_id')->label('MAX chat ID'),
            TextEntry::make('cameras.name')->label('Назначенные камеры')->listWithLineBreaks()->placeholder('—'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Название')->searchable()->sortable(),
                TextColumn::make('max_chat_id')->label('MAX chat ID'),
                IconColumn::make('is_active')->label('Уведомления')->boolean(),
                TextColumn::make('cameras_count')->label('Камеры')->counts('cameras'),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListClients::route('/'),
            'create' => CreateClient::route('/create'),
            'view' => ViewClient::route('/{record}'),
            'edit' => EditClient::route('/{record}/edit'),
        ];
    }
}
