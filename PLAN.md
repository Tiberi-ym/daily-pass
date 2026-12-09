# PLAN.md — Daily Pass: находки, вопросы, чек-лист, контрольные примеры

Рабочий план. Правила и архитектура — в [CLAUDE.md](CLAUDE.md), задание — в
[ASSIGNMENT_SHORT.md](ASSIGNMENT_SHORT.md). Отмечаем `[x]` только когда выполнен критерий «готово».

---

## 1. Находки (анализ задания)

| # | Находка | Решение / следствие |
|---|---|---|
| Н1 | §D: «reusing the same value for a logical retry is intentional», но не сказано, какие запросы платформа считает дублями (E1337): любые виденные id или только успешно списанные. | Мок: E1337 только для id с успешным списанием. Один id на (подписчик, день): `DP-{id}-{YYYYMMDD}`. E1337 на нашем повторе = «уже списано, ответ потерялся» → день CHARGED, сверка. Описать в DECISIONS.md. |
| Н2 | Строгий формат MSISDN (`tel:`+цифры) и одновременно маскированный `subscriberId`. | Строго проверяем только при opt-in. В вебхуке/MO — непрозрачная строка (длина, набор символов). В ключах — внутренний PK. |
| Н3 | «Never charged after opt-out» при списании, которое уже идёт. | `SELECT … FOR UPDATE` строки подписчика на всё время Direct Debit, перепроверка статуса под блокировкой; таймауты HTTP. |
| Н4 | Не описан исход «нет ответа» (таймаут, 5xx). | Статус UNKNOWN ≠ не списано; повтор только с тем же id, в т.ч. после рестарта. |
| Н5 | Статусы вебхука `PENDING`, `CHARGE` без описания поведения. | Только логируем; вебхук никогда не инициирует списание. |
| Н6 | Нет порядка доставки вебхуков (дубли, устаревшие события). | Дедуп по `(subscriberId, status, timeStamp)`; событие старше `last_event_at` игнорируем. |
| Н7 | Не определён «billing-день» (таймзона). | `BILLING_TZ` из env. |
| Н8 | Жёсткий gate `docker compose up` на чистой машине; у нас `core.autocrlf=true`. | `.gitattributes`: `*.sh text eol=lf`; composer внутри Dockerfile; проверка с `down -v` и `--no-cache`. |
| Н9 | Порт 3306 занят MySQL от OpenServer. | MySQL наружу не публикуем. |
| Н10 | «Без ручных шагов» → нельзя требовать `.env`. | Дефолты `${VAR:-demo}` в compose + `.env.example`. Демо-значения явно помечены. |
| Н11 | Opt-in: и наш вызов `/subscription/send`, и затем вебхук `REGISTERED` от платформы. | Оба пути сходятся в одно состояние ACTIVE; повторный welcome SMS не шлём. |

---

## 2. Вопросы

| # | Вопрос | Статус | Решение |
|---|---|---|---|
| В1 | Стек | ✅ решено | PHP 8.3 + Yii2 |
| В2 | БД | ✅ решено | MySQL 8 |
| В3 | Запуск биллинга | ✅ решено | ручной endpoint/console + scheduler-контейнер |
| В4 | Политика E1326 | ✅ решено | Grace 3 дня (см. CLAUDE.md) |
| В5 | Семантика E1337 / схема externalTrxId (Н1) | ✅ решено | вариант «дубль = только успешно списанный id» |
| В6 | Списывать ли сразу при opt-in? | ⏳ по умолчанию | Нет — спишет ближайший прогон биллинга (в т.ч. в тот же день) |
| В7 | Можно ли подписаться повторно из SUSPENDED / INACTIVE? | ✅ решено (пересмотрено, этап 9) | Да, новый opt-in → ACTIVE, но `grace_days` **не сбрасывается** — только успешное списание обнуляет его (иначе повторная подписка выдавала новые льготные дни). Сегодняшний неоплаченный день переоткрывается или подписка отклоняется — В26–В28. |
| В8 | Сообщать платформе `action:"0"` при SUSPENDED? | ⏳ по умолчанию | Нет, только локальный статус; SMS при SUSPENDED не шлём (К9: без списания — ни одного SMS) |
| В9 | `BILLING_TZ` | ⏳ по умолчанию | `UTC` |
| В10 | Язык README / DECISIONS / кода | ⏳ по умолчанию | английский |
| В11 | Сумма и валюта | ⏳ по умолчанию | `5.00 XTS` из env |
| В12 | Доступ в GRACE (что получает подписчик)? | ⏳ по умолчанию | Сервис абстрактный — GRACE влияет только на биллинг и статус |
| В13 | Форма транзакции биллинга. Если `billing_day` + попытка `PENDING` пишутся в той же транзакции, что держит `FOR UPDATE` на время HTTP, падение процесса откатывает всё: состояние К16 (закоммиченные `IN_PROGRESS` + `PENDING`) недостижимо, журнал теряет попытку, по которой платформа могла списать (двойного списания нет — повтор тем же id получит E1337). Варианты: (а) одна транзакция, корректность держится на E1337; (б) сначала закоммитить `IN_PROGRESS` + `PENDING`, затем снова `FOR UPDATE`, перепроверка статуса, HTTP; (в) `GET_LOCK` на подписчика. Заодно: инвариант 2 в CLAUDE.md («нарушение уникальности → пропуск») расходится с К16 и инвариантом 4 (`IN_PROGRESS` → дозавершить тем же id). | ✅ решено | (б) Две транзакции. Tx1: `FOR UPDATE` подписчика, перепроверка статуса, `billing_day IN_PROGRESS` + попытка `PENDING`, `COMMIT` — намерение зафиксировано до HTTP. Tx2: снова `FOR UPDATE`, перепроверка; STOP успел → попытка `CANCELLED`, день `SKIPPED`, без вызова платформы; иначе Direct Debit и запись результата под блокировкой. Инвариант 2 в CLAUDE.md переформулирован: существующий `IN_PROGRESS` дозавершается тем же id, закрытый день пропускается. |
| В14 | Незавершённые прошлые дни: дорабатывает ли прогон за сегодня `IN_PROGRESS` прошлых дней (падение около полуночи)? Иначе такой день не закрывается никогда. | ✅ решено | Да: каждый прогон сначала дорабатывает все незавершённые прошлые дни с их исходным `externalTrxId`, затем текущий день. |
| В15 | Лимиты повторов: сколько попыток E1318 за прогон и итог дня при исчерпании; неизвестный исход — повтор внутри прогона или только в следующем, есть ли лимит; E1300/E1312 (точно «не списано», но класс unknown) — повтор в каждом цикле scheduler допустим? | ✅ решено | E1318: до 3 попыток с backoff в прогоне, тот же id; при исчерпании день остаётся открытым до следующего прогона, на grace не влияет. Неизвестный исход: в прогоне не повторяем, следующий прогон повторяет тем же id. E1300/E1312 — класс unknown, логируются как ошибка конфигурации. |
| В16 | E1337 после потерянного ответа: слать ли квитанцию без `referenceId`; сбрасывать ли grace (деньги по факту списаны)? | ✅ решено | День `CHARGED` с флагом сверки, `grace_days = 0`, статус `ACTIVE`. Квитанция уходит без `referenceId` с пометкой, что номер будет уточнён. |
| В17 | Рестарт после STOP: осталась попытка `PENDING` (процесс упал во время HTTP), а до рестарта подписчик отписался. Дошёл ли запрос до платформы — неизвестно; повтор тем же id может списать у отписавшегося. | ✅ решено | К платформе не обращаемся. Попытка → `UNKNOWN` (на сверку), день → `SKIPPED`. `CANCELLED` — только когда точно известно, что запроса не было (STOP замечен во второй транзакции того же прогона). |

| В18 | REGISTERED-вебхук для INACTIVE (в т.ч. после нашего STOP): возвращать ли в ACTIVE? `last_event_at` смешивает наши часы (opt-in/STOP) и часы платформы (`timeStamp`), а `applicationId` не секрет — запоздавший или поддельный REGISTERED возобновил бы списания после STOP (F4). | ✅ решено | REGISTERED создаёт и активирует только нового подписчика (строки ещё не было). INACTIVE и SUSPENDED вебхук не возвращает — только наш opt-in (`POST /subscriptions`). |
| В19 | Ответ на некорректный вебхук: контракт описывает только S1000. | ✅ решено | Невалидное поле → HTTP 400 `E1300`, чужой `applicationId` → HTTP 401 `E1312` (коды мока); событие не сохраняется. Описать в DECISIONS.md. |

| В20 | Дата прогона (ревью этапа 5): `billing/run` и `/admin/billing/run` принимали любую дату — прогоны за будущие/давние дни давали лишние списания в один реальный день, в том числе за дни до opt-in. | ✅ решено | `POST /admin/billing/run` — только дата не позже сегодняшней в `BILLING_TZ`, иначе 422. CLI `billing/run --date` без ограничения (демо К7). При любом запуске подписчик, созданный позже billing-дня (дата `created_at` в `BILLING_TZ` > дня), за этот день не списывается. |
| В21 | Счётчик повторов (ревью этапа 5): общий на E1318/E1326 и только в пределах прогона — E1318, E1318, E1326 давали GRACE после одной попытки по балансу, а прогоны после неизвестного исхода — больше 3 E1326 за день. | ✅ решено | Повторы E1326 — внутри прогона, но лимит `E1326_MAX_ATTEMPTS` считается на весь billing-день по попыткам `charge_attempt` с этим `externalTrxId` (не больше 3 E1326 за день при любом числе прогонов). E1318 — отдельный счётчик в прогоне (`E1318_MAX_ATTEMPTS`), лимит E1326 не расходует. Паузы: 1 с, 2 с, … + jitter до 0,5 с. Этап 9: лимит E1326 — на каждое открытие дня (исходное и одно переоткрытие, В27), то есть не больше 6 E1326 за день. |
| В22 | STOP от неизвестного / уже INACTIVE / SUSPENDED подписчика; повторная доставка MO (в §C нет id и `timeStamp`). | ✅ решено (уточнено по ревью этапа 6) | INACTIVE → S1000, к платформе не обращаемся, SMS не шлём, `last_event_at` не трогаем (повтор MO идемпотентен по состоянию). Неизвестный ref (STOP раньше вебхука REGISTERED) → создаём строку `INACTIVE` (тот же upsert, `last_event_at = now`), `action:"0"` платформе, goodbye SMS не шлём (не приветствовали); поздний REGISTERED её не активирует (В18) — иначе после STOP пошли бы списания. GRACE/SUSPENDED — как ACTIVE: `action:"0"` → INACTIVE → goodbye, `grace_days` не трогаем. Распознаётся только слово `STOP`: регистр ASCII, любые юникод-пробелы (в т.ч. NBSP) обрезаются и схлопываются; `STOP.`, полноширинные буквы — нет. |
| В23 | Отказ или таймаут платформы на `action:"0"`; порядок вызова и смены статуса. | ✅ решено | STOP действует всё равно: INACTIVE + goodbye SMS, warning в лог, ответ на MO — S1000. Вызов `action:"0"` под `FOR UPDATE` строки подписчика (как opt-in), INACTIVE в той же транзакции, goodbye — после commit. |
| В24 | Ответ на некорректное MO. | ✅ решено | Как В19: чужой/нет `applicationId` → 401 `E1312`; невалидный `sourceAddress` или `message` не строка → 400 `E1300`; ничего не меняем. Валидное MO с другим текстом → S1000 (T6.2). |

| В25 | Сквозная проверка против настоящего мока (ревью этапа 7): все тесты service идут с `FakePlatformClient`, контракт с `platform-mock` (дедуп по id, E1337, коды) автотестами не связан. | ✅ решено | Короткий `scripts/smoke.sh` (bash + curl, без jq) в `scripts/check.sh` после тестов, на стеке с выключенным scheduler: два прогона → одно `S1000` в моке; `E1326` → все попытки с одним `externalTrxId`. Каждый прогон — новые MSISDN, чтобы прошлые данные стенда не мешали. |
| В26 | Повторная подписка в день, который уже закрыт без оплаты: абонент оставался ACTIVE/GRACE до конца суток, не заплатив, и мог повторять это каждый день. Несколько строк `billing_day` на день? | ✅ решено | Строка дня одна (`UNIQUE` и один `externalTrxId` — основа защиты от двойного списания; новый id на тот же день дал бы второе списание после потерянного ответа). Повторная подписка **переоткрывает** сегодняшний день (`BILLING_TZ`): `outcome` → `IN_PROGRESS`, тот же `externalTrxId`, новые попытки продолжают `attempt_no`. Переоткрываются только `NOT_CHARGED` по балансу (E1326) и `SKIPPED`; `CHARGED` — никогда; `NOT_CHARGED` по E1308 — нет. Переоткрытие — в транзакции opt-in под блокировкой строки подписчика, после S1000 на `action:"1"`. |
| В27 | Сколько раз можно переоткрыть день и сколько попыток даёт переоткрытие? | ✅ решено | Одно переоткрытие на billing-день. Лимит `E1326_MAX_ATTEMPTS` — на каждое открытие (исходное и переоткрытие), E1318 и неизвестный исход — как раньше (В15, В21). |
| В28 | Повторная подписка, когда сегодняшний день закрыт без оплаты и переоткрыть нельзя (переоткрытие уже было или E1308). | ✅ решено | Отказ: HTTP 409 с причиной «оплата сегодня не прошла, попробуйте завтра»; статус и `grace_days` не меняются, к платформе не обращаемся, SMS нет. Сегодня уже `CHARGED` или дня ещё нет — обычная подписка (ACTIVE, welcome). |
| В29 | Grace, если переоткрытый день снова не оплачен. | ✅ решено | `grace_days` растёт не больше одного раза за billing-день: день, уже учтённый как неоплаченный (E1326), второй раз не прибавляет; `SKIPPED`-день учтён не был — прибавляет. Статус: `SUSPENDED`, если `grace_days ≥ GRACE_DAYS_LIMIT`, иначе `GRACE`. Новый абонент, чьё первое списание не прошло, — обычная политика grace (`GRACE`, 1). |
| В30 | Как быстро идёт первое списание после подписки, не заставляя HTTP-запрос ждать Direct Debit? | ✅ решено | Подписка только фиксирует состояние (ACTIVE, при необходимости переоткрытый день) и отвечает сразу. Списывает обычный прогон: интервал scheduler по умолчанию 60 с (`BILLING_INTERVAL_SECONDS`). Единственный источник списаний и `GET_LOCK` сохраняются — новых гонок нет. |

⏳ = принято по умолчанию, работаем так, пока не скажут иначе. ❓ = нужно решение до этапа 5.

---

## 3. Чек-лист задач

### Этап 0 — подготовка
- [x] **T0.1** `.gitattributes` (LF для `*.sh`, Dockerfile), `.gitignore`, `.env.example`, копия задания.
  **Готово:** `git ls-files --eol` показывает `lf` для скриптов.
- [x] **T0.2** `scripts/check.sh` (LF и атрибут `eol=lf` у скриптов/Dockerfile; запрет `vendor/`, `.env`;
  литералы паролей/`applicationId` в PHP вне тестов) + `.githooks/pre-commit`, `core.hooksPath=.githooks`.
  **Готово:** коммит с CRLF-скриптом или паролем в PHP блокируется; чистое дерево проходит.

### Этап 1 — каркас (поднимается с нуля)
- [x] **T1.1** `docker-compose.yml`: `mysql` (healthcheck), `service`, `platform-mock`; init-скрипт для трёх БД.
  Сервис `scheduler` перенесён в T5.5 — появится вместе с командой биллинга.
- [x] **T1.2** `service/`: минимальное Yii2 API-приложение, Dockerfile, entrypoint: `migrate` → Apache; `GET /health` с запросом в БД.
- [x] **T1.3** `platform-mock/`: то же (без dev-зависимостей и тестов).
- [x] **T1.4** Конфиг только из env через `env()` (fail fast, без умолчаний в коде); умолчания — в compose.
  `BILLING_SCHEDULER_ENABLED` добавится в T5.5.
- [x] **T1.5** В `scripts/check.sh`: `php -l` всех PHP-файлов обоих приложений и прогон Codeception через `docker compose run`
  (`CHECK_FAST=1` — без Docker). Проверено: синтаксическая ошибка ловится.
- [x] **T1.6** Хук Claude Code (`Stop`) в `.claude/settings.json` → `scripts/claude-stop-hook.sh` (быстрый режим, exit 2 при нарушениях,
  без зацикливания). Проверен подачей входа в скрипт; сработает со следующей сессии.
  **Готово (этап):** `docker compose down -v && docker compose build --no-cache && docker compose up` → `GET :8080/health` и `GET :8081/health` = 200; ни одного ручного шага.

### Этап 2 — platform-mock
- [x] **T2.1** `POST /subscription/send` (проверка credentials, ответ REGISTERED/UNREGISTERED).
- [x] **T2.2** `POST /sms/send` — сохраняет сообщения; `GET /admin/sms` — просмотр.
- [x] **T2.3** `POST /caas/direct/debit` — код из конфигурации (глобально / per-subscriber / «следующие N = X»), дедуп по успешному id → E1337, хранение списаний.
- [x] **T2.4** Admin: `POST /admin/charge-config`, `POST /admin/notify` (`status`, `times`), `POST /admin/mo` (STOP), `GET /admin/charges`.
- [x] **T2.5** Неверный пароль → ошибка, пароль в логи не попадает.
  **Готово:** каждый эндпоинт проверен `curl` из README; мок отдаёт S1000/E1326/E1308/E1337/E1318 по настройке.

### Этап 3 — ядро service (+ красные тесты на деньги)
- [x] **T3.1** Миграции: `subscriber`, `billing_day`, `charge_attempt`, `notification_event`, `sms_log` с UNIQUE-ключами из CLAUDE.md.
- [x] **T3.2** `PlatformClient` (интерфейс + HTTP-реализация, таймауты, маскирование в логах) и `FakePlatformClient` для тестов.
- [x] **T3.3** `ChargeCodeClassifier` (S1000 / retry-able / permanent / duplicate / unknown).
- [x] **T3.4** Валидаторы: MSISDN `^tel:\d{8,15}$`, непрозрачный алиас, сумма 2 знака.
- [x] **T3.5** Тесты на К3, К4, К6–К10, К13, К16, К19, К20 написаны по §4 и падают (реализации ещё нет).
  Они в группе `pending-billing`: красные в `bin/test.sh`, пропускаются в `scripts/check.sh` до T5.5.
  **Готово:** unit-тесты классификатора (К18) и валидаторов зелёные; тесты T3.5 существуют и красные по понятной причине.

### Этап 4 — F1, F2, F5
- [x] **T4.1** `POST /subscriptions` — opt-in, ACTIVE, welcome SMS; повторный (ACTIVE/GRACE) — 409 без вызова платформы и SMS;
  из INACTIVE/SUSPENDED — новый opt-in (В7); отказ платформы — 502.
- [x] **T4.2** `POST /platform/notification` — REGISTERED/UNREGISTERED, дедуп, устаревшие события игнор, ответ S1000.
  REGISTERED активирует только нового подписчика (В18); вебхуки не шлют SMS;
  `last_event_at` — последняя смена статуса из любого источника (наш opt-in/STOP = now UTC), событие с
  `timeStamp <= last_event_at` игнорируется. Невалидный payload → 400 `E1300`, чужой `applicationId` → 401 `E1312` (В19).
- [x] **T4.3** `GET /subscriptions/{ref}` — статус, `grace_days`, списание за сегодня (`referenceId`) и история.
  Ref в пути percent-encoded (`/`, `+`, `%` допустимы; Apache `AllowEncodedSlashes NoDecode`).
  **Готово:** контрольные примеры К1, К2, К5, К11 проходят вручную и в тестах.
  ⚠ Шаг `billing/run` из К5 и К14 (дубль вебхука не даёт лишнего списания; списание по алиасу) требует биллинга —
  проверяется на этапе 5 (см. T5.5). На этапе 4 проверено: дубль → одно событие, 0 вызовов Direct Debit; алиас хранится как есть.
  Гонки opt-in и вебхука по новому ref — unit `SubscriptionRaceTest` (два соединения, закоммиченные данные).

### Этап 5 — F3 биллинг
- [x] **T5.1** `BillingService::runForDate(date)`: выборка ACTIVE/GRACE → на каждого две транзакции (В13): (1) lock → перепроверка → `billing_day IN_PROGRESS` + `charge_attempt PENDING` → commit; (2) lock → перепроверка (STOP → `CANCELLED`/`SKIPPED`) → Direct Debit → результат → commit.
- [x] **T5.2** Повторы E1326/E1318 с backoff, тот же id, bounded.
- [x] **T5.3** Grace-политика: GRACE / сброс / SUSPENDED.
- [x] **T5.4** E1308 → SUSPENDED без повторов; E1337 → CHARGED + флаг сверки; UNKNOWN → дозавершение тем же id.
  Заметка из ревью этапа 4: `SubscriptionService::status()` берёт сегодняшнее списание только по попытке `SUCCESS` —
  для дня, закрытого по E1337 (`DUPLICATE`, В16), `referenceId`/`chargedAt` будут пустыми; решить вместе с флагом сверки.
  Решено: флаг сверки выводится из журнала (без колонки): `today.needsReconciliation` = в дне есть попытка `DUPLICATE`
  или `UNKNOWN` при закрытом дне; `status()` берёт попытку `SUCCESS` или `DUPLICATE` (`referenceId` = null, `chargedAt` есть).
- [x] **T5.5** Receipt SMS с `referenceId`; console `yii billing/run [--date]`, `POST /admin/billing/run`;
  сервис `scheduler` в compose (цикл `billing/run`, `BILLING_SCHEDULER_ENABLED`, `BILLING_INTERVAL_SECONDS`).
  Снять `#[Group('pending-billing')]` с тестов и `--skip-group pending-billing` из `scripts/check.sh`.
  **Готово:** К3, К4, К6, К7, К8, К9, К10 проходят; шаг `billing/run` из К5 и К14 (перенесён с этапа 4) проверен.
  Сделано: лимит E1318 — env `E1318_MAX_ATTEMPTS`; scheduler по умолчанию включён, раз в 3600 с; шов `beforeCharge`
  и тест `BillingRaceTest::testOptOutBetweenIntentAndChargeCancels` (STOP между tx1 и tx2). Вручную на `docker compose up`
  проверены К3–К10 и К14 (К10 — id заранее списан прямым вызовом Direct Debit мока, затем `billing/run` → E1337).

### Этап 6 — F4 opt-out
- [x] **T6.1** `POST /platform/mo`: `STOP` (нормализация регистра/пробелов) → `/subscription/send action:"0"` → INACTIVE → goodbye SMS; под той же блокировкой, что биллинг.
- [x] **T6.2** Нераспознанное MO → ответ S1000, ничего не меняем.
  **Готово:** К12, К13 проходят.
  Сделано: `SubscriptionService::optOut` (В22–В24), functional `MoCest`; К13 (`BillingRaceTest`) отписывает
  через `optOut` на отдельном соединении вместо прямого UPDATE; `SubscriptionRaceTest::testOptOutHoldsRowLockDuringPlatformCall`.
  К12 проверен вручную на `docker compose up` через admin `mo` мока (повторный STOP — без новых вызовов и SMS).
  Ревью этапа 6: STOP до REGISTERED (В22 уточнён) — `MoCest::stopBeforeRegisteredPreventsCharges`, вручную
  `admin/mo` + `admin/notify` → INACTIVE, 0 списаний; NBSP; таймаут `action:"0"`; GRACE → INACTIVE.

### Этап 7 — тесты (money paths)
- [x] **T7.1** charge-once: двойной прогон, рестарт с PENDING/UNKNOWN.
- [x] **T7.2** duplicate webhook.
- [x] **T7.3** retry classification (каждый код).
- [x] **T7.4** opt-out vs charge race (детерминированный хук).
- [x] **T7.5** grace: 3 дня E1326 → SUSPENDED; успех в пределах grace (К8: после 2 дней grace) → ACTIVE, `grace_days = 0`.
  **Готово:** `docker compose run --rm service bin/test.sh` — всё зелёное на чистом стенде (`bin/test.sh` переключает
  на `daily_pass_test` и накатывает миграции; голый `vendor/bin/codecept run` чистил бы рабочую БД `daily_pass`).
  Сделано: покрытие сверено с требованиями — большинство тестов уже было (К4, К5, К6–К10, К13, К16, К18–К20, В21).
  Закрытые пробелы: `BillingServiceTest::testRestartResumesPreviousDayWithItsOwnTrxId` (В14: прогон за следующий день
  дозавершает открытый прошлый день его id и отдельно списывает сегодня); в `testRestartResumesPendingWithSameTrxId`
  проверка «ровно один вызов Direct Debit» вместо «хотя бы один».
  По ревью этапа 7 (мутационное тестирование): `BillingRaceTest::testIntentIsCommittedBeforeDirectDebit` — инвариант 2
  явно (мутант «намерение в одной транзакции с HTTP» раньше ловился только через 50 с lock wait timeout, теперь — сразу);
  `NotificationCest::redeliveredUnregisteredDoesNotUndoOptIn` — К5 там, где повтор останавливает только дедуп
  (без него К5 оставался зелёным: проверка устаревших событий поглощала повтор).
- [x] **T7.6** Сквозной smoke против настоящего `platform-mock` (В25): `scripts/smoke.sh` — opt-in нового MSISDN, два
  `POST /admin/billing/run` → в `GET /admin/charges` мока ровно одно `S1000` с `DP-{id}-{date}`; второй подписчик с
  per-subscriber `E1326` → прогон → все попытки с одним id. Запускается из `scripts/check.sh` после тестов на стеке
  `BILLING_SCHEDULER_ENABLED=0 docker compose up -d --wait` (≈6 с).
  **Готово:** `bash scripts/check.sh` зелёный вместе со smoke; smoke падает с понятным сообщением на мутанте
  «новый `externalTrxId` на каждую попытку».

### Этап 8 — документация и сдача
- [x] **T8.1** README: запуск, переменные, `curl` для каждого сценария (opt-in, успех, E1326, дубль вебхука, STOP), SQL/эндпоинт для финансиста.
  Сделано: плюс E1308 и «потерянный ответ → E1337» (неизвестный код `E9999`, затем прямой Direct Debit мока
  с тем же id). Все блоки раздела Scenarios выполнены скриптом, извлечённым из README, на чистом стенде
  (дважды: из рабочего дерева и из свежего клона).
- [x] **T8.2** DECISIONS.md (~½ страницы): externalTrxId, E1337, блокировки, grace, out of scope, известные пробелы.
  Включить: В18 (вебхук не возвращает INACTIVE), В19 (ответы 400/401 на некорректный вебхук); известный пробел из ревью
  этапа 4 — таймаут `/subscription/send` при opt-in считается отказом (502), хотя исход неизвестен, и HTTP-вызов идёт под
  `FOR UPDATE` строки подписчика (платформа, синхронно шлющая REGISTERED, ждала бы эту блокировку до таймаута).
  Из ревью этапа 5: квитанция теряется, если процесс упал после commit tx2 и до отправки SMS (списание записано,
  повторно не шлём); `POST /admin/billing/run` без авторизации (только дата ≤ сегодня, В20); окно повторов E1326 —
  несколько секунд внутри прогона (В21), следующие прогоны дня шлют только оставшиеся попытки; прогоны
  сериализованы `GET_LOCK` (второй сразу выходит), поэтому `PENDING` под блокировкой = упавший процесс (В17);
  длинные значения платформы (`referenceId` и др. > 64 символов) сохраняются обрезанными с предупреждением в логе.
  Из этапа 6: отказ/таймаут платформы на `action:"0"` → локально INACTIVE (В23), платформа может считать
  абонента подписанным — сверка по warning в логе (E1312/E1300 — error); повторный STOP этого не исправит:
  абонент уже INACTIVE, и повтор ничего не шлёт платформе. MO без id, повтор распознаётся только по состоянию (В22).
  `STOP.`, `ＳＴＯＰ` и т.п. не распознаём намеренно: точное слово исключает случайную отписку свободным текстом,
  а нераспознанное MO безопасно (S1000, ничего не меняем).
  Из ревью этапа 7 (не тестируется, описать): повторная проверка «день закрыт» под блокировкой в
  `BillingService::openAttempt` — защита в глубину; при `GET_LOCK` и выборке кандидатов без закрытых дней она
  недостижима тестом (мутант без неё выживает). Жёсткие таймауты curl (`HttpPlatformClient`: `CURLOPT_CONNECTTIMEOUT`,
  `CURLOPT_TIMEOUT`) автотестом не проверены; от них зависит, как долго держится `FOR UPDATE` строки подписчика.
- [x] **T8.3** Проверка секретов: `git grep -i password` — только env/примеры; логи без пароля и полных MSISDN.
  Сделано: значения паролей — только compose, `.env.example`, README (демо). Найдено и исправлено: access-лог
  Apache мока писал query string админских GET (`?subscriberId=tel:…`) — теперь путь без query
  (`platform-mock/docker/apache.conf`). После сценариев в логах service/scheduler/mock: 0 паролей, 0 полных ref.
- [x] **T8.4** Финальный прогон с нуля (свежий `git clone` в другую папку) + acceptance-чек-лист задания.
  **Готово:** все пункты acceptance checklist задания отмечены.
  Сделано: клон с `core.autocrlf=true` (скрипты `w/lf`) + незакоммиченные файлы этапа 8, отдельный проект
  compose, `build --no-cache`, `up -d --wait` со scheduler (прогон при старте), 174 теста, smoke, все сценарии README;
  затем `bash scripts/check.sh` — OK.

### Этап 9 — повторная подписка в оплаченный/неоплаченный день и быстрое первое списание (В7, В21, В26–В30)
Пайплайн: решения и красные тесты (основная сессия) → план реализации в отдельной сессии (режим
планирования, код после ок пользователя) → независимое ревью в отдельной сессии → коммит по запросу.
- [x] **T9.1** Решения В7, В21, В26–В30 записаны; инвариант 2 и политика grace в `CLAUDE.md` уточнены.
- [x] **T9.2** Красные тесты К21–К27 (`tests/Unit/ResubscribeTest.php`, `SubscriptionCest`), остальные тесты зелёные.
- [x] **T9.3** Реализация: opt-in не сбрасывает `grace_days`; переоткрытие сегодняшнего дня (В26–В27) или отказ 409 (В28)
  под блокировкой подписчика; лимит E1326 на открытие дня; grace не больше одного раза за день (В29);
  `BILLING_INTERVAL_SECONDS` по умолчанию 60 (compose, `.env.example`).
  **Готово:** К21–К27 зелёные, прежние тесты без ослаблений, `scripts/check.sh` (вместе со smoke) проходит.
  Сделано: миграция `m261208_000002` — `billing_day.reopened_from` (одно переоткрытие; учтён ли день в grace)
  и `reopened_after_attempt_no` (граница лимита E1326 на открытие); 409 с полем `reason`.
- [x] **T9.4** README (сценарий повторной подписки), DECISIONS.md (переоткрытие дня, отказ 409, интервал 60 с).
- [x] **T9.5** Независимое ревью этапа 9 и исправления по нему.

---

## 4. Контрольные примеры

Дата по умолчанию: billing-день `2026-12-08`, `BILLING_TZ=UTC`, `DAILY_FEE=5.00`, `CURRENCY=XTS`.
Подписчик A — `tel:1000000001` (после opt-in `subscriber.id = 1`, id транзакции `DP-1-20261208`).

**Правило:** тесты на денежные примеры (К3, К4, К6–К10, К13, К16, К18–К20, К21–К27) пишутся и должны падать
**до** реализации этапов 5–6 — сразу после этапа 3. Остальные — вместе с реализацией этапа.
Имена тестов — рабочие, уточняются при создании; при переименовании обновить столбец «Тест».
Типы: unit = `tests/Unit` (сервисы с `FakePlatformClient`, реальная MySQL),
functional = `tests/Functional` (HTTP-эндпоинты service), manual = проверка руками по README.

| # | Сценарий | Шаги | Ожидаемый результат | Тест |
|---|---|---|---|---|
| К1 | Opt-in | `POST /subscriptions {"msisdn":"tel:1000000001"}` | 201; A = ACTIVE; в моке 1 вызов `/subscription/send action:"1"` и 1 welcome SMS | functional `SubscriptionCest::optInActivatesAndSendsWelcome` |
| К2 | Повторный opt-in | К1 ещё раз | 200/409; вызовов платформы и SMS не прибавилось | functional `SubscriptionCest::repeatedOptInIsNoop` |
| К3 | Успешное списание | мок: S1000; `billing/run` | 1 списание в моке; `billing_day` CHARGED; `charge_attempt` с `referenceId`; receipt SMS содержит `referenceId` | unit `BillingServiceTest::testSuccessChargesOnceAndSendsReceipt` |
| К4 | Двойной прогон | К3, затем `billing/run` ещё раз | В моке по-прежнему 1 списание; новых `charge_attempt` нет | unit `BillingServiceTest::testSecondRunSameDayDoesNotCharge` |
| К5 | Дубль вебхука | `POST /admin/notify {"subscriberId":"tel:1000000001","status":"REGISTERED","times":2}`, затем `billing/run` | Состояние A не изменилось; 1 запись `notification_event`; списаний ровно столько же, сколько без дубля | functional `NotificationCest::duplicateRegisteredDoesNotChargeTwice`, `redeliveredUnregisteredDoesNotUndoOptIn`; сквозной — `scripts/smoke.sh` (К4) |
| К6 | E1326 в пределах дня | мок: «следующие 2 = E1326», потом S1000 | 3 попытки с одним `DP-1-20261208`; итог CHARGED; A = ACTIVE | unit `BillingServiceTest::testInsufficientBalanceRetriesWithSameTrxId`; лимиты (В21) — `testThrottlingDoesNotUseBalanceAttempts`, `testBalanceAttemptLimitCoversTheWholeDay` |
| К7 | Grace → SUSPENDED | мок: E1326 всегда; `billing/run --date` для 08, 09, 10 декабря | после 08: GRACE, grace_days=1; после 09: 2; после 10: SUSPENDED; 11-го не списываем; id `DP-1-20261208/09/10` | unit `GracePolicyTest::testThreeUnpaidDaysSuspend` |
| К8 | Возврат из grace | К7 два дня, затем S1000 на 10-е | A = ACTIVE, grace_days=0 | unit `GracePolicyTest::testSuccessResetsGrace` |
| К9 | E1308 | мок: E1308 | 1 попытка, без повторов; A = SUSPENDED; следующий прогон пропускает A | unit `BillingServiceTest::testPermanentErrorSuspendsWithoutRetry` |
| К10 | E1337 / потерянный ответ | мок списал `DP-1-20261208`, а service получил таймаут (UNKNOWN); повторный прогон | повтор с тем же id → E1337 → день CHARGED (флаг сверки), второго списания в моке нет | unit `BillingServiceTest::testDuplicateAfterLostResponseMarksCharged` |
| К11 | Статус | `GET /subscriptions/tel:1000000001` | статус, grace_days, сегодняшнее списание с `referenceId` или его отсутствие | functional `SubscriptionCest::statusShowsTodayCharge` |
| К12 | STOP | `POST /admin/mo {"sourceAddress":"tel:1000000001","message":" stop "}`, затем `billing/run` | вызов `action:"0"`; A = INACTIVE; goodbye SMS; списание пропущено | functional `MoCest::stopOptsOutAndBillingSkips` |
| К13 | Гонка STOP vs charge | тест: STOP коммитится между выборкой кандидатов и блокировкой | job перепроверяет под блокировкой и пропускает A; 0 списаний; строка подписчика заблокирована всё время Direct Debit (проба `FOR UPDATE NOWAIT` с другого соединения падает) | unit `BillingRaceTest::testOptOutBetweenSelectAndLockSkipsCharge`, `testOptOutBetweenIntentAndChargeCancels`, `testSubscriberRowIsLockedDuringDirectDebit` |
| К14 | Маскированный алиас | вебхук REGISTERED с `subscriberId = "tel:B%3CmaskedXYZ"`, затем `billing/run` | создаётся/активируется подписчик, списание идёт с этим алиасом, ничего не парсится | functional `NotificationCest::maskedAliasIsTreatedAsOpaque` |
| К15 | Невалидный ввод | opt-in `"msisdn":"1000000001"`, `"tel:12ab"`, пустое | 422, к платформе не обращаемся | unit `InputValidatorTest` + functional `SubscriptionCest::invalidMsisdnRejected` |
| К16 | Рестарт | `charge_attempt` PENDING (процесс упал до ответа), рестарт, `billing/run` | дозавершение тем же id; итог в моке — не больше 1 списания. Если до рестарта пришёл STOP — к платформе не обращаемся, попытка `UNKNOWN` на сверку, день `SKIPPED` (В17) | unit `BillingServiceTest::testRestartResumesPendingWithSameTrxId`, `testRestartAfterOptOutDoesNotCallPlatform`; незакрытый прошлый день (В14) — `testRestartResumesPreviousDayWithItsOwnTrxId`; параллельный прогон — `BillingRaceTest::testConcurrentRunExitsWithoutTouchingTheDay`; намерение закоммичено до HTTP (инвариант 2) — `BillingRaceTest::testIntentIsCommittedBeforeDirectDebit` |
| К17 | Секреты | `docker compose logs` после К1–К12 | нет значения `PLATFORM_PASSWORD`, MSISDN замаскированы | manual + `scripts/check.sh` (литералы в коде) |
| К18 | Классификация кодов | каждый код §E + сетевая ошибка/5xx | S1000→ok; E1326, E1318→retry-able; E1308→permanent; E1337→duplicate; прочее→unknown | unit `ChargeCodeClassifierTest` (data provider) |
| К19 | E1318 (throttle) | мок: «следующие 2 = E1318», потом S1000; отдельно — E1318 три раза подряд, затем повторный прогон | 3 попытки с одним id и backoff между ними; итог CHARGED; grace не меняется. При исчерпании день остаётся `IN_PROGRESS`, A = ACTIVE, следующий прогон списывает тем же id (В15) | unit `BillingServiceTest::testThrottledRetriesWithBackoff`, `testThrottledExhaustedLeavesDayOpen` |
| К20 | Неизвестный исход | мок: таймаут без списания; прогон, затем повторный прогон | в первом прогоне 1 вызов, попытка UNKNOWN, день `IN_PROGRESS`; повтор только в следующем прогоне, тем же id → CHARGED (В15) | unit `BillingServiceTest::testUnknownOutcomeRetriedOnlyInNextRun` |
| К21 | Повторная подписка после неоплаченного дня | 3×E1326 → SUSPENDED (`grace_days=3`); opt-in; S1000; прогон | ACTIVE; тот же `externalTrxId`; попытки 1–4 в журнале; день `CHARGED`; `grace_days=0`; одно списание | unit `ResubscribeTest::testResubscribeReopensUnpaidDayWithSameTrxId` |
| К22 | Переоткрытый день снова не оплачен | ACTIVE, 3×E1326 → GRACE (`grace_days=1`); STOP; opt-in; снова 3×E1326 | ещё ровно 3 попытки (всего 6) с тем же id; `grace_days` остаётся 1; GRACE; следующий прогон дня не списывает | unit `ResubscribeTest::testReopenedDayFailsAgainWithoutSecondGraceIncrement` |
| К23 | Второе переоткрытие в тот же день | К22, затем ещё один opt-in | отказ (`OptInResult::PaymentFailedToday`, HTTP 409); статус SUSPENDED; ни вызова подписки, ни SMS, ни новых попыток | unit `ResubscribeTest::testSecondReopenSameDayIsRefused`, functional `SubscriptionCest::optInRefusedWhenTodayAlreadyReopened` |
| К24 | Повторная подписка после E1308 в тот же день | E1308 → SUSPENDED; opt-in | отказ 409, ничего не меняется, новых вызовов Direct Debit нет | unit `ResubscribeTest::testPermanentFailureDayIsNotReopened`, functional `SubscriptionCest::optInRefusedWhenTodayUnpaid` |
| К25 | STOP и повторная подписка в тот же день | STOP между намерением и списанием → день `SKIPPED`; opt-in; S1000; прогон | ACTIVE; день переоткрыт тем же id → `CHARGED`; одно списание | unit `ResubscribeTest::testResubscribeAfterStopReopensSkippedDay` |
| К26 | Повторная подписка в уже оплаченный день | S1000 → CHARGED; STOP; opt-in; прогон | ACTIVE, welcome; день остаётся `CHARGED`, нового вызова Direct Debit нет | unit `ResubscribeTest::testResubscribeOnChargedDayDoesNotChargeAgain` |
| К27 | `grace_days` не сбрасывается подпиской | GRACE (`grace_days=2`), STOP; на следующий день opt-in | ACTIVE, `grace_days=2`; первый неоплаченный день → SUSPENDED | unit `ResubscribeTest::testOptInKeepsGraceDays` |
| К28 | Переоткрытие после потерянного ответа | платформа списала, ответ потерян (UNKNOWN); STOP → день `SKIPPED`; opt-in; прогон | тот же `externalTrxId`, платформа отвечает E1337; одно списание; последняя попытка `DUPLICATE`; день `CHARGED` | unit `ResubscribeTest::testReopenedDayAfterLostAnswerGetsDuplicateNotSecondCharge` |
| К29 | Переоткрытый `SKIPPED`-день не оплачен | как К25, затем 3×E1326 | 3 попытки с тем же id; день `NOT_CHARGED`; `grace_days` 0 → 1; GRACE (В29) | unit `ResubscribeTest::testReopenedSkippedDayFailsAndRaisesGraceOnce` |
| К30 | Платформа отклонила повторную подписку | день `NOT_CHARGED` (E1326); STOP; opt-in, `/subscription/send` → E1312 | `PlatformRejected`; день `NOT_CHARGED`, `reopened_from` пуст; INACTIVE; новых списаний нет | unit `ResubscribeTest::testPlatformRefusalDoesNotReopenDay` |
