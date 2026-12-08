#!/usr/bin/env bash
# End-to-end smoke test against the running stack and the real platform-mock: two billing runs
# charge once, and E1326 retries reuse one externalTrxId. Needs a stack started with the
# scheduler off, so that only this script starts billing runs:
#   BILLING_SCHEDULER_ENABLED=0 docker compose up -d --wait && bash scripts/smoke.sh
set -euo pipefail

S="http://localhost:${SERVICE_PORT:-8080}"
M="http://localhost:${PLATFORM_MOCK_PORT:-8081}"

fail() { echo "smoke: FAILED: $*" >&2; exit 1; }
post() { curl -sS -f -X POST "$1" -H 'Content-Type: application/json' -d "$2"; }
# Values of a string field in compact JSON, one per line (no jq on a clean machine).
field() { grep -o "\"$1\":\"[^\"]*\"" | cut -d'"' -f4 || true; }

# A subscriber nobody has used before, so earlier data on this stack does not interfere.
opt_in() {
    local ref="tel:9$(date +%s)$1"
    post "$S/subscriptions" "{\"msisdn\":\"$ref\"}" >/dev/null || fail "opt-in of $ref"
    echo "$ref"
}
billing_run() { post "$S/admin/billing/run" '{}' >/dev/null || fail "POST /admin/billing/run"; }
# Today's externalTrxId: the first one in the status, before the charge history.
today_trx() {
    local trx
    trx=$(curl -sS -f "$S/subscriptions/${1/:/%3A}" | field externalTrxId | head -n 1)
    [[ $trx =~ ^DP-[0-9]+-[0-9]{8}$ ]] || fail "$1: no billing day today (externalTrxId '$trx')"
    echo "$trx"
}
mock_charges() { curl -sS -f "$M/admin/charges?subscriberId=$1" || fail "GET /admin/charges"; }

# 1. Charge once: two runs on the same day, one successful debit at the platform.
a=$(opt_in 01)
billing_run
billing_run
trx=$(today_trx "$a")
charges=$(mock_charges "$a")
codes=$(field status_code <<<"$charges" | paste -sd' ' -)
ids=$(field external_trx_id <<<"$charges" | sort -u)
[ "$codes" = "S1000" ] || fail "$a: two runs must give one S1000 debit, the mock got: '$codes'"
[ "$ids" = "$trx" ] || fail "$a: debit id '$ids', expected '$trx'"

# 2. E1326: retried within the run with the same id, never a new one.
b=$(opt_in 02)
post "$M/admin/charge-config" "{\"subscriberId\":\"$b\",\"code\":\"E1326\"}" >/dev/null || fail "mock charge-config"
billing_run
post "$M/admin/charge-config" "{\"subscriberId\":\"$b\",\"code\":null}" >/dev/null || fail "mock charge-config reset"
trx=$(today_trx "$b")
charges=$(mock_charges "$b")
codes=$(field status_code <<<"$charges" | sort -u)
ids=$(field external_trx_id <<<"$charges" | sort -u)
attempts=$(field status_code <<<"$charges" | wc -l)
[ "$attempts" -ge 2 ] || fail "$b: E1326 must be retried, the mock got $attempts debit(s)"
[ "$codes" = "E1326" ] || fail "$b: expected only E1326 debits, got: $codes"
[ "$ids" = "$trx" ] || fail "$b: retries must reuse '$trx', the mock got: $(echo $ids)"

echo "smoke: OK (two runs, one debit; $attempts E1326 attempts with one id)"
