<?php

namespace App\Filament\Widgets;

use App\Models\CameraEvent;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class LatestCameraEvents extends TableWidget
{
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading('Последние события')
            ->emptyStateHeading('Событий пока нет')
            ->query(CameraEvent::query()->limit(5))
            ->defaultSort('id', 'desc')
            ->paginated(false)
            ->headerActions([
                Action::make('journal')
                    ->label('Открыть журнал')
                    ->url(fn (): string => route('events.index')),
            ])
            ->columns([
                TextColumn::make('created_at')->label('Время приёма')->dateTime('d.m.Y H:i:s'),
                TextColumn::make('camera_name')->label('Камера'),
                TextColumn::make('rule_title')
                    ->label('Правило')
                    ->default(fn (CameraEvent $record): string => $record->rule),
                TextColumn::make('status')
                    ->label('Статус')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'pending' => 'Ожидает обработки',
                        'completed' => 'Обработано',
                        'failed' => 'Ошибка',
                        'skipped' => 'Пропущено',
                        default => $state,
                    }),
            ]);
    }
}
