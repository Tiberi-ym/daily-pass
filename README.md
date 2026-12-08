# mobile-subscribe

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
