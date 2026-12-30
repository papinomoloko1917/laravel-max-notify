# max-notify — Operations Runbook

## Управление камерами

В списке камер или в карточке регистратора отметьте нужные строки. Верхний флажок выбирает страницу. Ссылка «Выбрать всё» после этого расширяет выбор на другие страницы текущего поиска и фильтров. Для всего приложения сначала откройте «Камеры» и очистите фильтры и поиск. Для одного регистратора используйте его карточку. Сверьте число камер перед подтверждением.

* «Получатели» добавляет имена к текущим назначениям. «Убрать» снимает указанные привязки, включая привязки отключённых получателей. «Заменить» оставляет только отмеченных. Для полного снятия выберите «Убрать» и отметьте все нужные имена. Карточки получателей сохраняются. Новые назначения действуют для будущих событий.
* «Включить выбранные» проверяет локальную конфигурацию, наличие бота, активных получателей и маршрута. При ошибке исправьте указанную камеру и повторите выбор. Внешняя доступность не проверяется. Подписки включаются отдельно в «Дополнительно → Подписки Dahua». Фильтр «Уведомления не настроены» находит выключенные камеры, отсутствие активных адресатов или активного источника. Фактическое соединение проверяйте на главной.
* «Выключить выбранные» сохраняет конфигурацию, прекращает приём новых событий и снимает запрос на запуск управляемых подписок. «Удалить» освобождает канал. Для удаления последней группы камер нужен дополнительный флажок. При изменении состава или параметров другим оператором обновите страницу и заново проверьте выбор.
* Удаление необратимо для настроек камеры, включая правила и её адрес webhook. Регистратор и получатели остаются. Удалённый канал можно добавить заново, у камеры будет новая идентичность. История, исходные изображения и результаты доставки подчиняются прежним срокам хранения. Старые задания могут оставаться в очереди до обработки без отправки. Уже начатый HTTP-запрос не отзывается. Результат unknown требует ручной сверки. Для аудита успешных действий используйте таблицу camera_operations.

## Управление подписками

В [разделе подписок](DAHUA_LISTENER_MANAGER.md) сверяйте режим источника, запрос и фактическую связь. Если версия запроса опережает применённую, проверьте состояние менеджера. При waiting оцените память и число соединений БД. При authentication_failed остановите подписку и проверьте доступ устройства до нового запуска. Повторные попытки могут заблокировать учётную запись. Остановка прерывает приём, уже принятые задания остаются в очереди.

Для диагностики используйте [обзор оператора](MONITORING.md). При устаревшей отметке проверьте состояние процесса и доступ к общему тому. Не повторяйте unknown без сверки с получателем.

## Phase 6.1 delivery recovery

Run the scheduler every minute and keep worker clocks synchronized. Share the database cache and private archive within one deployment only. Check `php artisan max:recover-deliveries --dry-run` and worker health before intervention. A waiting job already tracked by ID needs a running worker. Reconcile unknown with the recipient before any manual action. Avoid bulk queue retries. Drain old work before switching bots or upgrading to migration 27. See [recovery drills](MAX_DELIVERY_AUDIT.md).

This runbook covers the current PostgreSQL-backed queue. It is intended for trusted operators with shell and database access, not for end users of the administration UI.

## Failed-job policy

- The Dashboard shows only the number of rows in `jobs` and `failed_jobs`.
- Queue payloads and exception text are restricted operational data. Do not expose them through the web UI, paste them into public chats, or attach them to public issues.
- Retain failed-job diagnostics for 30 days (`720` hours). This is long enough for the current low-volume installation to investigate delayed reports without keeping exception details indefinitely.
- Failed-job retention remains a reviewed manual maintenance action; the scheduler also handles capture and delivery recovery.

## Investigating a failure

1. Confirm the failed-job count on the Dashboard.
2. List failed jobs from the trusted application host:

   ```bash
   ./vendor/bin/sail artisan queue:failed
   ```

3. Record the failed-job UUID, timestamp, connection, queue, and job class.
4. Correlate it with a `camera_events` row. `ProcessCameraEvent` stores the related CameraEvent ID in its queue payload; inspect raw payload or exception data only through protected database access such as local Adminer or `psql`.
5. Use `camera_events.failure_type`, recipient totals, application logs, and the protected failed-job exception to identify the cause. Never copy credentials, authorization headers, tokens, full payloads, or full exception traces into tickets or chat.
6. Correct the underlying configuration, network, NVR, MAX API, or application problem before closing the incident.

## Why whole-job retry is prohibited

Do not run either of these commands for `ProcessCameraEvent`:

```bash
./vendor/bin/sail artisan queue:retry <uuid>
./vendor/bin/sail artisan queue:retry all
```

В Phase 6 у задания остаётся одна попытка. Безопасные повторы назначаются по строкам получателей через database queue. Сбой отправки может быть отражён только в журнале события. Запись в failed_jobs после остановки процесса может сохраниться даже при успешном восстановлении.

После восстановления PostgreSQL проверьте worker, scheduler и `php artisan max:recover-deliveries --dry-run`. Scheduler запускает восстановление каждую минуту. Для unknown сначала проверьте фактический диалог. Порядок ручного подтверждения, повторов и сверки архива описан в [инструкции MAX](MAX_DELIVERY_RELIABILITY.md).

## Resolving and removing records

After the cause has been investigated and recorded without sensitive data, remove the individual diagnostic record:

```bash
./vendor/bin/sail artisan queue:forget <uuid>
```

This deletes only the selected `failed_jobs` row. It does not delete or change the corresponding `camera_events` history.

Prune diagnostics older than 30 days during planned maintenance:

```bash
./vendor/bin/sail artisan queue:prune-failed --hours=720
```

Review the failed-job list before pruning. Do not use `queue:flush` as routine cleanup because it deletes every failed-job diagnostic, and do not use `queue:clear` because it deletes pending work.

## Camera-event history retention

Processed `camera_events` rows (`completed`, `skipped`, and `failed`) are retained for 30 days by default. The development scheduler runs the following command daily at 03:00:

```bash
./vendor/bin/sail artisan camera-events:prune
```

Set a different positive period with `CAMERA_EVENT_RETENTION_DAYS`. Pending rows are deliberately excluded because a queued job may still reference them. The authenticated event-history page also offers a confirmed “Очистить обработанную историю” action; it applies the same terminal-status boundary and never clears the Laravel queue or `failed_jobs` diagnostics.

## Production commands

Production runs one supervised database worker and one Laravel Scheduler container through `compose.production.yaml`. Replace the Sail prefix in the commands above with:

```bash
docker compose --env-file .env.production -f compose.production.yaml exec app php artisan
```

For example, list failures with `... artisan queue:failed` and remove one investigated diagnostic with `... artisan queue:forget <uuid>`. Failed-job pruning remains a reviewed operator action; the scheduler also reconciles incomplete captures. Monitoring, the off-device backup schedule, and a restore rehearsal remain site-specific follow-up described in `docs/DEPLOYMENT.md`.

## Notification latency

The database worker polls for new jobs using `QUEUE_SLEEP=1`. After changing this value, recreate the queue container; restarting only the Laravel worker process does not change its Compose command:

```bash
docker compose --env-file .env.production -f compose.production.yaml up -d --force-recreate queue
```

For a controlled event, compare `camera_events.created_at` with `processed_at`. This measures processing after Laravel accepted the webhook. It does not measure a delay inside the Camera/NVR before the HTTP request, because the current static Dahua callback does not include the device's detection timestamp. If `jobs` builds up above zero during simultaneous events, investigate worker capacity; do not add Redis or workers based only on one event's external Dahua/MAX request time.

The webhook captures one JPEG before queuing the MAX job. HTTP `503 Snapshot unavailable` reports a capture or finalization failure. For a terminal legacy failure the application releases the claim only if the failed event still owns it. A PostgreSQL commit together with the event's `queued` state records the handoff.

## Incomplete capture diagnostics

```bash
./vendor/bin/sail artisan camera-events:reconcile --dry-run
./vendor/bin/sail artisan schedule:list
```

The scheduler runs reconciliation every minute. A capture lease lasts at least 60 seconds and at least 30 seconds longer than the configured Dahua timeout. Reconciliation marks overdue captures as failed and cleans only the JPEG path belonging to each such event. Failed file cleanup is retried and excluded from manual and scheduled retention until successful. Protection requires `app`, `queue` and `scheduler` to share local storage with working POSIX locks. Preserve the private `camera-event-snapshots/` directory and the fixed lock files under `camera-event-capture-locks/` while the application is running. Captures without Phase 3 state and MAX jobs with uncertain send outcome still require operator investigation. [IVS flow](IVS_EVENT_FLOW.md)


## Private image retention

```bash
./vendor/bin/sail artisan camera-event-images:stats
./vendor/bin/sail artisan camera-events:prune --dry-run
./vendor/bin/sail artisan camera-events:reconcile --dry-run
```

`CAMERA_EVENT_IMAGE_RETENTION_DAYS=30` controls the archive independently of event history. The daily prune also checks unreferenced archive files with generated names. Manual processed-history removal uses the same file cleanup. An interrupted delete leaves an intent in PostgreSQL for scheduler reconciliation. Preserve `camera-event-images/`, the legacy temporary directory and the fixed lock files while app, queue and scheduler share the volume. Phase 4 archives survive MAX success and failure. Partially sent MAX jobs retain the existing single-attempt policy. [Image lifecycle](IMAGE_PROCESSING.md)


## Диагностика исходящих HTTP

При ошибке захвата проверьте `php artisan dahua:network-audit --json`. Команда читает настройки и записи устройств и старых снимков, возвращает ненулевой код при несовместимых записях и указывает их ID. `dns_pending` считает имена, для которых проверен только синтаксис. Запустите с `--resolve` в той же сети, где работает приложение, для проверки DNS. HTTP-запросы к Dahua и MAX при этом отсутствуют. Пустая политика блокирует новые CGI-соединения и может привести к `503` на действующем webhook.

Для MAX проверьте Bot API origin в аудите и состояние токена через административную страницу после согласования рабочего запроса. Ответ `attachment.not.ready` возникает при обработке только что загруженного вложения на стороне MAX. Повтор этой доставки планируется с интервалом от 30 секунд. [Исходящие подключения](NETWORK_SECURITY.md), [MAX uploads](https://dev.max.ru/docs-api/methods/POST/uploads)

## CLI-процесс Dahua

Перед включением проверьте `dahua:listen ID --dry-run`. Системный GET работает до транзакционного переключения маршрута. Состояние подписки определяется свежим heartbeat. Карантинные оригиналы учитываются в `camera-event-images:stats`. При остановке соединения смотрите безопасный код причины и проверяйте конфигурацию источника. [Руководство](DAHUA_CGI_LISTENER.md)

## Приёмка Phase 5.7

Команда CGI печатает JSON с результатом приёма и таймингами. Ignored может означать повтор, расписание или незавершённое резервирование. Полученный heartbeat отображается из приватного статуса с TTL 25 секунд. Для первичной регистрации RuleID используйте диагностическое обнаружение правила. [Приёмка и ограничения](DAHUA_HARDWARE_ACCEPTANCE.md)

## Проверка MAX и Dahua

В Filament откройте «Настройки MAX» и подтвердите пароль администратора. Вводите только токен бота. Переменная окружения для резервного значения называется `MAX_TOKEN`. Сохранение выполняет `GET /me` и при успехе меняет глобального бота. Для проверки без рабочей доставки изолируйте рабочую очередь и получателей. Ошибка проверки оставляет предыдущую настройку.

| Симптом | Действие |
|---|---|
| Файл CA недоступен | Проверьте путь, права чтения и [оба отпечатка](NETWORK_SECURITY.md#сертификат-max-bot-api) в контейнере PHP. Восстановите файл из проверенной ревизии |
| Ошибка TLS | Проверьте часы сервера и цепочку сертификатов. Для загрузки JPEG проверьте системные CA отдельно от Bot API |
| Нет соединения | Проверьте DNS, исходящий порт 443 и точное значение MAX_BASE_URL |
| HTTP 401 или 403 | Сверьте токен и статус бота в MAX. Не вставляйте секрет в командную строку или тикет |
| HTTP 429 или 5xx | Повторите проверку позже, без автоматического повтора рассылки |

Чтобы добавить канал регистратора, разрешите только нужный IP с маской /32 и HTTP(S)-порт в переменных DAHUA_ALLOWED_NETWORKS и DAHUA_ALLOWED_PORTS. Несколько адресов разделяются запятыми. В «Устройства Dahua» проверьте базовый URL и учётную запись Digest. В «Камерах» выберите существующее устройство и физический номер канала. Добавьте правило камеры. В «Источниках событий» выберите CGI и режим «Диагностика». Аппаратные Channel и RuleID берите из подтверждённых метаданных выбранного канала. Заполните происхождение аналитики, извлечение JPEG, профиль совместимости обзора и поле действия по [проверенному профилю](DAHUA_CGI_LISTENER.md).

```bash
php artisan dahua:network-audit --json
php artisan dahua:listen SOURCE_ID --dry-run
php artisan dahua:listen SOURCE_ID --diagnostic
```

Замените SOURCE_ID идентификатором источника CGI. В Sail используйте `./vendor/bin/sail artisan` вместо `php artisan`. Dry-run проверяет конфигурацию. Для подтверждения соединения дождитесь Digest и heartbeat. При отказе авторизации остановите процесс через Ctrl+C и проверьте логин, пароль и права на подписку. Учётные данные webhook вводятся отдельно. Диагностика не меняет активный маршрут. Действующий webhook по-прежнему может вызвать уведомления.
