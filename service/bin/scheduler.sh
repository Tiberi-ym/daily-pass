#!/bin/sh
# Runs the daily billing job in a loop. Charging is idempotent per billing day, so a run more
# often than daily only picks up new subscribers and finishes days left open (unknown outcome).
set -eu

: "${BILLING_SCHEDULER_ENABLED:?}" "${BILLING_INTERVAL_SECONDS:?}"
case "$BILLING_INTERVAL_SECONDS" in
    '' | 0* | *[!0-9]*)
        echo "BILLING_INTERVAL_SECONDS must be a whole number of at least 1" >&2
        exit 1
        ;;
esac

if [ "$BILLING_SCHEDULER_ENABLED" != "1" ]; then
    echo "billing scheduler disabled (BILLING_SCHEDULER_ENABLED=$BILLING_SCHEDULER_ENABLED)"
    exec sleep infinity
fi

while true; do
    php yii billing/run || echo "billing run failed" >&2
    sleep "$BILLING_INTERVAL_SECONDS"
done
