# Технологический стек max-notify

Инвентаризация от 11 декабря 2026 года по ревизии `3fdd703`. Версии библиотек указаны по lock-файлам. Текущие версии рантайма и теги Docker приведены отдельно.

## Установлено и проверено

| Компонент | Версия или конфигурация | Назначение |
| --- | --- | --- |
| PHP | Sail 8.5.12. В production-образе аудита 8.5.13 из `php:8.5-fpm-bookworm`. Хост по умолчанию использует 8.4.17, в CI настроена 8.4. | Приложение, очередь, scheduler |
| Laravel Framework | 13.31.0 | HTTP, Eloquent, очередь, scheduler, криптография |
| Fortify | 1.39.0 | Вход, сброс и подтверждение пароля |
| Livewire / Flux UI / Blaze | 4.4.4 / 2.19.0 / 1.0.18 | Текущие административные страницы и компоненты |
| Guzzle | 8.2.0 | HTTP, Digest для Dahua, вызовы MAX |
| PostgreSQL | `postgres:18-alpine`, проверен 18.6 | Данные, очередь, cache/locks, сессии |
| GD | `php8.5-gd` в Sail. Отсутствует в production Dockerfile. | Расширение доступно в разработке, композиция JPEG запланирована |
| Tailwind CSS / плагин Vite | 4.3.3 / 4.3.3 | Стили |
| Vite+ / Vite alias / Laravel Vite plugin | 0.3.3 / 0.3.3 / 3.2.0 | Сборка frontend |
| Node.js / npm | Хост 22.20.0 / 10.9.3. CI использует ветку 22, Sail и production build используют ветку 24. | Установка и сборка frontend |
| Pest / Laravel plugin / PHPUnit | 5.1.4 / 5.0.1 / 13.3.2 | Unit и feature-тесты |
| Pint / Larastan / PHPStan | 1.31.1 / 3.11.0 / 2.2.13 | Форматирование и статический анализ уровня 7 |
| Sail | 1.67.0 | Локальные контейнеры, worker и scheduler |
| Docker Engine / Compose | 29.9.3 / 5.7.1 в аудитном окружении | Сборка и запуск |
| Caddy | `caddy:2.10-alpine` в Dockerfile | HTTPS, проксирование к FPM, статика и исключение webhook из access log |
| Composer | 2.8.11 на хосте. Тег `composer:2` в production build. | PHP-зависимости |

Установленный список версий Composer совпал с `composer.lock`. Основные frontend-пакеты в `node_modules` соответствовали `package-lock.json`. Ограничение корневого `composer.json` для PHP указано как `^8.3`, однако текущий Pest требует PHP 8.4 и фактический рабочий контейнер уже использует 8.5. Настройки PHP и PostgreSQL в CI следует согласовать с runtime.

## Целевые изменения

- **Filament 5** — панель, ресурсы, отношения, формы, таблицы и виджеты. Установка в действующем Laravel вручную. Fortify и guard `web` продолжают обслуживать текущие формы входа. На дату аудита Filament `5.12.5` поддерживает Illuminate 13, требует Livewire `^4.4.9` и `ext-intl`. Поэтому установленный Livewire `4.4.4` нуждается в обновлении внутри 4-й ветки. Tailwind `4.3.3` отвечает требованию Filament `4.1+`. [Установка Filament 5](https://filamentphp.com/docs/5.x/introduction/installation), [метаданные filament/support 5.12.5](https://raw.githubusercontent.com/filamentphp/filament/v5.12.5/packages/support/composer.json)
- **GD в production** — включить JPEG и FreeType для композиции и кириллицы вместе с реализацией изображений. Выбрать лицензированный шрифт и проверить его в контейнерной сборке.
- **PHP 8.5, Laravel 13, PostgreSQL 18, Livewire 4, Tailwind 4 и Laravel Queue** — сохраняются. Планируется адресное обновление уязвимых выпусков и проверка lock-файлов, без перехода на новые основные версии без причины.
- **Go и NetSDK** — условные технологии интеграции для постоянного SDK-соединения, callback и восстановления. Потребность зависит от аппаратной проверки. Redis, отдельный брокер, объектное хранилище и дополнительный frontend-рантайм не требуются при текущих данных о нагрузке.

Существующие PostgreSQL и общий Docker volume достаточны для журнала, очереди и приватного хранения. Adminer остаётся локальной утилитой. Postman используется для ручной проверки контрактов, Pest и `Http::fake()` — для регрессий.
