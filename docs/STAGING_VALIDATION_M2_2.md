# Staging validation — M2.2 (durable service, PR B + PR C coordinated release)

Merged to main at **7f648191a6505976c7fb2811abd0d42e437723b3** (CI run 52326631189,
all three jobs green; 62 PHPUnit / 244 assertions + 10 native + lint).

## Rehearsal on the shared-hosting-equivalent dev deployment (2026-12-28)

The dev Apache serves this repo root exactly as shared hosting does
(root .htaccess boundary, `public/` rewrite), so the following is a full
rehearsal of the staging checklist in `docs/STAGING_VALIDATION_M2_2.md`
items 1–5. **It is NOT the staging acceptance itself** — that must be run
by the staging owner against the real host.

| Step | Result |
| --- | --- |
| Baseline counts recorded | dev DB: 11 completed rounds, 147 attempts |
| `php bin/migrate.php --status` | Applied: 2, pending: 0, failed: 0 |
| `bash scripts/smoke.sh <base>` | all PASS (git/sql/migrate 403s, state 200, 405/419/422) |
| `python3 scripts/staging-acceptance.py <base>` | **21 passed, 0 failed** (exit 0): full ten-question round with wrong answers + feedback explanations; stats recorded; reload resumes the same answered question; session-loss resume via guest cookie only, continued with a fresh CSRF token; two tabs see one round, tab B answers, tab A identical answer is a 200 recovery with no double score, stale tab A answer after B advanced is 409; no `question:null` ever served for an active game |
| Cutover safeguard | active in `PracticeService::reconciledActiveRound()`; legacy non-durable active rounds are retired with history preserved (LegacyCutoverTest, 3 tests) |

## Staging owner procedure (unchanged, per PR #4 review)

1. Back up the staging DB; record completed-round and attempt counts.
2. Maintenance window BEFORE deploying code and applying 002.
3. `php bin/migrate.php --status`; pre-ledger schema → back up, compare,
   `MM_ALLOW_BASELINE_RECORD=1 php bin/migrate.php --record-baseline=001_init.sql`;
   then apply pending migration.
4. Verify history intact + legacy active rounds abandoned (self-heal is
   automatic; the README cutover UPDATE is belt and braces).
5. `bash scripts/smoke.sh https://<staging-host>` and
   `python3 scripts/staging-acceptance.py https://<staging-host>` —
   the new acceptance script replaces the manual browser checklist with
   the same checks (still do one visual browser pass).
6. Record the deployment commit, migration status and test evidence
   here. **Never run the destructive PHPUnit integration suite against
   staging.**

## Staging environment live check — https://mentalmaths.earth-turtle.com (2026-12-28, main @ 2bf8e95)

Staging auto-deploys from main. Non-destructive checks from this machine:

| Check | Result |
| --- | --- |
| Static + security layer | **PASS** — src/env/git/sql/migrate all 403, answer-via-GET 405, missing-CSRF 419; home page renders, CSRF token issues; PHP 8.4.29 (x-powered-by) |
| `GET /health.php` | **`{"status":"unavailable"}`** — the database layer is not configured on staging |
| DB-touching endpoints | **FAIL** — `GET state` 500, `POST start` 500, invalid-skill 500 (validation happens after the stats query) |
| `staging-acceptance.py` | Not runnable yet — blocked by the DB layer (start → 500) |

**Diagnosis:** deployment and .htaccess boundary are correct; staging lacks
the private `config.local.php` with the Hostinger database credentials and
the applied migrations (the review's step 4, owner-side). No application
defect is indicated — the same code passes 62/244 + 10 native in the dev
container and 21/21 acceptance against the dev Apache.

**Owner checklist to unblock staging validation:**
1. hPanel → create the MySQL database + user; grant to the staging dir.
2. Create the private, git-ignored `config.local.php` (see
   `config.local.example.php`) with those credentials.
3. Apply migrations with a compatible CLI PHP:
   `php bin/migrate.php --status` then `php bin/migrate.php`
   (PHP 8.4 CLI; pdo_mysql enabled).
4. Check for leftover `composer.json`/`composer.lock` from earlier
   deploys (Hostinger Git deploys replace files without deleting
   removed ones) and delete them.
5. `curl https://mentalmaths.earth-turtle.com/health.php` → `{"status":"ok"}`
6. `bash scripts/smoke.sh https://mentalmaths.earth-turtle.com` and
   `python3 scripts/staging-acceptance.py https://mentalmaths.earth-turtle.com`
   (21 checks, non-destructive) + one visual browser pass.

## PR #5 dev-environment check (owner request, 2026-12-28)

- **App: no regression.** 62 PHPUnit tests / 244 assertions + 10 native +
  lint green in the dev container; 21/21 dev acceptance.
- **One defect found and fixed (PR #6):** PR #5 reworded a comment inside
  `scripts/test.sh`'s single-quoted `sh -ec` block to "Hostinger's" — the
  apostrophe terminated the string, so the test commands executed on the
  host instead of the container (`xargs: php: No such file or directory`,
  exit 127, zero tests). CI missed it (workflows call composer/phpunit
  directly). Repaired and verified.

## M2.2 staging sign-off evidence — https://mentalmaths.earth-turtle.com (2026-12-28, Stream A complete)
+
+Main auto-deploys to staging (main @ `6b8f5d68` per issue #7; verified PHP
+8.4.29 via response headers). DB connectivity fixed by the owner
+(config.local.php credentials + localhost grant).
+
+| Stream A check | Result |
+| --- | --- |
+| `GET /health.php` | `{"status":"ok"}` |
+| `bash scripts/smoke.sh https://mentalmaths.earth-turtle.com` | **all PASS** (403s, 405, 419, 422) |
+| `python3 scripts/staging-acceptance.py https://mentalmaths.earth-turtle.com` | **21 passed, 0 failed**: full round w/ wrong answers + feedback, reload/resume, session-loss resume (guest cookie only), two-tab single round/no double score/stale 409, no question:null |
+| Browser QA (keyboard-only, live site, after JS challenge) | keyboard radio select → round start → wrong answer → feedback with explanation → Back shows Resume card → full reload keeps it → Resume returns to same answered question → Next → Q2; state API `{n:2, correct:1}` consistent |
+| Sensitive paths from live origin | `src/bootstrap.php` 403, `.env` 403, `composer.dev.json` 403 |
+| Migrations | Durable rounds work over HTTP (practice_questions/persistent identities exercised by the 21 checks) — 002 is applied. Owner to confirm `php bin/migrate.php --status` via SSH for the ledger record |
+| Known friction (not a defect) | Hostinger serves a JS browser challenge to new headless sessions; plain HTTP clients (curl/acceptance script) are unaffected |
+
+**Defects found: none.** Acceptance script creates disposable anonymous
+guests/rounds as documented; no existing data touched; no destructive
+suite run against hosting. Owner sign-off pending the SSH `--status`
+confirmation; all testable-from-outside items pass.
+
+*Historical note: the previous "503/state 500" section recorded the
+pre-configuration state and is superseded by the above re-test.*

