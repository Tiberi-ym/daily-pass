# Decisions

## Charging at most once per billing day

- **`externalTrxId = DP-{subscriber.id}-{YYYYMMDD}`**: one deterministic id per subscriber and
  billing day (`BILLING_TZ`). Every retry that day (E1326, E1318, timeout, restart) reuses it, so a
  second charge is stopped twice: by our `UNIQUE(subscriber_id, billing_date)` row and by the
  platform's `E1337`.
- **Intent first, then charge under a lock.** One transaction commits `billing_day IN_PROGRESS` and
  a `PENDING` attempt before any HTTP call. A second one locks the subscriber row
  (`SELECT … FOR UPDATE`), re-checks the status, calls Direct Debit and records the result before
  releasing it. STOP takes the same lock: either it commits first and the charge is cancelled, or
  the day's charge completes first. Runs are serialized with `GET_LOCK`.
- **Unknown outcome is not "not charged".** Timeouts, 5xx and unknown codes leave the day open; the
  next run retries with the same id. `E1337` on that retry means the answer was lost: the day is
  `CHARGED` and flagged for reconciliation.

## Retries and grace

`E1326`: up to 3 attempts per day with backoff, then GRACE; the 3rd unpaid day in a row →
SUSPENDED; any success → ACTIVE. Missed days are not collected later. `E1318`: backoff, own
counter, no effect on grace. `E1308`: no retry, SUSPENDED.

**Re-subscribing does not buy free days.** A new opt-in keeps `grace_days` (only a success resets
them). If today was closed unpaid (`E1326` or STOP), the opt-in reopens the same `billing_day` row
with the same id, once per day, with a fresh `E1326` limit; a day counts towards grace once. A new
row or id for the day could charge twice after a lost answer. `E1308`, or a second reopening →
409 with a reason, nothing changes. Opt-in never charges: the scheduler runs every 60 s. A
deliberate trade-off: a day left open (unknown outcome, `E1318`) is retried every minute, up to
~1440 calls a day, always with the same id, so the platform's `E1337` keeps it to one charge.

## Callbacks

Notifications are deduplicated on `(subscriberId, status, timeStamp)` and never charge.
`REGISTERED` activates only a subscriber we have never seen: after a STOP only our own opt-in
reactivates, since neither the platform's clock nor the non-secret `applicationId` proves the event
is newer. STOP must be the exact word (any case and whitespace); STOP from an unknown subscriber
creates an INACTIVE row. Subscriber ids in callbacks are opaque aliases; MSISDN format is checked
only at opt-in. Credentials and the fee come from env; amounts are DECIMAL, never float. Logs name
subscribers by internal id, mask ids in platform calls and keep only the codes of database errors,
whose text would carry SQL values.

## Known gaps

- An opt-in timeout is answered as a refusal (502) though the outcome is unknown.
- If the platform refuses `action:"0"`, we are INACTIVE but the platform may still list the
  subscriber; only the log shows it.
- A receipt is lost if the process dies between the committed charge and the SMS.
- With the platform hanging, a STOP is answered in up to ~30 s: it waits for a charge in flight
  (the row lock, bounded by the 10 s timeout), then the opt-out call and the goodbye SMS each run
  into their own timeout. The STOP takes effect; a redelivered one changes nothing.
- E1326 retries span seconds within a run, not the whole day.
- A run is one sequential process that loads every candidate id into memory; at scale it would
  page through ids and run one worker per shard of subscribers. Each subscriber keeps its own two
  transactions on purpose: batching them would hold many locks at once and roll back intents
  already sent.
- `POST /admin/billing/run` is unauthenticated (demo only).
- Tests use a fake platform client; the real mock is exercised by `scripts/smoke.sh`.

**Out of scope** (named, not built): real authentication/SSO (callbacks are checked only by the
non-secret `applicationId`; admin endpoints are open), multi-currency (one `CURRENCY` from env),
USSD, DLR handling (only the platform's acceptance of an SMS is stored), Query Balance (an unknown
outcome is flagged for reconciliation instead), production infrastructure (one-command demo
stack), pixel-perfect UI (JSON API only).
