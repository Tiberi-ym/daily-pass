# Decisions

## Charging at most once per billing day

- **`externalTrxId = DP-{subscriber.id}-{YYYYMMDD}`.** One id per subscriber and billing day,
  deterministic, built from our internal primary key (the subscriber ref may be a masked alias).
  Every retry of the day (E1326, E1318, unknown outcome, restart) reuses it; only a new billing
  day gets a new id. Two independent barriers then stop a second charge: our `billing_day` row
  (`UNIQUE(subscriber_id, billing_date)` and `UNIQUE(external_trx_id)`) and the platform's `E1337`.
- **Two transactions per Direct Debit call, both under `SELECT … FOR UPDATE` of the subscriber row.**
  The first commits the intent (`billing_day IN_PROGRESS` + a `PENDING` attempt) before any HTTP
  call, so a crash mid-call leaves a trace. The second re-checks the status, calls Direct Debit and
  records the outcome while still holding the lock. STOP takes the same lock, so either the STOP
  commits first and the job sees INACTIVE (the attempt becomes `CANCELLED`, no call), or the charge
  completes first, which is legitimate. HTTP timeouts (3 s connect, 10 s total) bound the lock.
- **Runs are serialized with `GET_LOCK`** (scheduler, console, admin endpoint); a second run exits at
  once. So a `PENDING` attempt found under the row lock was left by a dead process: it becomes
  `UNKNOWN` and the day is finished with the same id. If the subscriber opted out meanwhile, the
  platform is not called and the day is `SKIPPED`, the attempt stays `UNKNOWN` for reconciliation.
- **Unknown outcome is not "not charged".** A timeout, network error, 5xx, invalid answer or an
  unknown code leaves the day open; the next run retries it with the same id (never the same run).
  Each run first finishes earlier open days with their own ids.
- **`E1337` on our retry means "already charged, the answer was lost".** This relies on the platform
  answering `E1337` only for an id it charged (the assignment does not say; the mock does this).
  The day becomes `CHARGED`, grace resets, the receipt goes out without a `referenceId`, and the day
  is flagged `needsReconciliation` in the status endpoint (derived from the journal, no extra column).

## Retry and grace policy

| Code | Handling |
|---|---|
| `S1000` | `CHARGED`, receipt SMS with `referenceId`, status ACTIVE, `grace_days = 0` |
| `E1326` | retried within the run with backoff (1 s, 2 s + up to 0.5 s jitter), at most 3 per billing day counted over all runs; then the day is `NOT_CHARGED`, status GRACE, `grace_days + 1`; the 3rd unpaid day in a row → SUSPENDED |
| `E1318` | retried with the same backoff up to 3 times per run, own counter, does not touch grace; exhausted → day stays open for the next run |
| `E1308` | no retry, day `NOT_CHARGED`, SUSPENDED |
| `E1337` | no retry, see above |
| anything else | unknown outcome, see above |

Missed days are not collected later: each billing day is an independent charge. A subscriber is
charged from the first run of the day they opted in, not at opt-in. SUSPENDED is local only (the
platform is not told, no SMS); a new opt-in reactivates INACTIVE and SUSPENDED subscribers.

## Webhook, opt-out, input

- Notifications are deduplicated on `(subscriberId, status, timeStamp)`; an event not newer than the
  subscriber's last status change is ignored. `REGISTERED` activates only a subscriber we have never
  seen: an INACTIVE or SUSPENDED one returns only through our own opt-in, because neither the
  platform's clock nor the non-secret `applicationId` proves a `REGISTERED` is newer than a STOP.
  `PENDING`/`CHARGE` are only recorded. A notification never charges.
- The contract defines only `S1000` replies; invalid callbacks get HTTP 400 `E1300`, a foreign
  `applicationId` HTTP 401 `E1312` (the mock's codes), and change nothing.
- STOP is the exact word, any letter case and surrounding whitespace; `STOP.` is not a STOP: free
  text must not unsubscribe anyone, and an unrecognized MO is harmless. STOP takes effect locally
  even if the platform refuses or does not answer `action:"0"` (logged).
- MSISDN format (`tel:` + 8–15 digits) is enforced only at opt-in, where we receive it. In callbacks
  the subscriber is an opaque alias: only length and character set are checked, nothing is parsed.
- Amounts are DECIMAL(10,2) and strings, never floats; fee, currency and billing time zone come from
  env. Credentials come from env only; platform request bodies are never logged, refs are masked.

## Known gaps

- Opt-in: a timeout of `/subscription/send` is treated as a refusal (502) although the outcome is
  unknown, and the call runs under the subscriber row lock (a platform that sent `REGISTERED`
  synchronously would wait for it).
- Opt-out refused by the platform: we are INACTIVE, the platform may still list the subscriber;
  a repeated STOP does not fix it (nothing is sent for an INACTIVE subscriber). Reconcile from the log.
- A receipt is lost if the process dies after the charge is committed and before the SMS is sent;
  a receipt after `E1337` promises a reference, but reconciliation is manual.
- The E1326 retry window is a few seconds within a run, not spread over the day.
- MO has no id or timestamp: a redelivered STOP is recognised only by the subscriber's state.
- Platform values longer than 64 characters (`referenceId`, …) are stored truncated, with a warning.
- `POST /admin/billing/run` has no authentication (it only refuses future dates).
- Not covered by tests: the in-lock "day already closed" re-check (unreachable while runs are
  serialized; defence in depth) and the real curl timeouts. Service tests use a fake platform
  client; the contract with the mock is checked by `scripts/smoke.sh` only.

**Out of scope:** authentication/SSO, multi-currency, USSD, delivery reports, Query Balance,
production infrastructure, a UI.
