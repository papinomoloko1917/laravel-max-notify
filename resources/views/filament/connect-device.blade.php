<x-filament-panels::page>
    <script src="{{ asset('js/dahua-connect.js') }}"></script>
    @include('filament.connect-style')
    @php
        $recorders = request()->boolean('choose') ? \App\Models\DahuaDevice::where('device_type','nvr')->orderBy('name')->get(['id','name']) : collect();
    @endphp
    @if($recorders->isNotEmpty())
        <section class="dh"><div class="dh-box dh-choice">
            <h1>Добавить камеру</h1>
            <a class="dh-link" href="{{ \App\Filament\Pages\ConnectDevice::getUrl() }}"><x-heroicon-o-plus-circle /> Подключить новое устройство</a>
            <p class="dh-muted">Добавить камеры существующего регистратора</p>
            @foreach($recorders as $device)
                <a href="{{ \App\Filament\Pages\ConnectDevice::getUrl(['device'=>$device->id]) }}"><x-heroicon-o-server /> {{ $device->name }}</a>
            @endforeach
        </div></section>
    @else
    <div wire:ignore class="dh" x-data="dahuaConnect({{ request()->integer('device') ?: 'null' }}, '/admin/connect-device', '{{ \App\Filament\Resources\DahuaDevices\DahuaDeviceResource::getUrl() }}')" x-cloak>
        <section class="dh-box dh-connect" x-show="step === 1">
            <div class="dh-mark"><x-heroicon-o-video-camera /></div>
            <h1 x-text="device ? 'Добавим камеры' : 'Подключим ваше устройство'"></h1>
            <p class="dh-muted" x-show="!device">Добавьте видеорегистратор или IP-камеру Dahua</p>
            <form method="post" x-ref="form" x-on:submit.prevent="connect">
                <fieldset x-show="!device" :disabled="!!device">
                    <label>IP-адрес или домен
                        <input name="address" required maxlength="2048" placeholder="Например, 192.168.1.100" autocapitalize="off" spellcheck="false" autocomplete="off">
                    </label>
                    <label>Логин
                        <input name="username" required maxlength="255" autocomplete="off" placeholder="Логин устройства" autocapitalize="off" spellcheck="false">
                    </label>
                    <label>Пароль
                        <span class="dh-pass">
                            <input name="password" x-ref="password" :type="visible ? 'text' : 'password'" type="password" required autocomplete="new-password" maxlength="255" placeholder="Пароль устройства">
                            <button type="button" x-on:click="visible = !visible" :aria-label="visible ? 'Скрыть пароль' : 'Показать пароль'">
                                <x-heroicon-o-eye x-show="!visible" /><x-heroicon-o-eye-slash x-show="visible" />
                            </button>
                        </span>
                    </label>
                    <details>
                        <summary>Дополнительные настройки <x-heroicon-m-chevron-down /></summary>
                        <div class="dh-row">
                            <label>Протокол<select name="scheme"><option value="http">HTTP</option><option value="https">HTTPS</option></select></label>
                            <label>Порт<input name="port" inputmode="numeric" type="number" min="1" max="65535" placeholder="Автоматически"></label>
                        </div>
                    </details>
                </fieldset>
                <p class="dh-err" role="alert" x-show="error" x-text="error"></p>
                <a x-show="existing" :href="existing" class="dh-link">Добавить камеры к устройству</a>
                <button class="dh-primary" :disabled="busy" type="submit">
                    <x-filament::loading-indicator x-show="busy" />
                    <span x-text="busy ? 'Ищем камеры…' : device ? 'Попробовать ещё раз' : 'Продолжить'"></span>
                    <x-heroicon-m-arrow-right x-show="!busy" />
                </button>
                <a class="dh-later" :href="devices">Отмена</a>
            </form>
        </section>

        <section x-show="step === 2" :class="single && 'dh-box dh-single'">
            <button type="button" class="dh-back" x-on:click="back" :disabled="busy"><x-heroicon-m-chevron-left /> Назад</button>
            <h1 x-text="single ? 'Добавим камеру' : 'Какие камеры добавить?'"></h1>
            <div class="dh-bar" x-show="!single">
                <div class="dh-info">
                    <div class="dh-edit">
                        <input aria-label="Название устройства" maxlength="255" x-model="name" x-ref="name" :readonly="!!device" :style="'width:'+ Math.min(42,Math.max(9,name.length+2))+'ch'">
                        <button x-show="!device" aria-label="Переименовать устройство" x-on:click="$refs.name.select()"><x-heroicon-m-pencil /></button>
                    </div>
                    <span class="dh-muted" x-text="connected ? count(connected, ['камера подключена','камеры подключены','камер подключено']) : 'Нет подтверждённых подключений'"></span>
                </div>
                <div class="dh-links" x-show="cards.length">
                    <button class="dh-link" x-on:click="select(true)">Выбрать все</button>
                    <button class="dh-link" x-on:click="select(false)" :disabled="!selected.length">Снять выбор</button>
                </div>
            </div>
            <div class="dh-grid">
                <template x-for="card in shown" :key="card.number">
                    <article class="dh-tile" :class="card.selected && !single && 'dh-selected'">
                        <button type="button" class="dh-photo" :disabled="single || !card.selectable" :aria-pressed="card.selected" :aria-label="'Камера '+card.number" x-on:click="card.selected = !card.selected">
                            <template x-if="card.photo"><img :src="card.photo" alt=""></template>
                            <span class="dh-placeholder" x-show="!card.photo">
                                <x-filament::loading-indicator x-show="card.preview && !card.failed" />
                                <x-heroicon-o-video-camera-slash x-show="!card.preview || card.failed" />
                                <span x-show="!card.preview || card.failed" x-text="card.failed ? 'Снимок недоступен' : card.message"></span>
                            </span>
                            <span class="dh-tick" x-show="card.selectable && !single"><x-heroicon-m-check x-show="card.selected" /></span>
                        </button>
                        <div class="dh-caption">
                            <div class="dh-edit">
                                <input maxlength="255" :aria-label="'Название камеры '+card.number" x-model="card.title" :readonly="!card.selectable">
                                <button x-show="card.selectable" :aria-label="'Переименовать камеру '+card.number" x-on:click="$el.previousElementSibling.select()"><x-heroicon-m-pencil /></button>
                            </div>
                            <span class="dh-muted" x-show="!single" x-text="'Канал '+card.number"></span>
                        </div>
                    </article>
                </template>
            </div>
            <div class="dh-more" x-show="cards.length > connected && connected && !single">
                <button class="dh-link" x-on:click="expanded = !expanded; if (expanded) loadPhotos(draft)" x-text="expanded ? 'Скрыть остальные каналы' : 'Показать остальные каналы'"></button>
            </div>
            <p class="dh-muted" x-show="!cards.length">Список камер недоступен. Камеры можно добавить позже.</p>
            <footer class="dh-bottom">
                <p class="dh-err" role="alert" x-show="error" x-text="error"></p>
                <div>
                    <button x-show="!device && !single && !selected.length" :disabled="busy" class="dh-link" x-on:click="save(true)">Сохранить только устройство</button>
                    <button class="dh-primary" :disabled="busy || !selected.length" x-on:click="next()">
                        <x-filament::loading-indicator x-show="busy" />
                        <span x-text="busy ? 'Сохраняем…' : 'Продолжить'"></span>
                    </button>
                </div>
            </footer>
        </section>

        @include('filament.connect-recipients')
        <section x-show="step === 4"  class="dh-box dh-success">
            <div class="dh-mark"><x-heroicon-o-check /></div>
            <h1>Устройство подключено</h1>
            <p x-text="name"></p>
            <p x-show="created.length" class="dh-muted" x-text="'Получателей — ' + totalPeople"></p>
            <p class="dh-total" x-text="created.length ? count(created.length, ['камера добавлена','камеры добавлены','камер добавлено']) : 'Камеры можно добавить позже.'"></p>
            <p class="dh-muted" x-show="created.length"><span x-text="created.length === 1 ? 'Камера добавлена. Осталось настроить события.' : 'Камеры добавлены. Осталось настроить события.'"></span>
                <span x-show="!totalPeople">Получателей можно выбрать позже.</span></p>
            <button x-show="created.length && !chooser" class="dh-primary" x-on:click="created.length > 1 ? chooser = true : location.assign(recipient)">Настроить события</button>
            <div x-show="chooser">
                <label>С какой камеры начать?
                    <select x-model="recipient"><template x-for="camera in created" :key="camera.url"><option :value="camera.url" x-text="camera.name"></option></template></select>
                </label>
                <a class="dh-primary" :href="recipient">Открыть настройки камеры</a>
            </div>
            <a :class="created.length ? 'dh-later' : 'dh-primary'" :href="devices" x-text="created.length ? 'Сделать это позже' : 'К устройствам'"></a>
        </section>
    </div>
    @endif
</x-filament-panels::page>
