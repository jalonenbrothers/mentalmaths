#!/usr/bin/env bash
# Apply versioned migrations inside the dev container (dev DB).
set -euo pipefail
cd "$(dirname "$0")/.."
docker compose exec -T web php bin/migrate.php
