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
echo "check: OK"
