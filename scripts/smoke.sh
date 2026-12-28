#!/usr/bin/env bash
# NON-DESTRUCTIVE smoke check for a running Apache deployment
# (dev container or staging). Never touches any database content.
#
#   bash scripts/smoke.sh http://localhost:8088        # dev Apache
#   bash scripts/smoke.sh https://staging.example.com   # staging
#
# This is the Apache/mod_php-specific regression the PHPUnit suite
# cannot provide: php -S handles 419 fine, mod_php did not (see README,
# "Notes from integration testing"). Exits nonzero on any failure.
#
# Known, accepted side effect: the 'state' and invalid-skill probes open
# sessions and may create disposable guest_profiles rows (anonymous,
# no personal data). On staging, treat those rows as harmless smoke
# artifacts — or prune them with the retention job when it exists.
set -euo pipefail

BASE="${1:?Usage: bash scripts/smoke.sh <base-url>}"
BASE="${BASE%/}"
UA="MentalMathsSmoke/1.0"
fails=0

check() {
  local name="$1" expected="$2" url="$3"; shift 3
  local code
  code=$(curl -s -o /dev/null -w '%{http_code}' -A "$UA" -m 15 "$@" "$url")
  if [ "$code" = "$expected" ]; then
    echo "PASS: $name -> $code"
  else
    echo "FAIL: $name -> $code (expected $expected)"
    fails=$((fails + 1))
  fi
}

# Reachability and hardening
check "home"          200 "$BASE/"
check "health"        200 "$BASE/health.php"
check "assets"        200 "$BASE/assets/css/app.css"
check "src blocked"   403 "$BASE/src/bootstrap.php"
check "env blocked"  403 "$BASE/.env"
check "git blocked"   403 "$BASE/.git/config"
check "sql blocked"   403 "$BASE/database/migrations/001_init.sql"
check "migrate blocked" 403 "$BASE/bin/migrate.php"

# API surface (no session established — safe, unauthenticated probes)
check "state (GET)"  200 "$BASE/api.php?action=state"
check "answer via GET (405)" 405 "$BASE/api.php?action=answer"

# CSRF regression over mod_php: unauthenticated POST must be 419, never 500
csrf_code=$(curl -s -o /dev/null -w '%{http_code}' -A "$UA" -m 15 -X POST \
  -H 'Content-Type: application/json' \
  -d '{"skill":"addition","difficulty":"starter"}' "$BASE/api.php?action=start")
if [ "$csrf_code" = "419" ]; then
  echo "PASS: CSRF POST without token -> 419"
else
  echo "FAIL: CSRF POST without token -> $csrf_code (expected 419, never 500)"
  fails=$((fails + 1))
fi

# Validation: invalid skill must be 422 (session bootstrap first)
jar=$(mktemp)
trap 'rm -f "$jar"' EXIT
curl -s -c "$jar" -A "$UA" "$BASE/" -o /dev/null
token=$(curl -s -b "$jar" -c "$jar" -A "$UA" "$BASE/" | grep -oE 'name="csrf-token" content="[a-f0-9]+"' | cut -d'"' -f4)
if [ -n "$token" ]; then
  check "invalid skill (422)" 422 "$BASE/api.php?action=start" \
    -b "$jar" -X POST -H 'Content-Type: application/json' -H "X-CSRF-Token: $token" \
    -d '{"skill":"logarithms","difficulty":"starter"}'
else
  echo "FAIL: could not obtain a CSRF token from the page"
  fails=$((fails + 1))
fi

if [ "$fails" -gt 0 ]; then
  echo "$fails smoke check(s) FAILED"
  exit 1
fi
echo "All smoke checks passed."
