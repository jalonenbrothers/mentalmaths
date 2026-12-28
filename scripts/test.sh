#!/usr/bin/env bash
# ONE command, all three suites (run inside the dev container):
#   1. PHP lint
#   2. Native unit tests  (tests/run.php — the original 8)
#   3. PHPUnit integration suite (isolated MariaDB test database + HTTP
#      API tests against a throwaway server bound to that test database)
set -euo pipefail
cd "$(dirname "$0")/.."

docker compose exec -T web sh -ec '
  find src public tests bin -name "*.php" -print0 | xargs -0 -n1 php -l >/dev/null
  php tests/run.php
  vendor/bin/phpunit
'
