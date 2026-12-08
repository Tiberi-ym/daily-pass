#!/bin/sh
set -eu

# Before serving traffic, bring the schema up to date. Any other command
# (tests, console) runs as given.
if [ "${1:-}" = "apache2-foreground" ]; then
    php yii migrate --interactive=0
fi

exec "$@"
