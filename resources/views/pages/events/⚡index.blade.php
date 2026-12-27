<?php

use App\Models\CameraEvent;
use App\Models\MaxDelivery;
use App\Services\MaxDelivery\DeliveryReview;
use App\Models\CameraEventSource;
use App\Models\CameraEventImage;
use App\Services\CameraEvents\Images\CameraEventImageRetention;
use App\Services\CameraEvents\Images\CameraEventImageStore;
use Flux\Flux;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('История событий')] class extends Component
{
    use WithPagination;

    public array $filterOptions = [
        'all' => 'All',
        'pending' => 'Pending',
        'skipped' => 'Skipped',
        'completed' => 'Completed',
        'failed' => 'Failed',
    ];

    public string $filter = 'all';
    #[\Livewire\Attributes\Url]
    public string $delivery = '';

    #[\Livewire\Attributes\Url]
    public int $camera = 0;

    public function mount(): void
    {
        $status = request('status');
        if (is_string($status) && isset($this->filterOptions[$status])) {
            $this->filter = $status;
        }
        if (request()->integer('detail')) {
            $this->showDetails(request()->integer('detail'));
        }
    }
    public function updatedDelivery(): void
    {
        $this->resetPage();
    }

    public ?int $selectedEventId = null;

    #[Computed]
    public function events(): LengthAwarePaginator
    {
        return CameraEvent::query()
            ->when($this->camera, fn ($q) => $q->where('camera_id', $this->camera))
            ->when($this->filter !== 'all', fn ($query) => $query->where('status', $this->filter))
            ->when(isset(MaxDelivery::LABELS[$this->delivery]), fn ($q) => $q->whereHas('deliveries', fn ($rows) => $rows->where('status', $this->delivery)))
            ->withCount('observations')
            ->orderByDesc('id')
            ->paginate(10);
    }

    #[Computed]
    public function selectedEvent(): ?CameraEvent
    {
        if ($this->selectedEventId === null) {
            return null;
        }

        return CameraEvent::with([
            'observations' => fn ($query) => $query->orderBy('id'),
            'images.observation:id,received_at',
            'deliveries' => fn ($query) => $query->orderBy('id'),
        ])->find($this->selectedEventId);
    }

    public function showDetails(int $eventId): void
    {
        $event = CameraEvent::findOrFail($eventId);

        $this->selectedEventId = $event->id;
    }

    public function reviewDelivery(int $id, int $attempts, string $decision): void
    {
        abort_unless(auth()->check() && $this->selectedEventId, 403);
        $ok = app(DeliveryReview::class)->decide($this->selectedEventId, $id, $attempts, $decision, (int) auth()->id());
        unset($this->selectedEvent, $this->events);
        if (! $ok) {
            $this->addError('delivery', 'Действие недоступно. Проверьте статус доставки, привязку получателя и срок хранения изображения.');
        }
    }

    public function clearProcessedHistory(): void
    {
        $retention = app(CameraEventImageRetention::class);
        CameraEvent::query()->prunable()
            ->select('id')
            ->eachById(function (CameraEvent $event) use ($retention): void {
                $retention->remove($event->id, history: true, wait: true);
            }, count: 100);

        $this->selectedEventId = null;
        $this->resetPage();

        Flux::modal('clear-event-history')->close();
    }

    public function updatedFilter(): void
    {
        $this->resetPage();
    }
};
?>

<div>
    @if($camera)<a href="{{ route('events.index') }}">Камера №{{ $camera }} · Снять фильтр</a>@endif
    <flux:select wire:model.live="delivery"  aria-label="Доставка MAX" class="mb-3 max-w-xs">
    <option value="">Все доставки MAX</option>
    @foreach(MaxDelivery::LABELS as $code=>$label)<option value="{{ $code }}">{{ $label }}</option>@endforeach
    </flux:select>
    <div class="flex flex-col items-start gap-4 md:flex-row">
        <div>
            <flux:heading level="1" size="xl">{{ __('The history of events') }}</flux:heading>
            <flux:text class="mt-1">
                Обработанные события хранятся {{ config('camera_events.retention_days') }} дней.
                Ожидающие события автоматически не удаляются.
            </flux:text>
        </div>

        <flux:spacer class="hidden md:block" />

        <flux:modal.trigger name="clear-event-history">
            <flux:button variant="danger" size="sm" icon="trash" class="cursor-pointer">
                Очистить обработанную историю
            </flux:button>
        </flux:modal.trigger>
    </div>

    <flux:label class="mt-5">{{ __('Filter') }}:</flux:label>
    <flux:dropdown>
        <flux:button class="cursor-pointer" size="xs" icon:trailing="chevron-down">
            {{ __($filterOptions[$filter]) }}
        </flux:button>

        <flux:menu>
            <flux:menu.radio.group wire:model.live="filter">
                @foreach ($filterOptions as $key => $label)
                    <flux:menu.radio class="cursor-pointer text-xs" value="{{ $key }}">
                        {{ __($label) }}
                    </flux:menu.radio>
                @endforeach
            </flux:menu.radio.group>
        </flux:menu>
    </flux:dropdown>

    @if ($this->events->isNotEmpty())
        <div class="mt-5 [--flux-bleed:1rem]">
            <flux:table bleed>
                <flux:table.columns>
                    <flux:table.column class="max-md:hidden">{{ __('Received at') }}</flux:table.column>
                    <flux:table.column>{{ __('Camera name') }}</flux:table.column>
                    <flux:table.column class="max-md:hidden">{{ __('Channel') }}</flux:table.column>
                    <flux:table.column class="max-md:hidden">{{ __('Rule') }}</flux:table.column>
                    <flux:table.column class="max-md:hidden">{{ __('Status') }}</flux:table.column>
                    <flux:table.column class="max-md:hidden">{{ __('Delivery') }}</flux:table.column>
                    <flux:table.column class="max-md:hidden">Наблюдения</flux:table.column>
                    <flux:table.column>{{ __('Actions') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->events as $event)
                        <flux:table.row>
                            <flux:table.cell class="max-md:hidden">{{ $event->created_at->format('d.m.Y H:i:s') }}</flux:table.cell>
                            <flux:table.cell>
                                <div class="max-md:max-w-[55vw] max-md:truncate">{{ $event->camera_name }}</div>
                                <div class="md:hidden text-xs" data-mobile-delivery>
                                    {{ $event->created_at->format('d.m H:i') }} · {{ __(ucfirst($event->status)) }}
                                    · MAX {{ $event->recipients_sent }}/{{ $event->recipients_total }}
                                </div>
                            </flux:table.cell>
                            <flux:table.cell class="max-md:hidden">{{ $event->channel }}</flux:table.cell>
                            <flux:table.cell class="max-md:hidden">
                                <div>{{ $event->rule_title ?? $event->rule }}</div>
                                @if ($event->rule_title !== null && $event->rule_title !== $event->rule)
                                    <flux:text class="text-xs">{{ $event->rule }}</flux:text>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell class="max-md:hidden">
                                <flux:badge
                                    color="{{ match ($event->status) {
                                        'completed' => 'green',
                                        'failed' => 'red',
                                        'skipped' => 'amber',
                                        default => 'blue',
                                    } }}"
                                    size="sm"
                                >
                                    {{ __(ucfirst($event->status)) }}
                                </flux:badge>
                            </flux:table.cell>
                            <flux:table.cell class="max-md:hidden">
                                {{ $event->recipients_sent }} / {{ $event->recipients_total }}
                            </flux:table.cell>
                            <flux:table.cell class="max-md:hidden">{{ $event->observations_count }}</flux:table.cell>
                            <flux:table.cell>
                                <flux:modal.trigger name="event-details">
                                    <flux:button
                                        wire:click="showDetails({{ $event->id }})"
                                        tooltip="{{ __('Details') }}"
                                        variant="subtle"
                                        class="cursor-pointer"
                                        icon="eye"
                                        size="sm"
                                    />
                                </flux:modal.trigger>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </div>

        <flux:pagination :paginator="$this->events" />
    @else
        <flux:callout
            class="mt-5"
            variant="secondary"
            icon="information-circle"
            heading="{{ __($filter === 'all' ? 'The event history is empty...' : 'No events match the selected status...') }}"
        />
    @endif

    <flux:modal name="event-details">
        @if ($this->selectedEvent !== null)
            <div class="space-y-6">
                <flux:heading size="lg">
                    {{ __('Event details') }} #{{ $this->selectedEvent->id }}
                </flux:heading>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <flux:text>{{ __('Received at') }}</flux:text>
                        <flux:heading size="sm">
                            {{ $this->selectedEvent->created_at->format('d.m.Y H:i:s') }}
                        </flux:heading>
                    </div>

                    <div>
                        <flux:text>{{ __('Processed at') }}</flux:text>
                        <flux:heading size="sm">
                            {{ $this->selectedEvent->processed_at?->format('d.m.Y H:i:s') ?? __('Not processed yet') }}
                        </flux:heading>
                    </div>

                    <div>
                        <flux:text>{{ __('Camera name') }}</flux:text>
                        <flux:heading size="sm">{{ $this->selectedEvent->camera_name }}</flux:heading>
                    </div>

                    <div>
                        <flux:text>{{ __('Camera record') }}</flux:text>
                        <flux:heading size="sm">
                            {{ $this->selectedEvent->camera_id === null ? __('Deleted camera') : '#' . $this->selectedEvent->camera_id }}
                        </flux:heading>
                    </div>

                    <div>
                        <flux:text>{{ __('Channel') }}</flux:text>
                        <flux:heading size="sm">{{ $this->selectedEvent->channel }}</flux:heading>
                    </div>

                    <div>
                        <flux:text>{{ __('Rule') }}</flux:text>
                        <flux:heading size="sm">{{ $this->selectedEvent->rule }}</flux:heading>
                    </div>

                    <div>
                        <flux:text>Заголовок уведомления</flux:text>
                        <flux:heading size="sm">
                            {{ $this->selectedEvent->rule_title ?? $this->selectedEvent->rule }}
                        </flux:heading>
                    </div>

                    <div>
                        <flux:text>{{ __('Status') }}</flux:text>
                        <flux:heading size="sm">{{ __(ucfirst($this->selectedEvent->status)) }}</flux:heading>
                    </div>

                    <div>
                        <flux:text>{{ __('Delivery') }}</flux:text>
                        <flux:heading size="sm">
                            {{ $this->selectedEvent->recipients_sent }} /
                            {{ $this->selectedEvent->recipients_total }}
                        </flux:heading>
                    </div>

                    <div class="sm:col-span-2">
                        <flux:text>{{ __('Failure type') }}</flux:text>
                        <flux:heading size="sm">
                            {{ $this->selectedEvent->failure_type ?? __('None') }}
                        </flux:heading>
                    </div>
                </div>

                @if ($this->selectedEvent->deliveries->isNotEmpty())
                    <section class="space-y-3">
                        <flux:heading>Доставка MAX · {{ $this->selectedEvent->recipients_total }} получателей</flux:heading>
                        @php($counts = $this->selectedEvent->deliveries->countBy('status'))
                        <div class="flex flex-wrap gap-2">
                            @foreach (MaxDelivery::LABELS as $state => $label)
                                <flux:badge size="sm">{{ $label }} · {{ $counts->get($state, 0) }}</flux:badge>
                            @endforeach
                        </div>
                        @error('delivery') <flux:text variant="danger">{{ $message }}</flux:text> @enderror
                        @foreach ($this->selectedEvent->deliveries as $delivery)
                            <div wire:key="delivery-{{ $delivery->id }}" class="space-y-2 border-t pt-2">
                                <flux:heading size="sm">Клиент #{{ $delivery->client_id }} · {{ MaxDelivery::LABELS[$delivery->status] }} · попыток {{ $delivery->attempts }}</flux:heading>
                                <flux:text>
                                    {{ $delivery->error_code }}
                                    @if ($when = $delivery->delivered_at ?? $delivery->next_attempt_at)
                                        {{ $delivery->delivered_at ? ($delivery->message_id ? 'Ответ MAX' : 'Подтверждено оператором') : 'Следующая попытка' }}
                                        {{ date('d.m.Y H:i:s T', $when) }}
                                    @endif
                                </flux:text>
                                @foreach ($delivery->decisions as $entry)
                                    <flux:text>Оператор #{{ $entry['operator_id'] }} · {{ date('d.m.Y H:i:s T', $entry['at']) }} · {{ $entry['decision'] }} · {{ $entry['error'] }}</flux:text>
                                @endforeach
                                @if ($this->selectedEvent->status === 'failed')
                                    @if ($delivery->status === 'unknown')
                                        <flux:text>Сначала проверьте диалог MAX. Если результат неясен, оставьте доставку без изменений.</flux:text>
                                        <flux:button size="xs" wire:click="reviewDelivery({{ $delivery->id }}, {{ $delivery->attempts }}, 'confirmed_sent')"
                                            wire:confirm="Вы нашли это сообщение в MAX? Доставка будет отмечена вручную без отправки.">Сообщение найдено</flux:button>
                                    @endif
                                    @if (in_array($delivery->status, ['failed', 'unknown'], true) && !$this->selectedEvent->images_removed_at)
                                        <flux:button size="xs" wire:click="reviewDelivery({{ $delivery->id }}, {{ $delivery->attempts }}, '{{ $delivery->status === 'unknown' ? 'confirmed_absent' : 'retry' }}')"
                                            wire:confirm="Вы проверили, что сообщение отсутствует в MAX? Разрешить повтор для клиента #{{ $delivery->client_id }}? При ошибке сверки возможен дубль.">Повторить только этому клиенту</flux:button>
                                    @endif
                                @endif
                            </div>
                        @endforeach
                    </section>
                @endif

                <div class="space-y-3">
                    <flux:heading size="sm">Наблюдения ({{ $this->selectedEvent->observations->count() }})</flux:heading>
                    @forelse ($this->selectedEvent->observations as $observation)
                        <dl class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                            <div><dt>Источник</dt><dd>{{ $observation->source_name }} · {{ CameraEventSource::TRANSPORTS[$observation->transport] }}</dd></div>
                            <div><dt>Происхождение аналитики</dt><dd>{{ CameraEventSource::ANALYTICS_ORIGINS[$observation->analytics_origin] }}</dd></div>
                            <div><dt>Канал источника</dt><dd>{{ $observation->source_channel ?? 'Не предоставлен' }}</dd></div>
                            <div><dt>Получено сервером</dt><dd>{{ $observation->received_at->setTimezone(config('app.timezone'))->format('d.m.Y H:i:s') }}</dd></div>
                            <div><dt>Время устройства ({{ config('app.timezone') }})</dt><dd>{{ $observation->occurred_at?->setTimezone(config('app.timezone'))->format('d.m.Y H:i:s') ?? 'Не предоставлено' }}</dd></div>
                        </dl>
                    @empty
                        <flux:text>Источник неизвестен. Сведения о наблюдениях не предоставлены.</flux:text>
                    @endforelse
                </div>

                <div class="space-y-3">
                    <flux:heading size="sm">Изображения</flux:heading>
                    @if ($this->selectedEvent->image_cleanup !== null)
                        <flux:text>Архив очищается.</flux:text>
                    @elseif ($this->selectedEvent->images_removed_at !== null)
                        <flux:text>Изображения удалены по сроку хранения.</flux:text>
                    @else
                        @forelse ($this->selectedEvent->images as $image)
                            <div>
                                <flux:heading size="sm">
                                    {{ CameraEventImage::LABELS[$image->kind] }}
                                    @if ($image->selected_for_max)
                                        · Подготовлено для MAX
                                    @endif
                                </flux:heading>
                                <flux:text>
                                    {{ $image->width }} × {{ $image->height }} px · {{ number_format($image->size_bytes / 1024, 1, ',', ' ') }} КиБ
                                    @if ($image->observation)
                                        · Наблюдение #{{ $image->observation->id }}
                                        · Получено {{ $image->observation->received_at->setTimezone(config('app.timezone'))->format('d.m.Y H:i:s') }}
                                    @endif
                                </flux:text>
                                @if ($image->validation_status === 'quarantined')
                                    <flux:text>Приватный карантин · {{ $image->correction_profile }}</flux:text>
                                @elseif (app(CameraEventImageStore::class)->exists($image))
                                    <a class="text-sm underline" target="_blank" rel="noopener noreferrer"
                                        href="{{ route('events.images.show', [$this->selectedEvent, $image]) }}">Открыть JPEG</a>
                                @else
                                    <flux:text>Файл недоступен.</flux:text>
                                @endif
                            </div>
                        @empty
                            <flux:text>Архивных изображений нет.</flux:text>
                        @endforelse
                    @endif
                </div>

                <div class="flex">
                    <flux:spacer />
                    <flux:modal.close>
                        <flux:button class="cursor-pointer">{{ __('Close') }}</flux:button>
                    </flux:modal.close>
                </div>
            </div>
        @endif
    </flux:modal>

    <flux:modal name="clear-event-history" class="max-w-lg">
        <form wire:submit="clearProcessedHistory" class="space-y-6">
            <div>
                <flux:heading size="lg">Очистить обработанную историю?</flux:heading>
                <flux:text class="mt-2">
                    Будут безвозвратно удалены завершённые, пропущенные и неуспешные события.
                    События со статусом «Ожидает» останутся в истории и очереди.
                </flux:text>
            </div>

            <div class="flex gap-3">
                <flux:spacer />
                <flux:modal.close>
                    <flux:button class="cursor-pointer">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="danger" class="cursor-pointer">
                    Очистить
                </flux:button>
            </div>
        </form>
    </flux:modal>
</div>
