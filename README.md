# Mental Maths Lab — testable LAMP starter

A light, web-first mental maths application for ages roughly 9+, using **PHP 8.4, Apache, MariaDB, plain JavaScript and CSS**. No JavaScript frameworks or runtime Composer dependencies. The first milestone is intentionally small and fully usable.

## Included in this starter

- Ten-question rounds in addition, subtraction, multiplication, division or mixed mode.
- Starter, Steady and Stretch difficulties; subtraction stays non-negative, division has whole-number answers.
- Optional hints, calm feedback and worked explanations.
- No registration, social features, advertising, timed pressure, or public scores.
- Anonymous browser-specific practice history stored in MariaDB. The browser cookie contains a random token; the database stores its SHA-256 hash.
- Server-side problem/answer validation, prepared SQL, CSRF protection, basic security headers.
- Plain CSS responsive UI and JavaScript Fetch, with zero bundling.
- Test runner without Composer, CI unit + MariaDB integration + Apache smoke tests, dev-only Docker/Apache/MariaDB + phpMyAdmin.

**Not included yet:** adaptive confidence levels, XP, personalised lessons, multi-device syncing, parent/teacher accounts, PWA offline mode, push notifications, admin panel, multiplayer, real-time API tests. See `docs/DEVELOPMENT_PLAN.md` for phased implementation and acceptance criteria.

## Quickstart (canonical, fresh clone)

```bash
cp .env.example .env         # set DB_PASSWORD + DB_ROOT_PASSWORD
bash scripts/dev-setup.sh    # generates the UNTRACKED Docker dev env
docker compose up -d --build
bash scripts/migrate.sh      # versioned migrations (ledger-based)
bash scripts/test.sh         # ONE command: lint + native unit + integration
```

- **App:** http://localhost:8088 · **phpMyAdmin:** http://localhost:8089 (server `db`, credentials from `.env`) · **Health:** http://localhost:8088/health.php
- If ports are occupied, change `WEB_PORT` and `PMA_PORT` in `.env`. Host bindings are loopback-only; MariaDB is not published as a host port.
- The Docker environment is **deliberately not tracked in git** (shared-hosting deploy does not use it); `scripts/dev-setup.sh` is its canonical generator and regenerates it idempotently on any fresh clone.
- `scripts/test.sh` installs the dev-only Composer dependencies (PHPUnit) inside the container when missing — no host Composer is required.
- The dev Apache document root is the **repository root on purpose**: it simulates the shared-hosting layout so the root `.htaccess` does all routing and hardening work in development exactly as in production.

## Try these tests yourself

1. Start a **Starter / Addition** round. Confirm the equation, input, keyboard Enter and progress bar work.
2. Get one answer wrong. Confirm the correction and explanation; click Next.
3. Use Need a hint on the next question, then answer correctly.
4. Refresh the browser mid-round. The current question should return.
5. Complete all ten questions. Confirm the score and the round count in the progress cards.
6. Start a division round and verify there are no fractional answers.
7. Open the browser in an incognito window. It should have its **own** progress.
8. In phpMyAdmin, inspect `guest_profiles`, `practice_sessions`, `attempts` (never paste session/guest cookie values into reports).
9. Run unit tests from Docker (`docker compose exec web php tests/run.php`) and see eight tests pass.
10. Verify that `http://localhost:8088/../src/bootstrap.php` does not expose source files; the docroot is `public/`.

## Commands

```bash
docker compose ps
docker compose logs -f web
docker compose logs -f db
docker compose exec web php tests/run.php
docker compose exec web php -l src/Service/PracticeService.php
docker compose down           # Stops containers; preserves DB volume
docker compose down -v        # DANGER: deletes local DB data
```

## Structure

```text
public/                 # Only web-exposed files (index.php, api.php, health.php, CSS, JS)
src/                    # PSR-4-style PHP OOP code and bootstrap
  Math/                 # Pure maths problem domain and generation
  Service/              # Practice lifecycle and score orchestration
  Contracts/            # Repository abstraction for testing
  Infrastructure/       # PDO, database storage, anonymous guest identity
  Http/                 # Session and CSRF support
database/migrations/     # Versioned SQL migrations (ledger via bin/migrate.php)
docker/                  # Apache and PHP config (GENERATED, untracked — see scripts/dev-setup.sh)
tests/run.php            # Zero-dependency PHP tests
tests/integration/       # PHPUnit MariaDB + HTTP integration suite
scripts/                 # Check and shared-hosting deployment helper
docs/                    # Detailed feature roadmap and acceptance tests
```

## Configuration

Docker uses `.env` (ignored by Git). In a non-Docker LAMP host, either set `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` etc. in the Apache/PHP environment or create `config.local.php` **in the private project root**, modelled on `config.local.example.php` (which contains no real password). In HTTPS production, set `APP_COOKIE_SECURE=1`; serve the app only over HTTPS. If using an Apache reverse proxy, do not depend on untrusted forwarding headers for secure-cookie detection.

## Shared hosting deployment (chosen arrangement)

The **chosen and supported** shared-hosting arrangement (matching the
other MVP apps in this family) is: **deploy the whole repository into
the document root** (`public_html`) by git push/post-receive, with the
root `.htaccess` doing all routing and hardening:

- **Root `.htaccess`** (requires `AllowOverride All`):
  - denies every sensitive path outright with 403: `src/`, `tests/`,
    `bin/`, `database/`, `docs/`, `scripts/`, `docker/`, `.git/`,
    `.github/`, `.env*`, `config.local.php`, compose/Docker files;
  - rewrites everything else into `public/` (the only web-servable code);
  - a `FilesMatch` backstop denies dotfiles and
    `.env/.sql/.log/.ini/.conf/.sh/.md` files even if mod_rewrite is off.
- Verified by `scripts/smoke.sh` (hardening probes) and the CI
  `apache-smoke` job — including the mod_php-specific CSRF-419
  regression.
- **Configuration**: create `config.local.php` in the repo root (never in
  `public/`, never committed) from `config.local.example.php`.
- **Schema**: run `php bin/migrate.php` from the host CLI after the
  first deploy. If the schema predates the migration ledger, back up,
  compare the schema, then use
  `MM_ALLOW_BASELINE_RECORD=1 php bin/migrate.php --record-baseline=001_init.sql`.
  `CREATE TABLE IF NOT EXISTS` is not a structural equivalence check.
- **Alternative for stricter hosts**: keep the checkout in a private
  folder and publish only `public/` via `scripts/deploy-shared-hosting.sh`
  (private source, rsync'd public files). Both arrangements are
  supported; pick one per host and keep it consistent.

### Readiness gates before publishing

- [ ] Only `public/` is effectively web-servable; the smoke script's
      hardening probes all return 403.
- [ ] HTTPS works; app and session cookies have Secure, HttpOnly and
      SameSite attributes (`APP_COOKIE_SECURE=1`).
- [ ] Secrets are not in Git history; production DB uses a
      least-privileged app user; bin/ is CLI-only.
- [ ] Migrations applied and verified (`php bin/migrate.php --status` on
      the host CLI); `/health.php` returns `{"status":"ok"}`.
- [ ] `scripts/smoke.sh https://<host>` passes.
- [ ] Backup and recovery procedure verified; privacy notice, retention
      and child-privacy review completed before public exposure.
- [ ] Rate limiting and abuse safeguards implemented for public exposure
      (M2.3 backlog).

## MVP limits and known considerations

Since M2.2 the active question lives in the **database**: the PHP session carries only CSRF/security state, so closing the tab, losing the session or reloading resumes the exact in-progress round as long as the 90-day anonymous guest cookie remains. Clearing cookies, switching browser/device or private browsing creates a separate identity; there is no account or cross-device recovery yet. Starting a new round explicitly abandons an unfinished one (with a confirmation in the UI); navigating home never does. Offline mode is not included. Automated coverage: native unit tests plus a MariaDB + HTTP integration suite (M2.1) and an Apache/mod_php smoke job in CI; in-browser accessibility verification is still pending. The current guest cookie expiry does not itself delete database records; add retention/purge before deployment.

The first build deliberately avoids scoring pressure and competition. Accuracy is displayed for finished sessions only. This version is a local-development MVP, **not a child-privacy-compliant public production service by itself**.
---

## Canonical development setup

    git clone <this repo> && cd mentalmaths
    cp .env.example .env         # set DB_PASSWORD + DB_ROOT_PASSWORD
    bash scripts/dev-setup.sh    # generates the UNTRACKED Docker dev env
    docker compose up -d --build
    bash scripts/migrate.sh      # versioned migrations (ledger-based)
    bash scripts/test.sh         # ONE command: lint + native unit + integration

- `scripts/dev-setup.sh` recreates the local-only Docker environment
  (`Dockerfile`, `compose.yaml`, `docker/`). These files are deliberately
  **not tracked in git**: shared-hosting deployment does not use Docker,
  and a fresh clone gets them back with one script.
- `docker/site.conf` points the dev document root at the **repository
  root** on purpose — it simulates the shared-hosting layout (repo in
  `public_html`), so the root `.htaccess` does all routing and hardening
  work in development exactly as in production.
- `scripts/test.sh` runs all three suites inside the container:
  1. PHP lint over `src/ public/ tests/ bin/`
  2. the native unit runner (`php tests/run.php` — the original 8 tests)
  3. the PHPUnit integration suite against an **isolated test database**
     (`mental_maths_test`, dropped and recreated per run) plus HTTP API
     tests through a throwaway `php -S` bound to that test database.
- Dev URLs: app `http://localhost:8088`, phpMyAdmin `http://localhost:8089`.
- Dev-only Composer manifests live at `composer.dev.json` and
  `composer.dev.lock`. Run `COMPOSER=composer.dev.json composer install`
  inside the PHP 8.4 development environment to install PHPUnit; CI and
  `scripts/test.sh` already do this. There is deliberately **no root
  `composer.json`**: the running application uses `src/bootstrap.php`
  autoloading and has zero runtime Composer dependencies. This prevents
  Hostinger's Git deployment from attempting an unnecessary dev install.

### Versioned migrations

- Schema lives in `database/migrations/NNN_name.sql`, applied in sorted
  order by `bin/migrate.php` (CLI only) and recorded in the
  `schema_migrations` ledger (name + SHA-256 checksum).
- The runner **fails closed** if an applied migration file was edited or
  removed, and never re-applies a recorded migration.
- MySQL DDL auto-commits, so a migration file is NOT wrapped in one
  transaction: every statement must succeed before the ledger row is
  written. A failed migration leaves no ledger entry and must be
  resolved by the operator.
- Do not run migrations from the web; do not edit an applied file — add
  a new one.

### What the integration suite covers

Database level (`DurableRoundIntegrationTest`, `ConcurrencyIntegrationTest`,
`MigrationUpgradeTest`): full durable lifecycle; exactly-once answers with
duplicate/conflict/stale outcomes; idempotent `next`; **wrong-first-answer
persistence (regression for the MYSQL_ATTR_FOUND_ROWS fix)**; the
`(session_id, question_no)` unique constraint at SQL level; session-row
and guest-row `FOR UPDATE` locking, including a genuinely overlapping
two-connection answer race; guest isolation; **tested upgrade from the
M2.1 schema** (completed history preserved, legacy active rounds
explicitly abandoned, no fabricated questions).

HTTP level (`HttpApiTest`): the same lifecycle over HTTP; **CSRF failure
returns 419, never 500 (regression for the status-line fix)**; invalid
JSON body → 400; wrong method → 405; unsupported skill → 422; **missing
question identity → 422**; identical answer retry → **200 with the
original feedback**; changed answer → **409**; duplicate `next` → the
same persisted question (200); `next` before answering → 409; **PHP
session loss with the guest cookie retained → exact resume of position,
feedback and question identity, continued with a fresh CSRF token**; two
tabs sharing a guest (different sessions) → one round, no double score,
stale tab → 409; completed results recoverable until a new round;
cross-browser isolation; **no correct-answer leakage before submission**.

### M2.2 durable rounds — behaviour notes

- The database is authoritative for the current question, answer and
  progress; the PHP session carries CSRF/security only.
- `answer`/`next` REQUIRE `question_id` (the opaque identity returned in
  every question object). A delayed tab or a retried submission can
  never be graded against a newer question.
- Identical retries recover the committed feedback (HTTP 200); changed
  answers and stale submissions are HTTP 409 — the original attempt and
  score always stay authoritative; `next` is idempotent.
- The home screen shows a **Resume** card for an active round and never
  silently abandons it; starting a new round asks for confirmation.
- Completed results stay recoverable (same guest) until a new round.

## Staging deployment (shared hosting, git-push)

### Hostinger automatic Git deployment / Composer

Hostinger's Git deploy auto-runs Composer if a root `composer.json` is
present. This project has **no runtime Composer packages**, so the
PHPUnit-only manifest and lock are deliberately named `composer.dev.*`;
Hostinger does not need to run Composer during deployment. Keep
`vendor/` ignored and out of the webroot, and do **not** use
`--ignore-platform-reqs` or `composer update` on the host as a workaround.

Configure the **website PHP** to 8.4 or later and enable `pdo_mysql`.
Hostinger's **CLI PHP** version can differ from the website PHP version;
check `php -v` over SSH before running `php bin/migrate.php`, and use an
explicit PHP 8.4 binary for CLI migrations if needed. A no-Composer Git
checkout does not automatically apply database migrations; apply them
separately, with backups and the staging cutover procedure below.


The repository root is designed to be deployed **directly into the
document root** (`public_html`) of a shared host, exactly like the other
MVP apps — with the application still living safely inside `public/`:

- **Root `.htaccess`** (Apache, `AllowOverride All` required):
  - denies every sensitive path outright (`src/`, `tests/`, `database/`,
    `docs/`, `scripts/`, `docker/`, `.git/`, `.env*`,
    `config.local.php`, `composer.dev.json`, `composer.dev.lock`,
    compose/Docker files) with 403;
  - rewrites everything else into `public/`;
  - belt-and-braces `<FilesMatch>` block denies dotfiles and
    `.env/.sql/.log/.ini/.conf/.sh/.md` files even if mod_rewrite is off.
- **`public/`** holds the only web-servable code (`index.php`, `api.php`,
  `health.php`, `assets/`).
- **Configuration** on the host: create `config.local.php` (see
  `config.local.example.php`) outside `public/` — it is git-ignored and
  blocked by the root `.htaccess`. Never put production credentials in
  `.env` files on the host.
- **Schema**: run `php bin/migrate.php` from the host CLI once after the
  first deploy (migrations are versioned; the ledger prevents drift).
- CI (GitHub Actions) runs the same suites: lint + native unit tests, and
  an integration job with a real MariaDB service, migrations, and the
  full PHPUnit suite — a green CI run is the pre-deploy gate.

### Safe staging cutover procedure (B + C together)

1. Back up the database; record baseline completed-round and attempt counts.
2. Deploy the updated code (migration 002 + the durable service together).
3. Run `php bin/migrate.php --status` on the host CLI — if `002_durable_practice.sql`
   is pending, apply it in a maintenance window (`php bin/migrate.php`).
   Pre-ledger schemas: back up, compare, then
   `MM_ALLOW_BASELINE_RECORD=1 php bin/migrate.php --record-baseline=001_init.sql`.
4. If the OLD service ran at any point after 002 was applied, retire the
   interim non-durable active rounds it created:
   `UPDATE practice_sessions SET status='abandoned', abandoned_at=CURRENT_TIMESTAMP WHERE status='active' AND id NOT IN (SELECT session_id FROM practice_questions);`
   (The new service also self-heals: it retires any non-durable active
   round it encounters, preserving history — this UPDATE is belt and braces.)
5. `bash scripts/smoke.sh https://<host>` and one manual interrupt/resume
   browser pass. Never run the PHPUnit integration suite against staging.

## Notes from integration testing

Two upstream-starter bugs were found and fixed during setup, both now
covered by regression tests in the integration suite:

1. `http_response_code(419)` is silently mishandled: 419 is outside
   PHP's hard-coded status list, so mod_php emits a reason-phrase-less
   status line that Apache 2.4.72 overrides with 500 (while the access
   log even records 419). `public/api.php` now sends a well-formed
   `HTTP/1.1 419 Page Expired` line for such codes.
   Regression: `HttpApiTest::testCsrfFailureReturns419Not500`.
2. PDO's `rowCount()` on UPDATE reports *changed* rows by default, so a
   wrong first answer (which changes nothing) made the repository throw
   "Practice session changed unexpectedly" and roll back a valid
   answer. `Database::connect()` now sets `PDO::MYSQL_ATTR_FOUND_ROWS`.
   Regression: `DatabaseRoundIntegrationTest::testWrongFirstAnswerPersists`.
