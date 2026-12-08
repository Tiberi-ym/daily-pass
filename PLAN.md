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
| В7 | Можно ли подписаться повторно из SUSPENDED / INACTIVE? | ⏳ по умолчанию | Да, новый opt-in → ACTIVE, `grace_days=0` |
| В8 | Сообщать платформе `action:"0"` при SUSPENDED? | ⏳ по умолчанию | Нет, только локальный статус + SMS-уведомление |
| В9 | `BILLING_TZ` | ⏳ по умолчанию | `UTC` |
| В10 | Язык README / DECISIONS / кода | ⏳ по умолчанию | английский |
| В11 | Сумма и валюта | ⏳ по умолчанию | `5.00 XTS` из env |
| В12 | Доступ в GRACE (что получает подписчик)? | ⏳ по умолчанию | Сервис абстрактный — GRACE влияет только на биллинг и статус |

⏳ = принято по умолчанию, работаем так, пока не скажут иначе.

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
- [ ] **T2.1** `POST /subscription/send` (проверка credentials, ответ REGISTERED/UNREGISTERED).
- [ ] **T2.2** `POST /sms/send` — сохраняет сообщения; `GET /admin/sms` — просмотр.
- [ ] **T2.3** `POST /caas/direct/debit` — код из конфигурации (глобально / per-subscriber / «следующие N = X»), дедуп по успешному id → E1337, хранение списаний.
- [ ] **T2.4** Admin: `POST /admin/charge-config`, `POST /admin/notify` (`status`, `times`), `POST /admin/mo` (STOP), `GET /admin/charges`.
- [ ] **T2.5** Неверный пароль → ошибка, пароль в логи не попадает.
  **Готово:** каждый эндпоинт проверен `curl` из README; мок отдаёт S1000/E1326/E1308/E1337/E1318 по настройке.

### Этап 3 — ядро service (+ красные тесты на деньги)
- [ ] **T3.1** Миграции: `subscriber`, `billing_day`, `charge_attempt`, `notification_event`, `sms_log` с UNIQUE-ключами из CLAUDE.md.
- [ ] **T3.2** `PlatformClient` (интерфейс + HTTP-реализация, таймауты, маскирование в логах) и `FakePlatformClient` для тестов.
- [ ] **T3.3** `ChargeCodeClassifier` (S1000 / retry-able / permanent / duplicate / unknown).
- [ ] **T3.4** Валидаторы: MSISDN `^tel:\d{8,15}$`, непрозрачный алиас, сумма 2 знака.
- [ ] **T3.5** Тесты на К3, К4, К6–К10, К13, К16 написаны по §4 и падают (реализации ещё нет).
  **Готово:** unit-тесты классификатора (К18) и валидаторов зелёные; тесты T3.5 существуют и красные по понятной причине.

### Этап 4 — F1, F2, F5
- [ ] **T4.1** `POST /subscriptions` — opt-in, ACTIVE, welcome SMS; повторный — без вызова платформы и SMS.
- [ ] **T4.2** `POST /platform/notification` — REGISTERED/UNREGISTERED, дедуп, устаревшие события игнор, ответ S1000.
- [ ] **T4.3** `GET /subscriptions/{ref}` — статус, `grace_days`, списание за сегодня (`referenceId`) и история.
  **Готово:** контрольные примеры К1, К2, К5, К11 проходят вручную и в тестах.

### Этап 5 — F3 биллинг
- [ ] **T5.1** `BillingService::runForDate(date)`: выборка ACTIVE/GRACE → на каждого: lock → перепроверка → `billing_day` → `charge_attempt` → Direct Debit → результат.
- [ ] **T5.2** Повторы E1326/E1318 с backoff, тот же id, bounded.
- [ ] **T5.3** Grace-политика: GRACE / сброс / SUSPENDED.
- [ ] **T5.4** E1308 → SUSPENDED без повторов; E1337 → CHARGED + флаг сверки; UNKNOWN → дозавершение тем же id.
- [ ] **T5.5** Receipt SMS с `referenceId`; console `yii billing/run [--date]`, `POST /admin/billing/run`;
  сервис `scheduler` в compose (цикл `billing/run`, `BILLING_SCHEDULER_ENABLED`, `BILLING_INTERVAL_SECONDS`).
  **Готово:** К3, К4, К6, К7, К8, К9, К10 проходят.

### Этап 6 — F4 opt-out
- [ ] **T6.1** `POST /platform/mo`: `STOP` (нормализация регистра/пробелов) → `/subscription/send action:"0"` → INACTIVE → goodbye SMS; под той же блокировкой, что биллинг.
- [ ] **T6.2** Нераспознанное MO → ответ S1000, ничего не меняем.
  **Готово:** К12, К13 проходят.

### Этап 7 — тесты (money paths)
- [ ] **T7.1** charge-once: двойной прогон, рестарт с PENDING/UNKNOWN.
- [ ] **T7.2** duplicate webhook.
- [ ] **T7.3** retry classification (каждый код).
- [ ] **T7.4** opt-out vs charge race (детерминированный хук).
- [ ] **T7.5** grace: 3 дня E1326 → SUSPENDED; успех на 2-й день → ACTIVE.
  **Готово:** `docker compose run --rm service vendor/bin/codecept run` — всё зелёное на чистом стенде.

### Этап 8 — документация и сдача
- [ ] **T8.1** README: запуск, переменные, `curl` для каждого сценария (opt-in, успех, E1326, дубль вебхука, STOP), SQL/эндпоинт для финансиста.
- [ ] **T8.2** DECISIONS.md (~½ страницы): externalTrxId, E1337, блокировки, grace, out of scope, известные пробелы.
- [ ] **T8.3** Проверка секретов: `git grep -i password` — только env/примеры; логи без пароля и полных MSISDN.
- [ ] **T8.4** Финальный прогон с нуля (свежий `git clone` в другую папку) + acceptance-чек-лист задания.
  **Готово:** все пункты acceptance checklist задания отмечены.

---

## 4. Контрольные примеры

Дата по умолчанию: billing-день `2026-12-08`, `BILLING_TZ=UTC`, `DAILY_FEE=5.00`, `CURRENCY=XTS`.
Подписчик A — `tel:1000000001` (после opt-in `subscriber.id = 1`, id транзакции `DP-1-20261208`).

**Правило:** тесты на денежные примеры (К3, К4, К6–К10, К13, К16, К18) пишутся и должны падать
**до** реализации этапов 5–6 — сразу после этапа 3. Остальные — вместе с реализацией этапа.
Имена тестов — рабочие, уточняются при создании; при переименовании обновить столбец «Тест».
Типы: unit = `tests/unit` (сервисы с `FakePlatformClient`, реальная MySQL),
functional = `tests/functional` (HTTP-эндпоинты service), manual = проверка руками по README.

| # | Сценарий | Шаги | Ожидаемый результат | Тест |
|---|---|---|---|---|
| К1 | Opt-in | `POST /subscriptions {"msisdn":"tel:1000000001"}` | 201; A = ACTIVE; в моке 1 вызов `/subscription/send action:"1"` и 1 welcome SMS | functional `SubscriptionCest::optInActivatesAndSendsWelcome` |
| К2 | Повторный opt-in | К1 ещё раз | 200/409; вызовов платформы и SMS не прибавилось | functional `SubscriptionCest::repeatedOptInIsNoop` |
| К3 | Успешное списание | мок: S1000; `billing/run` | 1 списание в моке; `billing_day` CHARGED; `charge_attempt` с `referenceId`; receipt SMS содержит `referenceId` | unit `BillingServiceTest::testSuccessChargesOnceAndSendsReceipt` |
| К4 | Двойной прогон | К3, затем `billing/run` ещё раз | В моке по-прежнему 1 списание; новых `charge_attempt` нет | unit `BillingServiceTest::testSecondRunSameDayDoesNotCharge` |
| К5 | Дубль вебхука | `POST /admin/notify {"subscriberId":"tel:1000000001","status":"REGISTERED","times":2}`, затем `billing/run` | Состояние A не изменилось; 1 запись `notification_event`; списаний ровно столько же, сколько без дубля | functional `NotificationCest::duplicateRegisteredDoesNotChargeTwice` |
| К6 | E1326 в пределах дня | мок: «следующие 2 = E1326», потом S1000 | 3 попытки с одним `DP-1-20261208`; итог CHARGED; A = ACTIVE | unit `BillingServiceTest::testInsufficientBalanceRetriesWithSameTrxId` |
| К7 | Grace → SUSPENDED | мок: E1326 всегда; `billing/run --date` для 08, 09, 10 декабря | после 08: GRACE, grace_days=1; после 09: 2; после 10: SUSPENDED; 11-го не списываем; id `DP-1-20261208/09/10` | unit `GracePolicyTest::testThreeUnpaidDaysSuspend` |
| К8 | Возврат из grace | К7 два дня, затем S1000 на 10-е | A = ACTIVE, grace_days=0 | unit `GracePolicyTest::testSuccessResetsGrace` |
| К9 | E1308 | мок: E1308 | 1 попытка, без повторов; A = SUSPENDED; следующий прогон пропускает A | unit `BillingServiceTest::testPermanentErrorSuspendsWithoutRetry` |
| К10 | E1337 / потерянный ответ | мок списал `DP-1-20261208`, а service получил таймаут (UNKNOWN); повторный прогон | повтор с тем же id → E1337 → день CHARGED (флаг сверки), второго списания в моке нет | unit `BillingServiceTest::testDuplicateAfterLostResponseMarksCharged` |
| К11 | Статус | `GET /subscriptions/tel:1000000001` | статус, grace_days, сегодняшнее списание с `referenceId` или его отсутствие | functional `SubscriptionCest::statusShowsTodayCharge` |
| К12 | STOP | `POST /admin/mo {"sourceAddress":"tel:1000000001","message":" stop "}`, затем `billing/run` | вызов `action:"0"`; A = INACTIVE; goodbye SMS; списание пропущено | functional `MoCest::stopOptsOutAndBillingSkips` |
| К13 | Гонка STOP vs charge | тест: STOP коммитится между выборкой кандидатов и блокировкой | job перепроверяет под блокировкой и пропускает A; 0 списаний | unit `BillingRaceTest::testOptOutBetweenSelectAndLockSkipsCharge` |
| К14 | Маскированный алиас | вебхук REGISTERED с `subscriberId = "tel:B%3CmaskedXYZ"`, затем `billing/run` | создаётся/активируется подписчик, списание идёт с этим алиасом, ничего не парсится | functional `NotificationCest::maskedAliasIsTreatedAsOpaque` |
| К15 | Невалидный ввод | opt-in `"msisdn":"1000000001"`, `"tel:12ab"`, пустое | 422, к платформе не обращаемся | unit `MsisdnValidatorTest` + functional `SubscriptionCest::invalidMsisdnRejected` |
| К16 | Рестарт | `charge_attempt` PENDING (процесс упал до ответа), рестарт, `billing/run` | дозавершение тем же id; итог в моке — не больше 1 списания | unit `BillingServiceTest::testRestartResumesPendingWithSameTrxId` |
| К17 | Секреты | `docker compose logs` после К1–К12 | нет значения `PLATFORM_PASSWORD`, MSISDN замаскированы | manual + `scripts/check.sh` (литералы в коде) |
| К18 | Классификация кодов | каждый код §E + сетевая ошибка/5xx | S1000→ok; E1326, E1318→retry-able; E1308→permanent; E1337→duplicate; прочее→unknown | unit `ChargeCodeClassifierTest` (data provider) |
