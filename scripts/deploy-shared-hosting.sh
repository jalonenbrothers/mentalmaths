#!/usr/bin/env bash
# Deploy a PRIVATE repository checkout into a PHP hosting account.
# Usage: ./scripts/deploy-shared-hosting.sh /home/ACCOUNT/apps/mental-maths /home/ACCOUNT/public_html
# The app root MUST NOT be inside the web root. No deletions are performed.
set -euo pipefail
APP_ROOT="${1:?First argument: absolute private app source destination}"
WEB_ROOT="${2:?Second argument: absolute public web destination}"
case "${APP_ROOT}" in /*) ;; *) echo 'APP_ROOT must be absolute' >&2; exit 2;; esac
case "${WEB_ROOT}" in /*) ;; *) echo 'WEB_ROOT must be absolute' >&2; exit 2;; esac
if [[ "${APP_ROOT%/}" == "${WEB_ROOT%/}" || "${APP_ROOT%/}/" == "${WEB_ROOT%/}/"* || "${WEB_ROOT%/}/" == "${APP_ROOT%/}/"* ]]; then
  echo 'Public root and private app root must not contain one another.' >&2; exit 2
fi
command -v rsync >/dev/null || { echo 'rsync is required' >&2; exit 2; }
mkdir -p "$APP_ROOT/src" "$WEB_ROOT"
rsync -av src/ "$APP_ROOT/src/"
rsync -av public/ "$WEB_ROOT/"
# SetEnv is Apache-specific; needs AllowOverride FileInfo and mod_env enabled.
# A missing SetEnv causes health.php to respond 503 rather than exposing src.
# Remove the prior generated path on redeploy, to keep this script repeatable.
if [[ -f "$WEB_ROOT/.htaccess" ]]; then
  sed -i '/^# Local generated deployment setting$/d; /^SetEnv MM_APP_ROOT /d' "$WEB_ROOT/.htaccess"
fi
cat >> "$WEB_ROOT/.htaccess" <<ENV

# Local generated deployment setting
SetEnv MM_APP_ROOT ${APP_ROOT%/}
ENV
cat <<TXT
Source: $APP_ROOT/src
Public: $WEB_ROOT
NEXT: create $APP_ROOT/config.local.php using config.local.example.php
NEXT: import database/init/001_schema.sql into your production MariaDB/MySQL
NEXT: enable HTTPS and verify /health.php is {"status":"ok"}
NEXT: verify /src/bootstrap.php and /config.local.php are NOT accessible publicly
WARNING: this script is for a dedicated demo webroot and doesn't delete stale files.
TXT
