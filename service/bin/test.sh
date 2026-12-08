#!/bin/sh
# Runs the test suite against the dedicated test database.
# Usage: docker compose run --rm service bin/test.sh [codecept run args]
set -eu

export DB_NAME="$DB_TEST_NAME"
php yii migrate --interactive=0
exec vendor/bin/codecept run "$@"
