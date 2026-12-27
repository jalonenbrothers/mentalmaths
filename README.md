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
- Test runner without Composer, CI unit tests, Docker/Apache/MariaDB and phpMyAdmin.

**Not included yet:** adaptive confidence levels, XP, personalised lessons, multi-device syncing, parent/teacher accounts, PWA offline mode, push notifications, admin panel, multiplayer, real-time API tests. See `docs/DEVELOPMENT_PLAN.md` for phased implementation and acceptance criteria.

## Windows 11 / WSL2 / Docker quickstart

Open Ubuntu WSL2 in VS Code. Keep the project on the Linux filesystem for fast filesystem access:

```bash
cd ~/projects
# unzip mental-maths-starter.zip here, or clone the repository
cd mental-maths-starter
cp .env.example .env
# Edit .env: use private passwords rather than the example development placeholders.
docker compose up -d --build
docker compose exec web php tests/run.php
```

Now open:

- **App:** http://localhost:8088
- **phpMyAdmin:** http://localhost:8089 (server `db`, user/password from `.env`)
- **Health:** http://localhost:8088/health.php (expect `{"status":"ok"}`)

If ports are occupied, change `WEB_PORT` and `PMA_PORT` in `.env`. Host bindings are loopback-only, so the DB admin panel is not directly exposed to your local network. MariaDB is not published as a host port.

**Important:** SQL in `database/init/001_schema.sql` runs automatically **only for a fresh MariaDB volume**. If you already ran an earlier image, don't expect changed SQL to re-run. For this starter, use a new project/volume or apply a migration manually. Do not delete a volume containing data you want to retain.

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
database/init/           # Bootstrap database schema (one-time on fresh volume)
docker/                  # Apache and PHP config
tests/run.php            # Zero-dependency PHP tests
scripts/                 # Check and shared-hosting deployment helper
docs/                    # Detailed feature roadmap and acceptance tests
```

## Configuration

Docker uses `.env` (ignored by Git). In a non-Docker LAMP host, either set `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` etc. in the Apache/PHP environment or create `config.local.php` **in the private project root**, modelled on `config.local.example.php` (which contains no real password). In HTTPS production, set `APP_COOKIE_SECURE=1`; serve the app only over HTTPS. If using an Apache reverse proxy, do not depend on untrusted forwarding headers for secure-cookie detection.

## Shared hosting / demo Git deployment

**Do not checkout this whole repository directly into public_html.** It has source, test files and an example env file that should never be web-visible. Keep the Git checkout in a private folder, then publish only `public/` into the webroot. The helper script can do both copies:

```bash
./scripts/deploy-shared-hosting.sh /home/ACCOUNT/apps/mental-maths /home/ACCOUNT/public_html
```

The private folder contains the PHP code. Place `config.local.php` there manually; **do not commit it**. Import `database/init/001_schema.sql` into the production database (through your hosting control panel or `mysql` CLI) before loading the site. The deploy helper adds an Apache `SetEnv MM_APP_ROOT` setting to `.htaccess`. Your host must support `AllowOverride FileInfo` and `mod_env`, or you must arrange this equivalent environment variable in the virtual host configuration. The helper updates its generated `SetEnv` entry on repeated deployments; integrate it with your Git post-receive hook or CI job as needed. `rsync` won't delete obsolete public files: remove old files carefully during releases.

A Git push can trigger this helper in a post-receive hook or CI action when your hosting permits shell access. **Directly deploying the entire repo to a public webroot is not the supported secure configuration.** This is an intentional security trade-off, particularly important for an app aimed at children.

### Readiness gates before publishing

- [ ] Only `public/` is web-accessible, and no source, `.env`, or private config is exposed.
- [ ] HTTPS works; app and session cookies have Secure, HttpOnly and SameSite attributes.
- [ ] Secrets are not in Git history; production DB uses a least-privileged app user.
- [ ] Database schema imported; `/health.php` returns `{"status":"ok"}`.
- [ ] Functional tests complete; backup and recovery procedure verified.
- [ ] Public privacy notice, retention/deletion process, and child privacy review completed.
- [ ] Rate limiting and abuse safeguards implemented for public internet exposure.

## MVP limits and known considerations

The active question lives in the PHP server session. Closing the browser may end the active round, but **finished results remain** against the 90-day anonymous guest cookie. Clearing cookies, switching browser/device or private browsing creates a separate identity; there is no account or recovery yet. A new round replaces the unfinished one in the current session. Offline mode is not included. This initial code has unit tests but still needs Docker-backed API integration tests and in-browser accessibility verification before a public release. The current guest cookie expiry does not itself delete database records; add retention/purge before deployment.

The first build deliberately avoids scoring pressure and competition. Accuracy is displayed for finished sessions only. This version is a local-development MVP, **not a child-privacy-compliant public production service by itself**.

---

## Shared-hosting deployment (MVP-style git-push deploy)

The repository root is designed to be deployed **directly into the
document root** (`public_html`) of a shared host, exactly like the other
MVP apps — with the application still living safely inside `public/`:

- **Root `.htaccess`** (Apache, `AllowOverride All` required):
  - denies every sensitive path outright (`src/`, `tests/`, `database/`,
    `docs/`, `scripts/`, `docker/`, `.git/`, `.env*`,
    `config.local.php`, compose/Docker files) with 403;
  - rewrites everything else into `public/`;
  - belt-and-braces `<FilesMatch>` block denies dotfiles and
    `.env/.sql/.log/.ini/.conf/.sh/.md` files even if mod_rewrite is off.
- **`public/`** holds the only web-servable code (`index.php`, `api.php`,
  `health.php`, `assets/`).
- **Configuration** on the host: create `config.local.php` (see
  `config.local.example.php`) outside `public/` — it is git-ignored and
  blocked by the root `.htaccess`. Load the schema once via
  `database/init/001_schema.sql`.

### Local development (Docker — NOT part of the repo)

The Docker environment is deliberately **git-ignored** (`Dockerfile`,
`compose.yaml`, `docker/`): shared hosting does not use it, and it must
never be deployed or committed. It exists only on the developer machine.
`docker/site.conf` points the document root at the **repository root** on
purpose — simulating the shared-hosting layout so the root `.htaccess`
does all routing and hardening work in development exactly as in
production.

    cp .env.example .env        # set DB passwords
    docker compose up -d --build
    docker compose exec web php tests/run.php     # expect: 8 tests passed
    # web: http://localhost:8088  phpMyAdmin: http://localhost:8089

Verified locally against the simulated shared-hosting layout: site,
health, API and assets serve 200; all protected paths 403; full
10-question rounds persist with one attempt row per question; per-browser
guest isolation holds; 419 (CSRF) / 422 (validation) / 405 (method)
responses correct.

### Notes from local integration testing

Two upstream-starter bugs were found and fixed during this setup:

1. `http_response_code(419)` is silently mishandled: 419 is outside
   PHP's hard-coded status list, so mod_php emits a reason-phrase-less
   status line that Apache 2.4.72 overrides with 500 (while the access
   log even records 419). `public/api.php` now sends a well-formed
   `HTTP/1.1 419 Page Expired` line for such codes.
2. PDO's `rowCount()` on UPDATE reports *changed* rows by default, so a
   wrong first answer (which changes nothing) made the repository throw
   "Practice session changed unexpectedly" and roll back a valid answer.
   `Database::connect()` now sets `PDO::MYSQL_ATTR_FOUND_ROWS => true`.
