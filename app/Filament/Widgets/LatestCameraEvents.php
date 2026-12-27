<?php

namespace App\Filament\Widgets;

use App\Models\CameraEvent;
use Filament\Actions\Action;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Livewire\Attributes\On;

class LatestCameraEvents extends TableWidget
{
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    #[On('monitor-refreshed')]
    public function refreshList(): void
    {
        $this->resetTable();
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Последние события')
            ->emptyStateHeading('Событий пока нет')
            ->query(CameraEvent::query()->with([
                'images' => fn ($q) => $q->select('id', 'camera_event_id')->where('selected_for_max', true)->where('validation_status', 'valid'),
                'observations' => fn ($q) => $q->select('id', 'camera_event_id', 'object_type')->orderBy('id')->limit(1),
            ])->limit(5))
            ->defaultSort('id', 'desc')
            ->poll('30s')
            ->recordUrl(fn (CameraEvent $record) => route('events.index', ['detail' => $record->id]))
            ->paginated(false)
            ->headerActions([
                Action::make('journal')
                    ->label('Открыть журнал')
                    ->url(fn (): string => route('events.index')),
            ])
            ->columns([
                ImageColumn::make('preview')->label('Кадр')
                    ->state(fn (CameraEvent $record) => ($image = $record->images->first()) ? route('events.images.show', [$record->id, $image->id, 'thumbnail' => 1]) : null)
                    ->imageWidth(56)->imageHeight(44)->extraImgAttributes(['loading' => 'lazy']),
                TextColumn::make('created_at')->label('Время приёма')->dateTime('d.m.Y H:i:s'),
                TextColumn::make('camera_name')->label('Камера')->description(fn (CameraEvent $record) => 'Канал ' . $record->channel),
                TextColumn::make('object')->label('Объект')->state(fn (CameraEvent $record) => $record->observations->first()?->object_type)->placeholder('—'),
                TextColumn::make('recipients_sent')->label('Доставлено')->formatStateUsing(fn (CameraEvent $record) => $record->recipients_sent . ' / ' . $record->recipients_total),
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
