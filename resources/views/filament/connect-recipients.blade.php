<section class="dh-box dh-people" x-show="step === 3">
    <button class="dh-back" x-on:click="step = 2; error = ''; window.scrollTo(0,0)" :disabled="busy"><x-heroicon-m-chevron-left /> Назад</button>
    <h1>Кому отправлять уведомления?</h1>
    <p class="dh-muted" x-show="!people.length">Пока нет получателей. Добавьте первого получателя или сделайте это позже.</p>
    <div x-show="people.length">
        <p class="dh-muted" x-show="selected.length > 1 && !individual">Общий список для всех выбранных камер</p>
        <label x-show="individual">Камера
            <select x-model.number="current">
                <template x-for="c in selected" :key="c.number"><option :value="c.number" x-text="c.title + ' · ' + (c.clients || []).length"></option></template>
            </select>
        </label>
        <label x-show="people.length > 8"><input type="search" placeholder="Поиск по имени" aria-label="Поиск получателей" x-model="search"></label>
        <div class="dh-bar">
            <button class="dh-link" x-on:click="pick(matches.map(person => person.id))" x-text="search ? 'Выбрать найденных' : 'Выбрать всех'"></button>
            <button class="dh-link" x-on:click="pick([])" :disabled="!chosen.length">Снять выбор</button>
        </div>
        <div class="dh-contacts">
            <template x-for="person in matches" :key="person.id">
                <label class="dh-option">
                    <input type="checkbox" :checked="chosen.includes(person.id)" x-on:change="togglePerson(person.id)">
                    <span x-text="person.name"></span>
                </label>
            </template>
            <p class="dh-muted" x-show="!matches.length">Никого не нашли</p>
        </div>
    </div>
    <button class="dh-link dh-row" x-on:click="modalError=''; $refs.modal.showModal()"><x-heroicon-o-plus /> Добавить получателя</button>
    <dialog x-ref="modal" class="dh-box">
        <h2>Добавить получателя</h2>
        <form x-on:submit.prevent="createPerson" method="post">
            <label>Имя<input required name="name" maxlength="255" autofocus></label>
            <label>ID чата MAX<input required name="max_chat_id" pattern="-?[0-9]+" maxlength="20"></label>
            <p class="dh-muted">Получатель сохранится в общем списке.</p>
            <p role="alert" class="dh-err" x-text="modalError" x-show="modalError"></p>
            <button class="dh-primary" type="submit" :disabled="busy">Сохранить получателя</button>
            <button class="dh-later" type="button" x-on:click="$refs.modal.close()" :disabled="busy">Отмена</button>
        </form>
    </dialog>
    <button class="dh-extra" x-show="selected.length > 1 && people.length" x-on:click="customize()" x-text="individual ? 'Вернуться к общему списку' : 'Настроить отдельно для каждой камеры'"></button>
    <details>
        <summary>Настроить время уведомлений <x-heroicon-m-chevron-down /></summary>
        <div class="dh-row">
            <label>С<input type="time" x-model="from"></label>
            <label>До<input type="time" x-model="until"></label>
        </div>
        <button class="dh-link dh-row" x-on:click="from = until = ''">Круглосуточно</button>
    </details>
    <p x-text="error" class="dh-err" role="alert" x-show="error"></p>
    <button class="dh-primary" :disabled="busy" x-on:click="save()" x-text="busy ? 'Сохраняем…' : button"></button>
    <button class="dh-later" :disabled="busy" x-on:click="save(false,true)">Пропустить и добавить без получателей</button>
</section>
