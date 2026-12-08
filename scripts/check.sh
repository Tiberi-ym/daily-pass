#!/usr/bin/env bash
# Repository hygiene checks. Run manually or via .githooks/pre-commit.
# Exits non-zero and lists every problem found.
set -euo pipefail
cd "$(git rev-parse --show-toplevel)"

fail=0
problem() { echo "check: $*" >&2; fail=1; }

# Tracked files plus new files that are not ignored.
mapfile -t files < <(git ls-files --cached --others --exclude-standard)

# Matches a password or applicationId assigned a string literal, e.g. 'password' => 'abc'.
secret_re="(password|applicationId)['\"]?[[:space:]]*(=>|=|:)[[:space:]]*['\"][^'\"]+['\"]"

for f in "${files[@]}"; do
    [ -f "$f" ] || continue  # deleted in the working tree

    case "$f" in
        vendor/* | */vendor/*) problem "vendor directory must not be committed: $f" ;;
        .env | */.env) problem "env file must not be committed: $f" ;;
    esac

    # Containers run on Linux: a CRLF entrypoint breaks `docker compose up` on a clean machine.
    case "$f" in
        *.sh | *Dockerfile* | .githooks/*)
            # Count CR bytes with tr: grep on Git for Windows strips CR in text mode.
            if [ -n "$(tr -dc '\r' < "$f")" ]; then
                problem "CRLF line endings: $f"
            fi
            if [ "$(git check-attr eol -- "$f" | awk '{print $NF}')" != "lf" ]; then
                problem "missing 'eol=lf' in .gitattributes for: $f"
            fi
            ;;
    esac

    # Credentials come from env only. Tests may use fake literals.
    case "$f" in
        *.php)
            case "$f" in */tests/* | tests/*) continue ;; esac
            if grep -nEi "$secret_re" "$f" >/dev/null; then
                grep -nEi "$secret_re" "$f" | sed "s|^|check: credential literal in $f:|" >&2
                fail=1
            fi
            ;;
    esac
done

if [ "$fail" -ne 0 ]; then
    echo "check: FAILED" >&2
    exit 1
fi

# Full mode: lint PHP and run the test suite in the images that ship.
# Checks the working tree, rebuilt into the images. CHECK_FAST=1 skips this part.
if [ "${CHECK_FAST:-0}" != "1" ]; then
    export MSYS_NO_PATHCONV=1  # Git Bash: keep container paths as they are
    docker info >/dev/null 2>&1 || { echo "check: Docker is not running (CHECK_FAST=1 skips Docker checks)" >&2; exit 1; }

    docker compose build --quiet service platform-mock

    lint='set -o pipefail; find . -path ./vendor -prune -o -name "*.php" -print0 | xargs -0 -n1 php -l | { grep -v "^No syntax errors detected" || true; }'
    for app in service platform-mock; do
        docker compose run --rm --no-deps -T --entrypoint bash "$app" -c "$lint" \
            || problem "PHP syntax errors in $app"
    done

    docker compose run --rm -T service bin/test.sh || problem "service test suite failed"

    # End to end against the real mock; the scheduler is off so that only the smoke test bills.
    if BILLING_SCHEDULER_ENABLED=0 docker compose up -d --wait >/dev/null 2>&1; then
        bash scripts/smoke.sh || problem "smoke test failed"
    else
        problem "stack did not come up for the smoke test"
    fi

    if [ "$fail" -ne 0 ]; then
        echo "check: FAILED" >&2
        exit 1
    fi
fi
echo "check: OK"
