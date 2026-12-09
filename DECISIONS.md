# Decisions

## Charging at most once per billing day

- **`externalTrxId = DP-{subscriber.id}-{YYYYMMDD}`**, one per subscriber and billing day
  (`BILLING_TZ`). Every retry that day reuses it, so a second charge is blocked twice: by our
  `UNIQUE(subscriber_id, billing_date)` row and by the platform's `E1337`.
- **Intent first, then charge under a lock.** One transaction commits `billing_day IN_PROGRESS` and a
  `PENDING` attempt before any HTTP call. A second locks the subscriber row (`FOR UPDATE`),
  re-checks the status, calls Direct Debit and records the result. STOP takes the same lock, so
  either it wins and the charge is cancelled, or the day's charge completes first. Runs are
  serialized with `GET_LOCK`.
- **Unknown outcome is not "not charged".** Timeouts, 5xx and unknown codes leave the day open for
  a retry with the same id; `E1337` then means the answer was lost: `CHARGED`, flagged for
  reconciliation.

## Retries and grace

`E1326`: 3 attempts with backoff, then GRACE; the 3rd unpaid day in a row suspends; a success
resets. Missed days are not collected. `E1318`: backoff, no effect on grace. `E1308`: suspend, no
retry.

A new opt-in keeps `grace_days`. If today was closed unpaid (`E1326` or STOP), it reopens the same
day row and id once, with a fresh `E1326` limit; a new id could charge twice after a lost answer.
`E1308` or a second reopening → 409. Opt-in never charges: the scheduler runs every 60 s, so an
open day is retried each minute, always with the same id.

## Callbacks and data

Notifications are deduplicated on `(subscriberId, status, timeStamp)` and never charge. `REGISTERED`
activates only an unknown subscriber: the non-secret `applicationId` cannot prove it is newer than a
STOP. Callback ids are opaque aliases; MSISDN format is checked only at opt-in. Secrets and the fee
come from env; amounts are DECIMAL. Logs carry internal ids, masked refs and only the codes of
database errors.

## Known gaps

- An opt-in timeout answers 502 though the outcome is unknown; a refused opt-out is only logged.
- A receipt is lost if the process dies between the committed charge and the SMS.
- With the platform hanging, a STOP takes up to ~30 s (lock wait, opt-out and SMS timeouts).
- E1326 retries span seconds, not the day; a run is one sequential process.
- `POST /admin/billing/run` is open. Tests use a fake client; `scripts/smoke.sh` uses the mock.

**Out of scope:** real authentication/SSO, multi-currency (one `CURRENCY`), USSD, DLR handling,
Query Balance (an unknown outcome is flagged instead), production infrastructure, pixel-perfect UI.
