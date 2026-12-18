<?php

use App\Models\MaxBotSetting;
use App\Services\MaxClient;
use Flux\Flux;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Настройка MAX-бота')] class extends Component
{
    public string $token = '';

    public ?string $botName = null;

    public ?string $botUsername = null;

    public ?int $botUserId = null;

    public function mount(): void
    {
        $this->loadCurrentBot();
    }

    public function updateBot(MaxClient $maxClient): void
    {
        $validated = $this->validate([
            'token' => ['required', 'string', 'max:4096'],
        ]);

        $this->reset('token');

        try {
            $bot = $maxClient->inspectBot($validated['token']);
        } catch (ConnectionException|RequestException|\UnexpectedValueException $error) {
            // Only display local messages. A remote error body can echo credentials.
            $this->addError('token', match (true) {
                $error instanceof RequestException => match ($error->response->status()) {
                    401 => 'MAX отклонил токен. Вставьте действующий токен бота без префикса и кавычек.',
                    403 => 'MAX запретил доступ. Проверьте права и статус бота в MAX.',
                    429 => 'Слишком много запросов к MAX. Повторите проверку позже.',
                    default => 'Ошибка API MAX. Повторите проверку позже.',
                },
                $error->getMessage() === 'max_bot_ca_unavailable' => 'Недоступен доверенный сертификат MAX. Проверьте файл max-bot.pem на сервере.',
                $error->getMessage() === 'outbound_tls_verification_failed' => 'Не удалось проверить TLS-сертификат MAX. Проверьте сертификаты и время на сервере.',
                $error->getMessage() === 'max_token_format' => 'Вставьте только токен бота без пробелов и переносов строк.',
                $error instanceof ConnectionException, $error->getMessage() === 'destination_dns_unavailable' => 'Нет соединения с MAX. Проверьте DNS и доступ сервера к интернету.',
                in_array($error->getMessage(), ['max_bot_origin_denied', 'max_address_denied'], true) => 'Сетевая политика отклонила адрес MAX. Проверьте MAX_BASE_URL и DNS.',
                default => 'MAX не вернул данные бота. Проверьте, что токен принадлежит боту.',
            });

            return;
        }

        MaxBotSetting::updateOrCreate(
            ['id' => MaxBotSetting::CURRENT_ID],
            [
                'token' => $validated['token'],
                'bot_user_id' => $bot['user_id'],
                'bot_name' => $bot['name'],
                'bot_username' => $bot['username'],
            ],
        );

        $this->loadCurrentBot();

        Flux::toast(variant: 'success', text: 'MAX-бот подключён.');
    }

    private function loadCurrentBot(): void
    {
        $setting = MaxBotSetting::find(MaxBotSetting::CURRENT_ID);

        $this->botName = $setting?->bot_name;
        $this->botUsername = $setting?->bot_username;
        $this->botUserId = $setting?->bot_user_id;
    }
}; ?>

<section class="w-full max-w-2xl">
    <flux:heading size="xl" level="1">Настройки MAX</flux:heading>
    <flux:subheading class="mt-2">
        Один бот отправляет уведомления со всех камер.
        <flux:link href="https://dev.max.ru/docs/chatbots/bots-create/create" target="_blank" rel="noopener noreferrer">Как создать бота в MAX</flux:link>
    </flux:subheading>

    <div class="mt-6 rounded-xl bg-white p-6 shadow-sm ring-1 ring-zinc-950/5 dark:bg-zinc-900 dark:ring-white/10">
        @if ($botName !== null)
            <div class="mb-6 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                <flux:heading size="sm">Подключённый бот</flux:heading>
                <flux:text class="mt-1">
                    {{ $botName }}
                    @if ($botUsername !== null)
                        ({{ '@' . $botUsername }})
                    @endif
                </flux:text>
                <flux:text class="mt-1 text-xs">ID: {{ $botUserId }}</flux:text>
            </div>
        @else
            <flux:callout class="mb-6" icon="information-circle">
                Бот ещё не сохранён в приложении. До этого момента используется токен из окружения, если он задан.
            </flux:callout>
        @endif

        <form wire:submit="updateBot" class="space-y-6">
            <flux:input
                wire:model="token"
                label="Новый токен бота"
                type="password"
                required
                autocomplete="new-password"
                description="Вставьте только токен без MAX_TOKEN= и Bearer. Проверка не отправляет сообщений. Токен сохраняется в зашифрованном виде."
            />

            <flux:button variant="primary" type="submit">
                {{ $botName === null ? 'Подключить бота' : 'Заменить бота' }}
            </flux:button>
        </form>
    </div>
</section>
