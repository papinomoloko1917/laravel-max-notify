<?php

namespace App\Filament\Resources\Cameras;

use App\Models\Camera;
use App\Models\Client;
use App\Services\CameraOperations;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

final class CameraActions
{
    /** @return list<Action> */
    public static function bulk(): array
    {
        return [
            self::configure(BulkAction::make('recipients')->label('Получатели')->icon('heroicon-o-users'), 'recipients')
                ->schema([
                    Radio::make('mode')->label('Что сделать?')->options(['add' => 'Добавить получателей', 'remove' => 'Убрать получателей', 'replace' => 'Заменить список получателей'])
                        ->default('add')->live()->required()->in(['add', 'remove', 'replace'])
                        ->helperText(fn (Get $get) => $get('mode') === 'replace' ? 'Прежние привязки будут заменены на выбранные. Сами получатели сохранятся.' : null),
                    CheckboxList::make('clients')->label('Получатели')->required()->searchable()
                        ->options(fn (Get $get) => Client::when($get('mode') !== 'remove', fn ($q) => $q->where('is_active', true))->orderBy('name')->pluck('name', 'id')),
                ]),
            self::configure(BulkAction::make('enable')->label('Включить выбранные')->color('gray'), 'enable'),
            self::configure(BulkAction::make('disable')->label('Выключить выбранные')->color('gray'), 'disable'),
            self::remove(true),
        ];
    }

    public static function remove(bool $bulk = false, bool $redirect = false): Action
    {
        $action = $bulk ? BulkAction::make('deleteSelected')->label('Удалить выбранные камеры') : Action::make('delete')->label('Удалить');

        return self::configure($action->color('danger')->icon('heroicon-o-trash'), 'delete', $redirect)
            ->modalDescription('Камеры будут удалены из приложения. Настройки регистратора не изменятся. История сохранится. Уже начатую отправку нельзя отозвать.')
            ->modalSubmitActionLabel('Удалить')
            ->schema([Checkbox::make('all')->label('Подтверждаю удаление всех камер приложения')->visible(fn ($livewire) => $livewire->cameraSelection['all'] ?? false)->accepted()]);
    }

    public static function countLabel(int $n): string
    {
        $form = match (true) {
            $n % 100 >= 11 && $n % 100 <= 14 => 'камер',
            $n % 10 === 1 => 'камеру',
            in_array($n % 10, [2, 3, 4], true) => 'камеры',
            default => 'камер',
        };

        return "$n $form";
    }

    private static function configure(Action $action, string $operation, bool $redirect = false): Action
    {
        $bulk = $action instanceof BulkAction;

        return $action->requiresConfirmation($operation !== 'recipients')
            ->mountUsing(function (?Schema $schema, $livewire, ?Camera $record) use ($operation, $bulk) {
                $ids = $bulk ? array_values(array_map('intval', $livewire->getSelectedTableRecords()->modelKeys())) : [(int) $record?->id];
                abort_if(! $ids || in_array(0, $ids, true), 422);
                $livewire->cameraSelection = ['ids' => $ids, 'operation' => $operation, 'stamp' => CameraOperations::stamp($ids), 'all' => count($ids) === Camera::count()];
                $schema?->fill();
            })
            ->modalHeading(function ($livewire) use ($operation) {
                $n = count($livewire->cameraSelection['ids'] ?? []);

                return match ($operation) {
                    'delete' => 'Удалить ' . self::countLabel($n) . '?',
                    'enable' => 'Включить ' . self::countLabel($n) . '?',
                    'disable' => 'Выключить ' . self::countLabel($n) . '?',
                    default => 'Получатели · выбрано камер — ' . $n,
                };
            })->modalDescription(match ($operation) {
                'enable' => 'Маршрут событий не изменится. Подписки запускаются отдельно.',
                'disable' => 'Новые события перестанут поступать. Подписки остановятся.',
                default => null,
            })->modalSubmitActionLabel('Применить')
            ->deselectRecordsAfterCompletion($bulk)
            ->action(function (array $data, $livewire, Action $action, ?Camera $record) use ($operation, $bulk, $redirect) {
                $selection = $livewire->cameraSelection;
                $ids = $bulk ? array_values(array_map('intval', $livewire->getSelectedTableRecords()->modelKeys())) : [(int) $record?->id];
                if (($selection['operation'] ?? null) !== $operation || $selection['ids'] !== $ids) {
                    Notification::make()->danger()->title('Выбор изменился. Откройте действие заново.')->send();
                    $action->halt();
                }
                $mode = $operation === 'recipients' ? ($data['mode'] ?? '') : $operation;
                abort_if($operation === 'recipients' && ! in_array($mode, ['add', 'remove', 'replace'], true), 422);
                try {
                    app(CameraOperations::class)->apply($mode, $ids, $selection['stamp'], array_values(array_map('intval', $data['clients'] ?? [])), ($selection['all'] && ($data['all'] ?? false)));
                } catch (DomainException $e) {
                    Notification::make()->warning()->title($e->getMessage())->send();
                    $action->halt();
                }
                $livewire->cameraSelection = [];
                Notification::make()->success()->title(($operation === 'delete' ? 'Удалено камер — ' : 'Обновлено камер — ') . count($ids))->send();
                if ($redirect) {
                    $livewire->redirect(CameraResource::getUrl());
                }
            });
    }
}
