# Аудит зависимостей Phase 1

11 декабря 2026 года, Composer 2.11.2, исходная ревизия `c9a85af`. Полные идентификаторы advisories, затронутые диапазоны и первичные ссылки сохранены в [исходном JSON](phase1-composer-before.json). Исходный lock содержал 86 advisories в 17 пакетах, в том числе 82 в 15 production-пакетах.

| Пакет | Зависимость | Advisories | Было → стало | Где влияет на проект |
| --- | --- | ---: | --- | --- |
| `laravel/framework` | Прямая | 29 | 13.31.0 → 13.46.0 | Валидация, роутинг, прокси, Blade, Eloquent и сброс пароля обслуживают рабочие запросы. Проверены HTTP, Livewire и Fortify. Проблема `exists` для MySQL/MariaDB не относится к PostgreSQL. |
| `livewire/livewire` | Прямая | 1 | 4.4.4 → 4.4.12 | Livewire обслуживает старую панель. Прикладных методов с сочетанием атрибутов `Authorize` и `Json` нет. Исправление устанавливается до подключения Filament. |
| `guzzlehttp/guzzle` | Laravel, также Boost | 5 | 8.2.0 → 8.7.0 | Разбор HTTP-ответов и URL касается Dahua и MAX. Остальные сценарии зависят от stream handler или прокси. Исправление библиотек не заменяет проверку разрешённых адресов назначения. |
| `league/commonmark` | Laravel | 4 | 2.10.1 → 2.10.12 | Сценарии требуют обработки недоверенного Markdown. IVS и MAX в текущем потоке его не разбирают. |
| `nesbot/carbon` | Laravel | 2 | 3.13.2 → 3.15.2 | Форматы дат задаются приложением. Внешние строки длительности в CarbonInterval в действующем webhook не передаются. |
| `symfony/http-foundation` | Laravel | 6 | 8.1.6 → 8.2.1 | Разбор входящих HTTP-запросов и заголовков используется. Ряд записей относится к специфичным настройкам прокси и защиты маршрутов. |
| `symfony/http-kernel` | Laravel | 2 | 8.1.6 → 8.1.14 | Сценарии относятся к Symfony inline fragments и доверенным заголовкам. В прикладных маршрутах fragments не используются. |
| `symfony/routing` | Laravel | 3 | 8.1.6 → 8.1.14 | Laravel использует маршрутизацию и генерацию URL. Сценарии зависят от передачи недоверенных параметров хоста. |
| `symfony/mailer`, `symfony/mime` | Laravel | 3 | 8.1.5 → 8.1.14, 8.1.6 → 8.2.1 | Два сценария связаны с SMTP STARTTLS, один с именами MIME-параметров. Уведомления MAX используют HTTP, а в production-шаблоне почта работает через `log`. |
| `symfony/serializer` | Fortify → passkeys → WebAuthn | 5 | 8.1.6 → 8.1.14 | Сценарии требуют недоверенного CSV, Data URI или десериализации объектов. Эти пути в прикладном webhook или панели отсутствуют. |
| `spomky-labs/cbor-php`, `spomky-labs/pki-framework` | Fortify → passkeys → WebAuthn | 13 | 3.3.4 → 3.5.0, 1.6.2 → 1.6.4 | Риски требуют разбора недоверенного CBOR или проверки сертификатов PKI библиотекой. Passkeys в конфигурации Fortify выключены. |
| `web-auth/cose-lib`, `web-auth/webauthn-lib` | Fortify → passkeys | 9 | 4.7.1 → 4.9.0, 5.3.8 → 5.3.18 | Сценарии относятся к проверке COSE, регистрации WebAuthn и attestation. Действующий вход Fortify использует пароль. |
| `laravel/mcp` | Boost, dev | 3 | 0.9.4 → 1.4.0 | Риски связаны с удалённым MCP и OAuth. Пакет разработки исключён из production-образа. |
| `symfony/yaml` | Sail / Roster, dev | 1 | 8.1.6 → 8.1.14 | Риск возникает при разборе недоверенного YAML. Пакет не входит в production-образ. |

`composer why --locked` показал происхождение пакетов. `composer prohibits --locked` подтвердил необходимость обновить Laravel Prompts для Laravel 13.46, а также CBOR и COSE для исправленного WebAuthn. Boost поднят с 2.8.0 до 2.11.1, поскольку прежнее ограничение не допускало исправленный MCP. Выполнено адресное обновление перечисленных пакетов с `--with-all-dependencies --minimal-changes`. Laravel, Livewire и прочие прямые пакеты сохранили свои major-ветки. Смена major у транзитивного MCP позволяет применить исправление.

Повторный [Composer Audit после адресного обновления](phase1-composer-updated.json) вернул **0 advisories**. [Финальный Composer Audit с Filament](phase1-composer-final.json) также вернул **0 advisories**. Исключения и отключение Composer Audit не применялись. Результат отражает состояние базы advisories на дату проверки. Он не подтверждает безопасность произвольных исходящих URL и остальных прикладных границ.

JS lock-файл сохранён. Повторный `npm ci` в Phase 1 подтвердил шесть записей из Phase 0 в дереве сборки Vite+/Vitest (четыре moderate и две high), включая `ws`. Эти инструменты не устанавливаются в финальный PHP-FPM/Caddy runtime. Исправления этого дерева требуют отдельной проверки сборки и режима разработки.
