# Технологический стек max-notify

Инвентаризация от 11 декабря 2026 года после локальной реализации Phase 1 на базе `c9a85af`. Версии библиотек указаны по lock-файлам. Текущие версии рантайма и теги Docker приведены отдельно.

## Установлено и проверено

| Компонент | Версия или конфигурация | Назначение |
| --- | --- | --- |
| PHP | Sail 8.5.13. Production использует PHP 8.5 из `php:8.5-fpm-bookworm`. Хост по умолчанию использует 8.4.17, в CI настроена 8.5. | Приложение, очередь, scheduler |
| Laravel Framework | 13.46.0 | HTTP, Eloquent, очередь, scheduler, криптография |
| Fortify | 1.39.0 | Вход, сброс и подтверждение пароля |
| Filament | 5.12.5 | Панель `/admin`, обзор, камеры и клиенты |
| Livewire / Flux UI / Blaze | 4.4.12 / 2.19.0 / 1.0.18 | Livewire обслуживает Filament, Flux используется в формах Fortify, настройках, правилах и журнале |
| Guzzle | 8.7.0 | HTTP, Digest для Dahua, вызовы MAX через обязательный `ext-curl` |
| PostgreSQL | `postgres:18-alpine`, проверен 18.7 | Данные, очередь, cache/locks, сессии |
| GD / FreeType | `ext-gd` обязателен. JPEG и FreeType включены в Sail, CI и production. | Валидация, crop и композиция JPEG с DejaVu Sans |
| Tailwind CSS / плагин Vite | 4.3.3 / 4.3.3 | Стили |
| Vite+ / Vite alias / Laravel Vite plugin | 0.3.3 / 0.3.3 / 3.2.0 | Сборка frontend |
| Node.js / npm | Хост 22.20.0 / 10.9.3. CI, Sail и production build используют ветку 24. CI устанавливает frontend из lock-файла через `npm ci`. | Установка и сборка frontend |
| Pest / Laravel plugin / PHPUnit | 5.1.4 / 5.0.1 / 13.3.2 | Unit и feature-тесты |
| Pint / Larastan / PHPStan | 1.32.2 / 3.11.0 / 2.2.13 | Форматирование и статический анализ уровня 7 |
| Sail | 1.67.0 | Локальные контейнеры, worker и scheduler |
| Docker Engine / Compose | 29.9.3 / 5.7.1 в аудитном окружении | Сборка и запуск |
| Caddy | `caddy:2.10-alpine` в Dockerfile | HTTPS, проксирование к FPM, статика и исключение webhook из access log |
| Composer | 2.11.2 в Sail, 2.8.11 на хосте. Тег `composer:2` в production build. | PHP-зависимости |

Минимум для текущей рабочей сборки проверяется командой `composer check-platform-reqs`. В CI явно включены `bcmath`, `curl`, `dom`, `fileinfo`, `gd`, `intl`, `mbstring`, `pdo_pgsql`, `xml` и `zip`. `intl` нужен Filament, `pdo_pgsql` — PostgreSQL. `filament:assets` запускается после Composer autoload и при сборке Docker-образа. Frontend Starter Kit собирается Vite+. Production запускает PHP и Caddy со статическими ассетами, dev tooling Node.js остаётся в стадии сборки. [Сетевая политика](NETWORK_SECURITY.md)

Filament установлен официальным пакетом `filament/filament:^5.0` с `--panels` и адаптацией провайдера. Livewire остался в ветке 4.x. Полные результаты обновления зависимостей приведены в [отчёте аудита](audits/PHASE_1.md). [Установка Filament 5](https://filamentphp.com/docs/5.x/introduction/installation)

## Целевые изменения

- **Go и NetSDK** — условные технологии интеграции для постоянного SDK-соединения, callback и восстановления. Потребность зависит от аппаратной проверки. Redis, отдельный брокер, объектное хранилище и дополнительный frontend-рантайм не требуются при текущих данных о нагрузке.

Существующие PostgreSQL и общий Docker volume достаточны для журнала, очереди и приватного хранения. Adminer остаётся локальной утилитой. Postman используется для ручной проверки контрактов, Pest и `Http::fake()` — для регрессий.
