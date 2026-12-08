# CLAUDE.md — Daily Pass (carrier-billing daily subscription)

Тестовое задание: платная ежедневная подписка поверх мок-платформы оператора.
Оригинал задания: `ASSIGNMENT_SHORT.md` (копия в корне репо).
План, вопросы В1…Вn, чек-лист и контрольные примеры К1…Кn — в `PLAN.md`. Перед началом работы
сверяться с ним; задачу отмечать `[x]` только после выполнения её критерия «готово».

**Главный приоритет — деньги.** Списать не более одного раза за billing-день при дублях
вебхуков, повторных запусках job, ретраях и рестартах. Тонкий, доказуемо корректный срез
важнее широты. Автор должен уметь объяснить каждую строку на созвоне → никакого
«AI-мусора», неиспользуемого кода и лишних абстракций.

Общение с пользователем — на русском. Код, комментарии, `README.md`, `DECISIONS.md`,
сообщения коммитов — на английском (их читают проверяющие).

---

## Стек

- PHP 8.3 + Apache (`php:8.3-apache`), **Yii2 2.0.x** — минимальное API-приложение без
  шаблона basic (без assets, views, gii, debug), и `service/`, и `platform-mock/`.
- **MySQL 8.4** (InnoDB) — один контейнер, три БД: `daily_pass` (service), `daily_pass_test`
  (тесты service), `platform_mock` (mock, отдельный пользователь без доступа к БД service).
- Тесты: **Codeception 5** + модули Yii2/REST, против реальной MySQL (`daily_pass_test`).
- Всё запускается `docker compose up` на чистой машине, где есть только Docker.

## Структура репозитория

```
docker-compose.yml  .env.example
service/            # Yii2: подписки, вебхуки, биллинг
  Dockerfile  docker/{entrypoint.sh,apache.conf}  bin/test.sh  yii  web/index.php
  config/{env,common,web,console}.php  components/ controllers/ migrations/ tests/
platform-mock/      # Yii2: мок Carrier Platform + admin-эндпоинты (та же структура, без тестов)
docker/mysql/init/  # 01-databases.sh: daily_pass_test, platform_mock + пользователь мока
scripts/            # check.sh (проверки), smoke.sh (end-to-end против мока), claude-stop-hook.sh
.githooks/          # pre-commit → scripts/check.sh
README.md  DECISIONS.md  PLAN.md  ASSIGNMENT_SHORT.md
```

Конфиг: `config/env.php` даёт `env('NAME')` — обязательная переменная, без значения по
умолчанию в коде (умолчания только в compose). Логи — в stderr (`StderrLogTarget`), без
дампа `$_POST`/`$_SERVER` и без SQL-логов фреймворка (в них были бы идентификаторы абонентов).
`env.php`, `StderrLogTarget`, `HealthController`, Dockerfile и entrypoint намеренно
продублированы в двух приложениях: это два независимых деплоя.

## Docker / воспроизводимость (жёсткий gate)

- `docker compose up` — без `.env`, без ручных шагов. Значения по умолчанию задаются в
  compose через `${VAR:-default}`; `.env.example` документирует переменные.
- `composer install` выполняется **в Dockerfile** (бинарник из образа `composer:2`) по
  закоммиченному `composer.lock`; `vendor/` не коммитим. В образ service входят dev-зависимости,
  чтобы тесты шли в том же образе. Lock обновлять так (без локального PHP):
  `docker run --rm -v "<abs path>\service:/app" -w /app composer:2 composer update --no-install`.
- Ожидание MySQL — healthcheck + `depends_on: condition: service_healthy`. Entrypoint делает
  `php yii migrate --interactive=0` только перед запуском Apache; другие команды
  (`bin/test.sh`, `php yii ...`) выполняются как есть.
- Сервис `scheduler` — тот же образ service, `bin/scheduler.sh` гоняет `php yii billing/run` в цикле
  (`BILLING_INTERVAL_SECONDS`, по умолчанию 60 — первое списание вскоре после подписки, В30;
  `BILLING_SCHEDULER_ENABLED=0` — выключить).
  Стартует после healthy service, то есть после миграций.
- Порты наружу: service `8080`, mock `8081` (`SERVICE_PORT`, `PLATFORM_MOCK_PORT`). MySQL наружу
  **не публикуется** — на машине стоит OpenServer со своим MySQL на 3306.
- Docker Desktop на этой машине иногда обрывает соединение (`error during connect ... EOF`):
  это сбой движка, не кода — команду просто повторить.
- **Окончания строк:** `core.autocrlf=true` на этой машине. В `.gitattributes` обязательно
  `*.sh text eol=lf` (и Dockerfile) — иначе entrypoint с CRLF упадёт в Linux-контейнере
  у проверяющего.
- Перед сдачей: проверка с нуля — `docker compose down -v && docker compose build --no-cache && docker compose up`.

## Команды

```bash
docker compose up --build -d --wait                         # всё поднять (health: :8080/health, :8081/health)
docker compose run --rm service bin/test.sh                 # тесты service на daily_pass_test
docker compose run --rm service bin/test.sh Functional      # один suite / тест — аргументы codecept run
bash scripts/check.sh                                       # всё: гигиена + php -l + тесты + smoke против мока
CHECK_FAST=1 bash scripts/check.sh                          # только гигиена, без Docker
BILLING_SCHEDULER_ENABLED=0 docker compose up -d --wait && bash scripts/smoke.sh   # только smoke (В25)
git config core.hooksPath .githooks                         # включить pre-commit (один раз на клон)
docker compose exec service php yii billing/run                     # прогнать биллинг вручную
docker compose exec service php yii billing/run --date=2026-12-08   # за конкретный день
curl -X POST localhost:8080/admin/billing/run -H 'Content-Type: application/json' -d '{"date":"2026-12-08"}'
BILLING_SCHEDULER_ENABLED=0 docker compose up -d --wait             # без автопрогонов (ручные демо)
```

Проверки: pre-commit запускает полный `check.sh` (собирает образы из рабочего дерева).
Хук Claude Code `Stop` (`.claude/settings.json`) запускает быстрый режим и блокирует
завершение хода при нарушениях — их нужно исправить, а не обходить.

---

## Доменная модель (service)

**subscriber**: `id` (PK, внутренний), `subscriber_ref` (строка от платформы, UNIQUE, **непрозрачная**),
`status` ∈ `ACTIVE | GRACE | SUSPENDED | INACTIVE`, `grace_days`, `last_event_at`,
`created_at`, `updated_at`.

**charge_attempt** (журнал/аудит, append-only по смыслу): `id`, `subscriber_id`,
`billing_date` (DATE), `external_trx_id`, `attempt_no`, `amount` (DECIMAL(10,2)), `currency`,
`status` ∈ `PENDING | SUCCESS | FAILED_TRANSIENT | FAILED_PERMANENT | DUPLICATE | UNKNOWN | CANCELLED`,
`status_code`, `status_detail`, `internal_trx_id`, `reference_id`, `created_at`, `updated_at`.

**billing_day** (одна строка на подписчика на день — замок «не более одного списания»):
`UNIQUE(subscriber_id, billing_date)`, `external_trx_id` UNIQUE, `outcome` ∈ `IN_PROGRESS | CHARGED | NOT_CHARGED | SKIPPED`.

**notification_event** (дедуп вебхуков): хэш/ключ `(subscriber_ref, status, timeStamp)` UNIQUE + сырой payload.

**sms_log** (исходящие MT для аудита): тип (`WELCOME|RECEIPT|GOODBYE|...`), текст, статус ответа.

Финансовый вопрос «был ли X списан сегодня и какой reference?» = один запрос к
`billing_day ⋈ charge_attempt` → отдаётся эндпоинтом статуса.

## Что нельзя нарушать

### Процесс и репозиторий

- Не коммитить `vendor/`, `.env`, реальные секреты. Перед коммитом работает `scripts/check.sh`
  (через `.githooks/pre-commit`); не обходить его (`--no-verify`) без явной просьбы пользователя.
- Shell-скрипты и Dockerfile — только LF (закреплено в `.gitattributes`). Никаких ручных шагов
  в запуске: всё, что нужно, делает `docker compose up`.
- Мок отражает контракт из задания. Не подгонять мок под ошибку в service.
- Не ослаблять, не удалять и не пропускать тест на денежном пути, чтобы он позеленел.
  Красный тест — повод чинить код или обсудить с пользователем.
- Тесты на контрольные примеры денежного пути пишутся и падают **до** реализации (см. PLAN.md §4).
- Задачу в PLAN.md отмечать `[x]` только после выполнения её критерия «готово».

### Инварианты денег

1. **externalTrxId детерминирован**: `DP-{subscriber.id}-{YYYYMMDD}` (внутренний PK, не MSISDN —
   алиас может быть маскированным/длинным). Один id на (подписчик, billing-день).
   Любой повтор в этот день (E1326, E1318, таймаут, рестарт) идёт **с тем же id**.
   Новый id = только новый billing-день. Так дубль блокируется и нашей БД, и платформой (E1337).
2. **Строка `billing_day` создаётся до HTTP-вызова** и коммитится вместе с попыткой `PENDING`
   отдельной транзакцией (В13): намерение списать видно в журнале, даже если процесс упадёт во
   время HTTP. Строка уже есть: `IN_PROGRESS` → дозавершить тем же id; закрытый день → пропуск.
   Исключение (В26–В28): повторная подписка может один раз переоткрыть **сегодняшний** день
   `NOT_CHARGED` (E1326) или `SKIPPED` → `IN_PROGRESS` с **тем же** id; `CHARGED` и E1308 не
   переоткрываются никогда. Строк на день всегда одна, новый id на тот же день — запрещён.
3. **Гонка opt-out vs charge**: в транзакции, которая вызывает Direct Debit, `SELECT ... FOR UPDATE`
   строки subscriber, перепроверка `status IN (ACTIVE, GRACE)` под блокировкой (STOP успел →
   попытка `CANCELLED`, день `SKIPPED`, без вызова; если это `PENDING` от упавшего прогона,
   попытка `UNKNOWN` на сверку — запрос мог дойти до платформы, В17), и блокировка держится до записи
   результата Direct Debit. Opt-out берёт ту же блокировку. Итог: либо STOP закоммичен раньше →
   job видит INACTIVE и пропускает; либо списание за сегодня завершено раньше STOP (легитимно).
   HTTP-клиент с жёстким таймаутом (connect/read), чтобы блокировка не висела.
4. **Неизвестный исход** (таймаут, сеть, 5xx, невалидный ответ) ≠ «не списано». Попытка остаётся
   `UNKNOWN`, повтор только с тем же `externalTrxId`. На рестарте незавершённые дни дорабатываются
   тем же id.
5. **E1337** на нашем повторе трактуем как «уже списано ранее (ответ потерялся)» → день `CHARGED`,
   без нового списания, помечаем для сверки. Не ретраим.
6. Вебхук **никогда** не инициирует списание (`CHARGE`/`PENDING` — только логируем).
7. Суммы — строка/DECIMAL с 2 знаками, никаких float. Сумма и валюта из env (`DAILY_FEE`, `CURRENCY`).
8. Billing-день считается в таймзоне `BILLING_TZ` (env), не в TZ сервера.

## Классификация кодов (§E)

| Код | Класс | Действие |
|---|---|---|
| `S1000` | ok | `CHARGED`, сохранить `referenceId`, SMS-квитанция с `referenceId` |
| `E1326` | retry-able (баланс) | bounded retries с backoff в пределах дня, тот же id → затем grace-политика |
| `E1318` | retry-able (throttle) | backoff + jitter, тот же id; не влияет на grace |
| `E1308` | permanent | `SUSPENDED`, без ретраев |
| `E1337` | non-retry-able | см. инвариант 5 |
| прочее / сеть | unknown | инвариант 4 |

Классификатор — одна чистая функция/enum, покрытая unit-тестом на каждый код.

## Политика E1326 (grace) — решено: Grace 3 дня

- В течение billing-дня до 3 попыток (`E1326_MAX_ATTEMPTS`) с экспоненциальным backoff,
  все с тем же `externalTrxId`.
- Все попытки дня неуспешны → подписчик `GRACE` (доступ сохраняется), `grace_days++`.
- Успешное списание в любой день → `ACTIVE`, `grace_days = 0`. Повторная подписка `grace_days` **не**
  сбрасывает (В7); за один billing-день `grace_days` растёт не больше одного раза (В29).
- `grace_days` достиг `GRACE_DAYS_LIMIT` (=3, env) → `SUSPENDED`, дальше не списываем.
- Лимит попыток E1326 — на каждое открытие дня; переоткрытие повторной подпиской — одно в день (В27).
- Долг за пропущенные дни **не взыскиваем** (каждый день — независимое списание).

## Внешние эндпоинты service (черновик)

- `POST /subscriptions` `{msisdn}` — opt-in (F1). Валидация `^tel:\d{8,15}$`. Повторный opt-in
  активного — 200/409 без вызова платформы и без повторного welcome SMS.
- `POST /platform/notification` — вебхук §B (F2), ответ `{"statusCode":"S1000",...}`.
- `POST /platform/mo` — входящее SMS §C (F4), `STOP` (регистр/пробелы нормализуем).
- `GET /subscriptions/{subscriberRef}` — статус + история списаний (F5).
- `POST /admin/billing/run` — ручной запуск биллинга (демо).

Валидация на границе: MSISDN строго только там, где его вводит наш пользователь (opt-in).
В вебхуках/MO `subscriberId`/`sourceAddress` — **непрозрачный алиас**: проверяем только
непустоту, длину и допустимый набор символов, ничего из него не парсим.

## platform-mock

- `/subscription/send`, `/sms/send`, `/caas/direct/debit` по контракту приложения.
- Проверяет `applicationId`/`password` из env (те же значения, что у service).
- Direct Debit: код ответа настраивается — глобально (env + admin), per-subscriber и
  «следующие N запросов вернут X». Дедуп: id, уже успешно списанный, → `E1337`;
  id с неуспешной попыткой можно повторить.
- Хранит все SMS, запросы подписки и списания → видны через JSON `GET /admin/...` (без HTML-UI).
- Admin-триггеры: отправить notification (`REGISTERED/UNREGISTERED`, с параметром `times` для
  демо дубликата), отправить MO `STOP`.
- Реализовано (этап 2): приоритет кода списания — очередь `next` > per-subscriber > глобальный
  (строка `debit_rule` с ключом `*`) > env `MOCK_DEBIT_DEFAULT_CODE`. Принимается любой код
  `^[SE]\d{4}$` (для демо «неизвестного» кода). Дедуп — UNIQUE `charge.charged_trx_id`
  (заполнен только у S1000), так что и параллельные дубли дают ровно один S1000.
- Собственные коды мока (не из §E): `E1312` + HTTP 401 — неверные credentials; `E1300` + HTTP 400 —
  невалидное поле. Для service это «прочее» → unknown. `internalTrxId`/`referenceId` выводятся из id строки.
- Admin `notify`/`mo` возвращают HTTP-статус и тело ответа service по каждой доставке (curl, таймауты 3/10 с).
  Все `times` доставок — один и тот же payload с одним `timeStamp`.
- Эндпоинты и `curl` — в README, раздел «Platform mock».

## Безопасность и логи

- `applicationId`, `password` — только из env. Никогда не логировать тело запросов к платформе
  целиком; MSISDN в логах маскировать.
- Никаких реальных секретов в репо; дефолты в compose — явно демо-значения.

## Тесты (обязательные, это баллы)

- **charge-once**: два прогона job за один день → одно списание в мок/журнале; рестарт посреди
  (`PENDING`/`UNKNOWN`) → дозавершение тем же id, без второго списания.
- **duplicate webhook**: один и тот же `REGISTERED` дважды → одно состояние, ноль лишних списаний.
- **retry classification**: каждый код §E → правильный класс и действие; E1308 не ретраится;
  E1326 ретраится с тем же `externalTrxId`.
- **opt-out vs charge race**: детерминированно — хук между выборкой кандидатов и блокировкой,
  в котором коммитится STOP → job пропускает подписчика. Платформа в тестах — подменяемый
  клиент (интерфейс `PlatformClient`) с программируемыми ответами.

## Стиль кода

- Маленькие классы: `PlatformClient` (HTTP), `ChargeCodeClassifier`, `BillingService`,
  `SubscriptionService`, `SmsService`. Контроллеры тонкие.
- Без мёртвого кода, без «на будущее». Комментарии — только «почему», не «что».
- Out of scope (только упомянуть в DECISIONS.md): auth/SSO, мультивалютность, USSD, DLR,
  Query Balance, прод-инфраструктура, красивый UI.
