# Daily Pass

A paid daily subscription on top of a mobile Carrier Platform: opt-in, one charge per billing
day, SMS receipt, opt-out by texting `STOP`. Two applications (PHP 8.3, Yii2, MySQL 8.4):

- `service/` — the subscription service, `http://localhost:8080`
- `platform-mock/` — a mock of the Carrier Platform, `http://localhost:8081` (see [Platform mock](#platform-mock))

Design choices and known gaps: [DECISIONS.md](DECISIONS.md).

## Run

Only Docker is needed. No `.env` file: every variable has a demo default in `docker-compose.yml`.

```bash
docker compose up --build            # or: docker compose up --build -d --wait
curl -s localhost:8080/health        # {"status":"ok"}
curl -s localhost:8081/health
```

The service applies its migrations on start. The `scheduler` container runs the daily job
(`php yii billing/run`) at start and then every `BILLING_INTERVAL_SECONDS` (60: a new subscriber is charged within a minute). For the
scenarios below turn it off, so that only your own calls start billing runs:

```bash
BILLING_SCHEDULER_ENABLED=0 docker compose up --build -d --wait
docker compose down -v               # stop and delete all data
```

### Configuration

Overrides go in the environment or a `.env` file; all variables are listed in
[.env.example](.env.example). The ones that change behaviour:

| Variable | Default | Meaning |
|---|---|---|
| `DAILY_FEE`, `CURRENCY` | `5.00`, `XTS` | the daily charge; the fee must have exactly 2 decimals |
| `BILLING_TZ` | `UTC` | time zone of the billing day |
| `E1326_MAX_ATTEMPTS` | `3` | insufficient-balance attempts per opening of a billing day (a re-opt-in may reopen it once) |
| `E1318_MAX_ATTEMPTS` | `3` | throttled attempts per run |
| `GRACE_DAYS_LIMIT` | `3` | unpaid days in a row before suspension |
| `BILLING_SCHEDULER_ENABLED`, `BILLING_INTERVAL_SECONDS` | `1`, `60` | the scheduler container |
| `PLATFORM_APP_ID`, `PLATFORM_PASSWORD` | demo values | credentials the service sends and the mock checks |
| `MOCK_DEBIT_DEFAULT_CODE` | `S1000` | Direct Debit outcome of the mock without overrides |
| `SERVICE_PORT`, `PLATFORM_MOCK_PORT` | `8080`, `8081` | host ports |

## Service API

| Endpoint | |
|---|---|
| `POST /subscriptions` `{"msisdn":"tel:1000000001"}` | opt-in (F1). 201 subscribed (`graceDays` kept; today's unpaid day reopened, scenario 8), 409 with a `reason`: already ACTIVE/GRACE, or today's payment failed and cannot be retried (nothing sent), 422 invalid MSISDN (`tel:` + 8–15 digits), 502 the platform did not confirm. The body is the subscriber's state. |
| `GET /subscriptions/{subscriberRef}` | state (F5): status, grace days, today's charge, every charge attempt. The ref is percent-encoded in the path. 404 unknown. |
| `POST /platform/notification` | §B webhook (F2), answers `S1000`; 400 `E1300` invalid field, 401 `E1312` foreign `applicationId`. |
| `POST /platform/mo` | §C inbound SMS (F4): `STOP` opts out, other text is acknowledged and ignored. Same error answers. |
| `POST /admin/billing/run` `{"date":"YYYY-MM-DD"}` | runs the daily job now (F3), demo only. `date` is optional, today or earlier; 409 while another run is in progress. |

The same job from the console: `docker compose exec service php yii billing/run [--date=YYYY-MM-DD]`.

## Scenarios

Run in order on a fresh stack started with `BILLING_SCHEDULER_ENABLED=0` (bash). Responses are
shortened to the relevant fields. A billing run charges every subscriber due; each scenario uses
its own MSISDN. The number in `DP-{id}-{date}` is the subscriber's internal id; the values below
are what a fresh stack gives, with today's date (ids have gaps: a repeated opt-in or a STOP uses up
an auto-increment value).

```bash
S=http://localhost:8080; M=http://localhost:8081; J='Content-Type: application/json'
```

### 1. Opt-in

```bash
curl -s -X POST $S/subscriptions -H "$J" -d '{"msisdn":"tel:1000000001"}'
# 201 {"subscriberRef":"tel:1000000001","status":"ACTIVE","graceDays":0,"today":{"charged":false,...},"charges":[]}
curl -s "$M/admin/subscriptions?subscriberId=tel:1000000001"   # one /subscription/send call, "action":"1"
curl -s "$M/admin/sms?destination=tel:1000000001"              # "Welcome to Daily Pass! You will be charged 5.00 XTS per day. ..."

curl -s -w ' %{http_code}\n' -X POST $S/subscriptions -H "$J" -d '{"msisdn":"tel:1000000001"}'
# ... 409 — no new platform call, no second welcome SMS
curl -s -w ' %{http_code}\n' -X POST $S/subscriptions -H "$J" -d '{"msisdn":"1000000001"}'
# {"name":"Unprocessable entity","message":"msisdn must be \"tel:\" followed by 8 to 15 digits",...} 422
```

### 2. Daily charge success, and a second run the same day

```bash
curl -s -X POST $S/admin/billing/run -H "$J" -d '{}'           # {"billingDate":"2026-12-08"}
curl -s -X POST $S/admin/billing/run -H "$J" -d '{}'           # the second run of the day
curl -s $S/subscriptions/tel:1000000001
# "status":"ACTIVE","today":{"charged":true,"outcome":"CHARGED","externalTrxId":"DP-1-20261208","referenceId":"80000001",...}
# "charges":[{"externalTrxId":"DP-1-20261208","attemptNo":1,"amount":"5.00","currency":"XTS","status":"SUCCESS","statusCode":"S1000","referenceId":"80000001",...}]
curl -s "$M/admin/charges?subscriberId=tel:1000000001"         # exactly one debit: DP-1-20261208, S1000
curl -s "$M/admin/sms?destination=tel:1000000001"              # + "Daily Pass: 5.00 XTS charged for 2026-12-08. Reference: 80000001. ..."
```

### 3. Insufficient balance (`E1326`): retries with one id, then grace

```bash
curl -s -X POST $S/subscriptions -H "$J" -d '{"msisdn":"tel:1000000002"}'
curl -s -X POST $M/admin/charge-config -H "$J" -d '{"subscriberId":"tel:1000000002","code":"E1326"}'
curl -s -X POST $S/admin/billing/run -H "$J" -d '{}'           # ~3 s: backoff between attempts
curl -s $S/subscriptions/tel:1000000002
# "status":"GRACE","graceDays":1,"today":{"charged":false,"outcome":"NOT_CHARGED","externalTrxId":"DP-3-20261208",...}
# "charges": attempts 3, 2, 1 — all DP-3-20261208, FAILED_TRANSIENT, E1326
curl -s "$M/admin/charges?subscriberId=tel:1000000002"         # three debits, one externalTrxId
curl -s -X POST $M/admin/charge-config -H "$J" -d '{"subscriberId":"tel:1000000002","code":null}'
```

The subscriber keeps the subscription in GRACE; the next billing day is charged normally, and a
success resets `graceDays` to 0. After `GRACE_DAYS_LIMIT` unpaid days the subscriber is
SUSPENDED (covered by `GracePolicyTest`). A top-up within the day:

```bash
curl -s -X POST $S/subscriptions -H "$J" -d '{"msisdn":"tel:1000000003"}'
curl -s -X POST $M/admin/charge-config -H "$J" -d '{"next":["E1326","E1326"]}'
curl -s -X POST $S/admin/billing/run -H "$J" -d '{}'
curl -s $S/subscriptions/tel:1000000003                        # "status":"ACTIVE","today":{"charged":true,"externalTrxId":"DP-4-20261208",...}
curl -s "$M/admin/charges?subscriberId=tel:1000000003"         # E1326, E1326, S1000 — all DP-4-20261208
```

### 4. Permanent error (`E1308`): suspended, no retry

```bash
curl -s -X POST $S/subscriptions -H "$J" -d '{"msisdn":"tel:1000000004"}'
curl -s -X POST $M/admin/charge-config -H "$J" -d '{"subscriberId":"tel:1000000004","code":"E1308"}'
curl -s -X POST $S/admin/billing/run -H "$J" -d '{}'
curl -s $S/subscriptions/tel:1000000004
# "status":"SUSPENDED","today":{"outcome":"NOT_CHARGED",...},"charges":[{"attemptNo":1,"status":"FAILED_PERMANENT","statusCode":"E1308",...}]
curl -s "$M/admin/charges?subscriberId=tel:1000000004"         # one debit only
curl -s -X POST $M/admin/charge-config -H "$J" -d '{"subscriberId":"tel:1000000004","code":null}'
```

### 5. Duplicate webhook

The mock delivers the same `REGISTERED` event (same payload and `timeStamp`) twice, for a masked
alias the service has not seen yet:

```bash
curl -s -X POST $M/admin/notify -H "$J" -d '{"subscriberId":"tel:masked-7f3a9c","status":"REGISTERED","times":2}'
# "deliveries":[{"httpStatus":200,"body":{"statusCode":"S1000",...}},{"httpStatus":200,"body":{"statusCode":"S1000",...}}]
curl -s $S/subscriptions/tel:masked-7f3a9c                     # "status":"ACTIVE","charges":[]
curl -s -X POST $S/admin/billing/run -H "$J" -d '{}'
curl -s "$M/admin/charges?subscriberId=tel:masked-7f3a9c"      # exactly one debit, S1000
docker compose exec mysql mysql -udaily_pass -pdaily-pass-demo daily_pass \
  -e "SELECT subscriber_ref, status, event_timestamp FROM notification_event"   # one row
```

A notification never starts a charge and never sends SMS; the second delivery is answered
`S1000` and changes nothing.

### 6. Opt-out (`STOP`), then a billing run

```bash
curl -s -X POST $S/subscriptions -H "$J" -d '{"msisdn":"tel:1000000005"}'
curl -s -X POST $M/admin/mo -H "$J" -d '{"sourceAddress":"tel:1000000005","message":" stop "}'
# "delivery":{"httpStatus":200,"body":{"statusCode":"S1000","statusDetail":"Success"}}
curl -s -X POST $S/admin/billing/run -H "$J" -d '{}'
curl -s $S/subscriptions/tel:1000000005                        # "status":"INACTIVE","charges":[]
curl -s "$M/admin/charges?subscriberId=tel:1000000005"         # []
curl -s "$M/admin/subscriptions?subscriberId=tel:1000000005"   # "action":"1", then "action":"0"
curl -s "$M/admin/sms?destination=tel:1000000005"              # welcome, then "You have unsubscribed from Daily Pass ..."
```

### 7. Lost response: unknown outcome, then `E1337`

The platform charges, but the service does not get a usable answer. Simulated with an unknown
code for the first call, then a direct debit at the mock with the same id:

```bash
curl -s -X POST $S/subscriptions -H "$J" -d '{"msisdn":"tel:1000000006"}'
curl -s -X POST $M/admin/charge-config -H "$J" -d '{"next":["E9999"]}'
curl -s -X POST $S/admin/billing/run -H "$J" -d '{}'
curl -s $S/subscriptions/tel:1000000006
# "today":{"charged":false,"outcome":"IN_PROGRESS","externalTrxId":"DP-9-20261208",...},"charges":[{"status":"UNKNOWN","statusCode":"E9999",...}]
TRX=$(curl -s $S/subscriptions/tel:1000000006 | grep -o 'DP-[0-9]*-[0-9]*' | head -n 1)

# The charge that "went through" at the platform:
curl -s -X POST $M/caas/direct/debit -H "$J" \
  -d "{\"applicationId\":\"APP_000123\",\"password\":\"demo-password-change-me\",\"externalTrxId\":\"$TRX\",\"subscriberId\":\"tel:1000000006\",\"paymentInstrumentName\":\"Mobile Account\",\"amount\":\"5.00\",\"currency\":\"XTS\"}"

curl -s -X POST $S/admin/billing/run -H "$J" -d '{}'           # retries the same id
curl -s $S/subscriptions/tel:1000000006
# "today":{"charged":true,"outcome":"CHARGED","referenceId":null,"needsReconciliation":true},"reconciliationDays":["2026-12-08"]
# "charges": attempt 2 DUPLICATE E1337, attempt 1 UNKNOWN E9999
curl -s "$M/admin/charges?externalTrxId=$TRX"                  # E9999, S1000, E1337 — one successful debit
```

The receipt says the reference number will follow; the day is flagged for reconciliation.

### 8. Re-subscribing on an unpaid day

A STOP and a new opt-in must not buy a free day. The subscriber from scenario 3 (GRACE, today
`NOT_CHARGED`) opts out and in again: the opt-in keeps `graceDays` and reopens today's single
`billing_day` row with the same id; the next run charges it (with the scheduler on, within
`BILLING_INTERVAL_SECONDS`).

```bash
curl -s -X POST $M/admin/mo -H "$J" -d '{"sourceAddress":"tel:1000000002","message":"STOP"}'
curl -s -X POST $S/subscriptions -H "$J" -d '{"msisdn":"tel:1000000002"}'
# 201 "status":"ACTIVE","graceDays":1,"today":{"outcome":"IN_PROGRESS","externalTrxId":"DP-3-20261208",...}
curl -s -X POST $S/admin/billing/run -H "$J" -d '{}'
curl -s $S/subscriptions/tel:1000000002
# "status":"ACTIVE","graceDays":0,"today":{"charged":true,"externalTrxId":"DP-3-20261208",...} — attempt 4, SUCCESS
```

A day is reopened once, and never after `E1308`. The subscriber from scenario 4 is refused, and
nothing is sent to the platform or the subscriber:

```bash
curl -s -w ' %{http_code}\n' -X POST $S/subscriptions -H "$J" -d '{"msisdn":"tel:1000000004"}'
# {"reason":"Today's billing day cannot be reopened, please try again tomorrow","status":"SUSPENDED",...} 409
```

A day already `CHARGED` stays charged: a STOP and a new opt-in that day give a plain 201.

### Was X charged today, and what is the reference?

`GET /subscriptions/{ref}` answers it in `today`. The same from the database:

```bash
docker compose exec mysql mysql -udaily_pass -pdaily-pass-demo daily_pass -e "
  SELECT s.subscriber_ref, d.billing_date, d.outcome, d.external_trx_id,
         a.status, a.reference_id, a.created_at AS charged_at
  FROM subscriber s
  LEFT JOIN billing_day d ON d.subscriber_id = s.id AND d.billing_date = '$(date -u +%F)'
  LEFT JOIN charge_attempt a ON a.external_trx_id = d.external_trx_id AND a.status IN ('SUCCESS', 'DUPLICATE')
  WHERE s.subscriber_ref = 'tel:1000000001'"
# tel:1000000001  2026-12-08  CHARGED  DP-1-20261208  SUCCESS  80000001  2026-12-08 14:55:26.281
```

`outcome = CHARGED` means charged. `DUPLICATE` (no `reference_id`) is a charge whose answer was
lost: the reference is in the platform's records for that `external_trx_id`. The date is the
billing day in `BILLING_TZ` (`date -u` matches the default `UTC`). Every attempt is in
`charge_attempt`.

## Tests

```bash
docker compose run --rm service bin/test.sh             # Codeception, unit + functional, on the daily_pass_test database
docker compose run --rm service bin/test.sh Functional  # one suite; arguments go to `codecept run`
BILLING_SCHEDULER_ENABLED=0 docker compose up -d --wait && bash scripts/smoke.sh   # end to end against the mock
bash scripts/check.sh                                   # hygiene checks, php -l, tests, smoke
```

Tests run against a real MySQL with a programmable fake platform client. The money paths:

- charge once: `BillingServiceTest` (second run, restart with `PENDING`/`UNKNOWN`, previous open day),
  `BillingRaceTest::testConcurrentRunExitsWithoutTouchingTheDay`, `testIntentIsCommittedBeforeDirectDebit`;
- duplicate webhook: `NotificationCest::duplicateRegisteredDoesNotChargeTwice`, `redeliveredUnregisteredDoesNotUndoOptIn`;
- retry classification: `ChargeCodeClassifierTest` (every §E code, transport errors, HTTP errors),
  `BillingServiceTest` (E1326/E1318 retried with the same id, E1308 not retried, E1337, unknown), `GracePolicyTest`;
- re-subscribing on an unpaid day: `ResubscribeTest` (one reopening with the same id, grace kept, 409 refusal);
- opt-out vs charge race: `BillingRaceTest` — a STOP committed between selecting candidates and
  locking, or between recording the intent and charging, and the row lock held during Direct Debit;
- `scripts/smoke.sh`: two runs give one `S1000` at the real mock; E1326 retries reuse one id.

Markers such as `К13` (a test scenario) and `В21` (a design decision) in code comments refer to the
tables in `PLAN.md`, the working plan, written in Russian; each comment also states the reason in English.

Git hooks (`git config core.hooksPath .githooks`) run `scripts/check.sh` before each commit.

## Platform mock

`platform-mock/` mocks the Carrier Platform (contract: appendix of `ASSIGNMENT_SHORT.md`) on
`http://localhost:8081`. It stores every call it receives and has an admin API to inspect them,
choose Direct Debit outcomes and push events to the service.

Platform endpoints check `applicationId`/`password` (env `PLATFORM_APP_ID`/`PLATFORM_PASSWORD`).
Errors use the platform format; two codes are the mock's own, not part of §E:

| HTTP | `statusCode` | When |
|---|---|---|
| 401 | `E1312` | wrong or missing `applicationId`/`password` |
| 400 | `E1300` | missing or invalid field (`statusDetail` names it) |

The examples use the demo credentials from `docker-compose.yml`:

```bash
M=http://localhost:8081
AUTH='"applicationId":"APP_000123","password":"demo-password-change-me"'
```

### Platform API

```bash
# §A opt-in ("1") / opt-out ("0") -> subscriptionStatus REGISTERED / UNREGISTERED
curl -s -X POST $M/subscription/send -H 'Content-Type: application/json' \
  -d "{$AUTH,\"version\":\"1.0\",\"action\":\"1\",\"subscriberId\":\"tel:1000000001\"}"

# §C MT SMS
curl -s -X POST $M/sms/send -H 'Content-Type: application/json' \
  -d "{$AUTH,\"version\":\"1.0\",\"message\":\"Welcome\",\"destinationAddresses\":[\"tel:1000000001\"],\"sourceAddress\":\"tel:77000\",\"encoding\":\"0\"}"

# §D Direct Debit. amount: a string with exactly 2 decimals.
curl -s -X POST $M/caas/direct/debit -H 'Content-Type: application/json' \
  -d "{$AUTH,\"externalTrxId\":\"DP-1-20261208\",\"subscriberId\":\"tel:1000000001\",\"paymentInstrumentName\":\"Mobile Account\",\"amount\":\"5.00\",\"currency\":\"XTS\"}"
# -> S1000 with internalTrxId, referenceId, timeStamp. The same request again -> E1337.
```

Duplicate detection: `E1337` is returned only for an `externalTrxId` that was already charged
(`S1000`). An id whose attempts failed (e.g. `E1326`) can be retried and charged later — the
service retries within a billing day with the same id. A unique key on charged ids keeps this
true for concurrent requests.

### Choosing Direct Debit outcomes

Precedence: queued code > per-subscriber code > global code > env `MOCK_DEBIT_DEFAULT_CODE`
(default `S1000`). Any `S…`/`E…` code is accepted, so unknown codes can be simulated too.

```bash
curl -s $M/admin/charge-config                                    # current configuration
curl -s -X POST $M/admin/charge-config -H 'Content-Type: application/json' \
  -d '{"next":["E1326","E1326"]}'                                 # next 2 debits -> E1326, then normal
curl -s -X POST $M/admin/charge-config -H 'Content-Type: application/json' \
  -d '{"subscriberId":"tel:1000000002","code":"E1308"}'           # per subscriber (code null removes)
curl -s -X POST $M/admin/charge-config -H 'Content-Type: application/json' \
  -d '{"default":"E1318"}'                                        # global (null: back to env default)
curl -s -X POST $M/admin/charge-config -H 'Content-Type: application/json' \
  -d '{"reset":true}'                                             # clear all overrides and the queue
```

Example: with `{"next":["E1326","E1326"]}`, three debits with the same `DP-1-20261209` return
`E1326`, `E1326`, `S1000`; a fourth returns `E1337`.

### Inspecting what the platform received

```bash
curl -s "$M/admin/charges?subscriberId=tel:1000000001"   # or ?externalTrxId=DP-1-20261208; no filter = all
curl -s "$M/admin/sms?destination=tel:1000000001"         # welcome / receipt / goodbye messages
curl -s "$M/admin/subscriptions?subscriberId=tel:1000000001"  # /subscription/send calls
```

### Pushing events to the service

The mock posts to `SERVICE_BASE_URL` + `/platform/notification` (§B) and `/platform/mo` (§C)
and returns the payload plus the service's HTTP status and body for every delivery.

```bash
# The same REGISTERED event delivered twice (same payload, same timeStamp): duplicate webhook demo
curl -s -X POST $M/admin/notify -H 'Content-Type: application/json' \
  -d '{"subscriberId":"tel:1000000001","status":"REGISTERED","times":2}'

# Subscriber texts STOP
curl -s -X POST $M/admin/mo -H 'Content-Type: application/json' \
  -d '{"sourceAddress":"tel:1000000001","message":"STOP"}'
```
