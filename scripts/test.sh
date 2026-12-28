#!/usr/bin/env bash
# ONE command, all three suites (run inside the dev container):
#   1. PHP lint
#   2. Native unit tests  (tests/run.php — the original 8)
#   3. PHPUnit integration suite (isolated MariaDB test database + HTTP
#      API tests against a throwaway server bound to that test database)
#
# The destructive test-database reset is explicitly armed here
# (MM_ALLOW_TEST_DB_RESET + APP_ENV=testing + dedicated admin account);
# the bootstrap refuses to run without these.
set -euo pipefail
cd "$(dirname "$0")/.."

# Root credentials come from the git-ignored .env (never from the shell).
DB_ROOT_PASSWORD="$(grep -E '^DB_ROOT_PASSWORD=' .env | cut -d= -f2- || true)"
[ -n "$DB_ROOT_PASSWORD" ] || { echo "Set DB_ROOT_PASSWORD in .env first."; exit 1; }

docker compose exec -T -e MM_ALLOW_TEST_DB_RESET=1 -e APP_ENV=testing \
  -e MM_TEST_ADMIN_USER=root -e MM_TEST_ADMIN_PASSWORD="$DB_ROOT_PASSWORD" \
  -e DB_TEST_NAME=mental_maths_test \
  web sh -ec '
  # Dev-only Composer bootstrap: the deliberately renamed manifest avoids
  # the automatic Hostinger Composer install on Git deployment.
  if [ ! -x vendor/bin/phpunit ]; then
    COMPOSER=composer.dev.json composer install --no-interaction --no-progress
  fi
  find src public tests bin -name "*.php" -print0 | xargs -0 -n1 php -l >/dev/null
  php tests/run.php
  vendor/bin/phpunit
'
