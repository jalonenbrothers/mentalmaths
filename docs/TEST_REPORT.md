# Test report — Starter build

Date: 19 November 2026

| Check | Result | Notes |
| --- | --- | --- |
| PHP syntax validation | PASS | All `src/`, `public/`, `tests/` PHP files passed PHP 8.4 `php -l`. |
| PHP unit tests | PASS | 8/8 tests green. Includes 6000 generated maths questions across 15 mode/level combinations, plus lifecycle/error cases. |
| JavaScript parse | PASS | `node --check public/assets/js/app.js`. |
| Deployment shell script parse | PASS | `bash -n scripts/deploy-shared-hosting.sh`. |
| Compose YAML parse | PASS | 3 services found: web, db, phpmyadmin. Not equivalent to a Docker build. |
| HTTP GET home page | PASS | `php -S` local standalone server returned HTTP 200 with HTML and security headers. |
| HTTP POST without CSRF | PASS | API returned HTTP 419 and generic expiration message before accessing database. |
| Database health | NOT EXECUTED | No MariaDB/PDO MySQL driver is running in the build environment; `/health.php` returned 503 as expected under those conditions. |
| Browser interaction with DB | NOT EXECUTED | Needs `docker compose up` on WSL2/Docker Desktop. |
| Child privacy / accessibility audit | NOT EXECUTED | Requires manual and production-specific review. |

**Important:** Do not treat these as complete production tests. Complete `docs/MANUAL_TEST_CHECKLIST.md` locally, then add the integration suite planned in Milestone 2 before public launch.
