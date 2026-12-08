#!/usr/bin/env bash
# Claude Code Stop hook: fast hygiene checks before Claude ends a turn.
# Exit 2 blocks the stop and hands stderr to Claude to fix. If Claude is already
# continuing because of this hook, report without blocking to avoid a loop.
input=$(cat)

if CHECK_FAST=1 bash "$(dirname "$0")/check.sh" >/dev/null; then
    exit 0
fi

if printf '%s' "$input" | grep -Eq '"stop_hook_active"[[:space:]]*:[[:space:]]*true'; then
    exit 1
fi
exit 2
