<?php

namespace App\Filament\Resources\Cameras\RelationManagers;

use App\Console\Commands\DahuaListen;
use App\Models\Camera;
use App\Models\CameraEventSource;
use App\Models\DahuaDevice;
use App\Services\CameraEvents\Images\DahuaJpegNormalizer;
use App\Services\DahuaCgi\SnapEvent;
use App\Services\DahuaCgi\SourceRoute;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Throwable;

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
                ->disabledOn('edit')->required()->live()->rule(Rule::in(array_keys($transports))),
            Select::make('analytics_origin')->label('Происхождение аналитики')
                ->options(CameraEventSource::ANALYTICS_ORIGINS)->default('unknown')->required(),
            Select::make('dahua_device_id')->label('Устройство-источник')
                ->options(fn (): array => DahuaDevice::query()->orderBy('name')->pluck('name', 'id')->all())
                ->searchable()->rule('integer')->exists(table: DahuaDevice::class, column: 'id'),
            TextInput::make('source_channel')->label('Канал источника')
                ->integer()->minValue(1)->maxValue(2147483647),
            Toggle::make('is_active')->label('Разрешить источник')->default(true),
            Select::make('mode')->label('Режим')
                ->options(function (?CameraEventSource $record): array {
                    $modes = ['disabled' => 'Выключен', 'diagnostic' => 'Диагностика'];

                    return $record?->mode === 'active' ? $modes + ['active' => 'Рабочий'] : $modes;
                })->default('disabled')->required()->live()->visible(fn (Get $get): bool => $get('transport') === 'cgi'),
            TextInput::make('hardware_channel')->label('Аппаратный Channel')
                ->integer()->minValue(0)->maxValue(2147483647)->visible(fn (Get $get): bool => $get('transport') === 'cgi'),
            Select::make('image_layout')->label('Извлечение JPEG')->options(['single' => 'Один кадр', 'ranged' => 'Два диапазона'])
                ->visible(fn (Get $get): bool => $get('transport') === 'cgi'),
            Select::make('jpeg_profile')->label('Совместимость обзора')->options([DahuaJpegNormalizer::COM_PADDING => DahuaJpegNormalizer::COM_PADDING])
                ->visible(fn (Get $get): bool => $get('transport') === 'cgi'),
            Select::make('event_code')->label('Код IVS')->options(array_combine(SnapEvent::CODES, SnapEvent::CODES))
                ->visible(fn (Get $get): bool => $get('transport') === 'cgi'),
            TextInput::make('hardware_rule_id')->label('Аппаратный RuleID')
                ->integer()->minValue(0)->maxValue(2147483647)->visible(fn (Get $get): bool => $get('transport') === 'cgi'),
            Select::make('rule_code')->label('Правило камеры')
                ->options(fn (): array => Camera::query()->whereKey($this->getOwnerRecord()->getKey())->firstOrFail()->rules()->pluck('title', 'code')->all())
                ->visible(fn (Get $get): bool => $get('transport') === 'cgi'),
            Select::make('action_policy')->label('Действие для уведомления')->options(SnapEvent::ACTIONS)
                ->visible(fn (Get $get): bool => $get('transport') === 'cgi'),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table->defaultSort('id')->modifyQueryUsing(fn (Builder $query) => $query->with('latestObservation'))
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
                TextColumn::make('mode')->label('Режим'),
                TextColumn::make('hardware_channel')->label('Аппаратный Channel')->toggleable(),
                TextColumn::make('image_layout')->label('Извлечение')->toggleable(),
                TextColumn::make('jpeg_profile')->label('Коррекция обзора')->toggleable(),
                TextColumn::make('rule_code')->label('Правило')->toggleable(),
                TextColumn::make('action_policy')->label('Действие')->toggleable(),
                TextColumn::make('last_cgi_images')->label('Последние кадры IVS')->toggleable()
                    ->state(function (CameraEventSource $record): ?string {
                        $result = $record->latestObservation?->metadata['cgi_images'] ?? null;
                        if (! is_array($result)) {
                            return null;
                        }
                        $overview = isset($result['overview_correction']) ? 'Обзор исправлен' : 'Исходный обзор';

                        return $overview . (($result['original_target'] ?? false) ? ' · получен target' : ' · один JPEG');
                    }),
                TextColumn::make('integration')->label('Интеграция')
                    ->state(fn (CameraEventSource $record): string => $record->transport === 'legacy_webhook'
                        ? 'Системный источник'
                        : ($record->transport === 'cgi' ? $this->connectionStatus($record->id) : 'Интеграция ещё не подключена')),
            ])
            ->headerActions([CreateAction::make()])
            ->recordActions([
                Action::make('activate')->label('Переключить уведомления')
                    ->visible(fn (CameraEventSource $record): bool => $record->mode !== 'active' && in_array($record->transport, ['cgi', 'legacy_webhook'], true))
                    ->requiresConfirmation()
                    ->modalDescription('Текущий источник будет выключен. Уже поставленные в очередь задания продолжат обработку.')
                    ->action(function (CameraEventSource $record): void {
                        try {
                            app(SourceRoute::class)->activate($record->id);
                            Notification::make()->title('Источник переключён')->success()->send();
                        } catch (Throwable) {
                            Notification::make()->title('Проверьте устройство, правило и настройки источника')->danger()->send();
                        }
                    }),
                EditAction::make()->visible(fn (CameraEventSource $record): bool => $record->transport !== 'legacy_webhook')
                    ->using(function (CameraEventSource $record, array $data): CameraEventSource {
                        abort_if($record->transport === 'legacy_webhook', 403);
                        // Editing cannot activate a stale or concurrently switched source.
                        if (($data['mode'] ?? null) === 'active') {
                            unset($data['mode']);
                        }
                        unset($data['transport']);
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

    private function connectionStatus(int $id): string
    {
        return match (Cache::store('database')->get(DahuaListen::statusKey($id))) {
            'connected' => 'Получен heartbeat',
            'connecting' => 'Подключение',
            'disconnected' => 'Соединение закрыто',
            'authentication_failed' => 'Ошибка Digest',
            default => 'Нет свежих данных',
        };
    }
}
