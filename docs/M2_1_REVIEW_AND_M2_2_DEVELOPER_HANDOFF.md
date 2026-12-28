# Mental Maths Lab — M2.1 review and M2.2 developer handoff

**Reviewed:** 28 December 2026  
**Repository:** `jalonenbrothers/mentalmaths`  
**Code baseline:** `dbfacbe80955bc44186479cc588a11bf70e67beb` (main at review)  
**CI evidence:** GitHub Actions run `52293821638`: native `unit-tests` and MariaDB `integration-tests` both passed.  
**Audience:** implementation team, reviewer, staging owner.

> **Decision:** Accept the substantive M2.1 delivery, subject to a small M2.1.1 safety/reproducibility follow-up. Then build M2.2 durable practice state. This document is a development handoff, not a claim that staging was independently exercised during this review. **No JS framework, no new application framework, no gamification/account features in this milestone.**
>
> **Docker policy (explicit owner decision):** Dockerfile, Compose and `docker/` remain **git-ignored on purpose**. Keep `scripts/dev-setup.sh` tracked as their canonical generator. Do **not** propose committing generated Docker files.

## 1. Verified M2.1 achievements

- `composer.json` has no runtime packages; PHPUnit 11 is dev-only and locked in `composer.lock`.
- `database/migrations/001_init.sql` replaces the former one-shot schema; `Migrator` maintains a SHA-256 ledger, refuses edited/missing previously applied migrations, and appropriately acknowledges MySQL/MariaDB DDL implicit commits.
- New actual MariaDB integration suite exercises persistence, unique-attempt enforcement, normal and wrong-first-answer submissions, aggregates and browser isolation.
- HTTP tests exercise lifecycle and documented status codes; regression tests cover `MYSQL_ATTR_FOUND_ROWS` and 419 responses.
- Separate green CI jobs and a tracked test/bootstrap command are a strong improvement over the eight native unit tests alone.
- Clean PHP domain/service/repository split and simple same-origin vanilla-JS frontend remain appropriate.

**Evidence:** `src/Infrastructure/Migrator.php`, `bin/migrate.php`, `tests/integration/*`, `.github/workflows/checks.yml`, `scripts/dev-setup.sh`, `scripts/test.sh`, `composer.json`.

## 2. M2.1.1 — follow-up corrective PR (must precede M2.2)

### P0-A: protect the destructive integration bootstrap

**Observed:** `tests/integration/bootstrap.php` obtains `DB_TEST_NAME` from the environment and executes `DROP DATABASE IF EXISTS \`{$testDb}\`` using root credentials. The database identifier is not validated, and a mistaken setting could target real data. It also permits `MM_BASE_URL` to point the HTTP tests at an independently running server.

**Required change:**

1. Add an explicit, restrictive, unambiguous test-database naming rule (e.g. `mental_maths_test` with optional safe alphanumeric suffix); validate **before any SQL statement that creates or drops a database**. Reject `DB_TEST_NAME === DB_NAME`, empty names, malformed identifiers, and any name outside the test-only namespace.
2. Gate destructive database recreation behind a deliberate test-runner marker (e.g. `MM_ALLOW_TEST_DB_RESET=1` set by the local test script/CI only), plus a positive `APP_ENV=testing` check. Environment labels alone do not make an arbitrary database safe to delete.
3. Enforce a trusted local/CI DB host allowlist for destructive resets. Reject staging/production DB endpoints. Permit alternative safe CI hosts only through an explicit and reviewed configuration.
4. `src/bootstrap.php` loads `config.local.php` and `Database::connect()` prioritises its array over environment variables. The test bootstrap currently calls `putenv('DB_NAME=...')` and then `Database::connect($config)`. **This may connect to the wrong DB if local config overrides the name.** Force explicit test connection settings, then verify `SELECT DATABASE()` equals the approved test DB before running any app-level tests.
5. Ensure spawned HTTP test processes cannot pick up a production `config.local.php` override. A dedicated test-only config path/env is preferable to relying on `DB_NAME` alone.
6. Remove or strictly sandbox `MM_BASE_URL` in the destructive integration suite. In particular, never let the test suite point at staging or production; implement a **separate, non-destructive** staging smoke-check script for those environments.
7. Avoid hand-building SQL identifiers/GRANT strings from unrestricted environment data. Validate/quote identifiers and handle credentials safely. Use a dedicated local/CI admin account; never require root credentials in the deployed web app.
8. Refuse unsafe execution with a clear diagnostic and **zero destructive SQL**. Add tests for hostile/misconfigured values and config-priority conflicts.

**Acceptance:** A typo such as `DB_TEST_NAME=mental_maths`, an unexpected host, a production-style `config.local.php`, or an external `MM_BASE_URL` fails safely without changing any database.

### P0-B: make fresh-clone local testing actually self-contained

**Observed:** README's canonical sequence runs `bash scripts/test.sh`, which executes `vendor/bin/phpunit`, but does not install Composer dependencies. `scripts/dev-setup.sh` generates `php:8.4-apache` with `pdo_mysql` only, while the integration HTTP client uses `curl_*` and PHPUnit requires additional extensions. CI installs those via `setup-php`, but that does not prove the generated Docker image can run the same suite.

**Required change:** Update **tracked** `scripts/dev-setup.sh` so its generated *ignored* local image includes the actual necessary PHP extensions/CLI prerequisites and a safe means to run `composer install` (dev-only). Integrate installation into the documented setup or `scripts/test.sh`, make it idempotent, and verify a clean clone/volume with no existing `vendor/`. Preserve the ignored Docker policy.

**Acceptance:** Following only documented fresh-clone steps produces a working web app and passing tests; no manually preinstalled host Composer/vendor files are assumed.

### P1-C: Apache-specific status regression

The original 419 failure involved **Apache + mod_php**; `HttpApiTest` currently runs under an ephemeral `php -S` server by default. Preserve those tests, but add a safe Apache-specific CSRF 419/405/422 smoke test against local generated Apache or an isolated Apache CI service. A 419 passing on `php -S` is not sufficient regression protection for the original failure.

### P1-D: migration and documentation corrections

- `Migrator.php` class docblock still says each file runs inside its own transaction, contradicting the actual implementation. Correct it.
- Add tests for edited/missing applied files, repeated migration invocation, bad SQL halfway through a file, ledger consistency and failure recovery. Today a partial DDL migration leaves no success ledger entry and can be retried without positive operator reconciliation; design a fail-closed *in-progress/failed* marker or an equivalent explicit repair barrier. Do **not** pretend DDL is rollback-safe.
- If the schema predates the migration ledger on staging, **back up and reconcile the existing schema** before recording `001_init.sql` as applied. `CREATE TABLE IF NOT EXISTS` is not a structural equivalence check.
- Align the early and late README sections: they currently give conflicting direct-webroot guidance and still mention `database/init/`. Document the actual chosen shared-hosting arrangement and its explicit Apache protections, with the private-checkout deployment alternative.
- Update `docs/DEVELOPMENT_PLAN.md`, `docs/TEST_REPORT.md` and the manual checklist to record what M2.1 actually verified; don't leave the original 19 November status as the apparent latest result.
- Keep the test database unreachable from staging credentials and out of any public web surface.

**PR gate:** CI green, fresh-clone reproduction documented and checked, destructive-test safeguards demonstrated, Apache regression exercised, no changes to the actual maths UX.

## 3. M2.2 — Durable Practice Sessions (next feature milestone)

### Outcome and non-goals

**Goal:** A learner's ten-question round is recoverable using the same anonymous guest cookie even if their PHP session disappears, the page refreshes, a response is lost or two browser tabs race. The database is authoritative for **the current question, answer and progress**. PHP session remains for CSRF/session security, not for game progress.

**Keep unchanged:** ten-question rounds, five operation choices including mixed, three difficulty choices, neutral feedback, hints and explanations, no registration, no timers, no public scores, no frontend framework. No XP, courses, Skill Builder, PWA or accounts now.

### 3.1 State machine (authoritative DB)

```text
No round --start--> Active, Q1 waiting for answer
Active Qn (unanswered) --answer--> Active Qn (answered, feedback saved)
Active Qn (answered, n<10) --next--> Active Q(n+1) (unanswered)
Active Q10 (unanswered) --answer--> Completed, feedback/results available
Active --start new round--> Abandoned old round + Active new round
Completed --start new round--> Active new round
```

**Invariant:** Every question is created/persisted once; every question can count toward score **at most once**; only the original submitted answer counts; the stored correct answer is never leaked before answer submission; all actions enforce guest ownership; the score is consistent with the persisted attempts.

Keep `completed` and `abandoned` distinct. Finished round stats count completed sessions only. A "Back to choices" action should **not silently abandon** a round; show a Resume option. Starting a different round may explicitly abandon the old one.

### 3.2 Schema migration `002_durable_practice.sql`

Add a new **forward-only** SQL migration; never alter `001_init.sql`. Suggested minimal model (team may refine the column names):

- `practice_questions` with an opaque `question_id` (e.g. 32 hex chars), `session_id`, `question_no`, immutable `left_operand`, `operator_symbol`, `right_operand`, `created_at`. Foreign key to `practice_sessions` with cascade; `UNIQUE(session_id, question_no)`; ownership is inherited via the parent session.
- `practice_sessions.current_question_no` (1–10), `last_activity_at`, and optional `abandoned_at`; retain `correct_count` but update it in the **same transaction** as an attempt and guard against duplicates.
- Index the profile/status/newest-session lookup used by `GET state`; don't add multiple redundant indexes without checking queries.

The current `attempts` table stores a snapshot of the actual operands and answer. Preserve historical rows and explain whether `attempts` should reference `question_id`; if adding a foreign key, backfill and validate deliberately. Keep a single canonical source of correct answers (derive from the persisted operands if possible).

**Upgrade path is mandatory:** preserve all completed rounds/attempts from M2.1. Existing `active` rows have no durable `practice_questions` data; explicitly mark legacy in-progress rounds abandoned, or implement a justified safe migration. Do not fabricate questions or delete history. Test migration against a seeded M2.1 schema/data snapshot as well as a new database.

### 3.3 Service and repository architecture

- Move game state from the `$_SESSION['game']` array to repository-backed retrieval; keep simple typed domain DTO/value objects where they reduce ambiguity, but no generic state-machine framework.
- Extend or cleanly replace `PracticeRepository` so the service invokes transaction-oriented operations rather than several unrelated writes. Use PDO prepared statements, narrow transaction scope, explicit server-side validation and meaningful domain errors.
- Use `SELECT ... FOR UPDATE` to serialize round mutations. To prevent two `start` calls creating two active rounds, lock the relevant `guest_profiles` row inside the transaction before deciding which round is active. An application-side PHP-session lock is **not** a sufficient concurrency guarantee.
- Build questions with `ProblemGenerator` on the server and persist the first question **inside the same transaction** that starts the round. Persist each following question exactly once on `next`.
- Derive `state` from DB after a PHP session reset. When a guest cookie is missing, treat it as a new anonymous learner; cross-device recovery is out of scope.
- Do not use deterministic random seeds as a substitute for storing generated questions.

### 3.4 Proposed backward-conscious API evolution

Keep `/api.php?action=state|start|answer|next` and the same-origin cookie + CSRF mechanism. The frontend must carry the **question identity** returned by the server; it must never submit or trust a claimed correct answer.

| Action | Request | Expected behaviour |
|---|---|---|
| `GET state` | No payload | DB-backed current round or no round + aggregate stats; feedback shown if current question answered. |
| `POST start` | `{skill,difficulty}` | Atomically abandon any existing active round for this guest; create round and Q1. |
| `POST answer` | `{question_id,answer}` | Server grades stored question and inserts attempt **once**. |
| `POST next` | `{question_id}` | Once the question is answered, create/return next saved question. |
| `GET state` after completion | No payload | Completed result remains recoverable for the same guest until a new round begins. |

- Return `question_id` in the public question object; it is an opaque identifier, **not an authorisation token**. Always check ownership through `profile_id`.
- **Same answer retry, same question** after a lost response: return the **same feedback/state and HTTP 200** without another write or score change.
- **Different answer for an already answered question:** return HTTP 409 with a safe recoverable message; never change the original attempt.
- **Repeated next for the same question:** return the already-persisted next question (HTTP 200) without generating another, provided the request still refers to the immediately preceding question. Stale unrelated requests return 409.
- **Stale answer from another tab or an abandoned round:** HTTP 409 and client refresh of `GET state`; do not redirect the stale answer to the new question.
- **Final answer retry:** return identical completed feedback/results. Calling `next` on a completed round is not required.
- Before a question is answered, `state` and `start`/`next` must not expose `correct_answer` or the feedback answer.
- Preserve current general API validation/status conventions (400/405/409/419/422/500). Explicitly document the new idempotency cases, update the existing tests and avoid unnecessary API version churn.

**Important race:** The old frontend sends only `{answer}`. Without a per-question identity, a delayed retry could be graded as an answer to a newer question. Add identity to the JS request and make the backend refuse missing/invalid identity after the coordinated release; don't rely on a browser-side "busy" flag for correctness.

### 3.5 Crash and concurrency model

For each mutation: check guest + current round + current persisted question under the necessary DB lock, perform all related writes in one transaction, then commit and build the response from durable state.

- If the process fails **before commit**, the client may retry and the original question remains unanswered.
- If it fails **after commit, before HTTP response**, a retry retrieves the committed answer/next question without duplicating either.
- If a second tab advances or abandons a round, the stale request is rejected rather than scoring some other question.
- If PHP session data expires but the guest cookie remains, a page reload establishes a fresh CSRF token and resumes the correct DB state.

Avoid handing out generic database errors or raw SQL to a child user. Log server failures without cookie/token values or unnecessary child activity data.

### 3.6 TDD acceptance matrix (minimum)

**Pure/service tests**
1. New round creates ten-question configuration and persisted Q1.
2. Correct and incorrect answers both record exactly one attempt.
3. Generated division always integral; subtraction non-negative.
4. Reply to an unanswered question reveals no correct answer.
5. Same-answer retry returns identical feedback without changing stats.
6. Changed-answer retry is rejected; original attempt remains authoritative.
7. Double `next` cannot create Q(n+2) or overwrite Q(n+1).
8. Answering a stale question after `next`/new round is rejected.
9. New round abandons old active round, leaving completed history untouched.
10. Final answer and final results are recoverable after session loss.

**Real MariaDB / HTTP tests**
11. Fresh migration and upgrade from seeded M2.1 preserve completed sessions.
12. Drop PHP session cookie but retain `mm_guest`; recreate session/CSRF and resume exact question, progress and feedback. (Current HTTP session-loss test uses an entirely new cookie jar, which tests **new guest** rather than this case.)
13. Simulate lost `answer` and `next` responses: retry yields no duplicate rows or score inflation.
14. Two concurrent clients sharing a guest cookie, using different PHP sessions, cannot create two active games or double-score.
15. Stale tab / abandoned game returns 409; new round remains intact.
16. Force repository failure at critical transaction points, then retry; DB and API state remain consistent.
17. DB stats and number of attempts match exactly; no half-completed status is counted.
18. Foreign-key/unique constraints and guest isolation hold under direct repository calls.
19. Cookie/CSRF expiry recovery does not expose other guests or bypass CSRF.
20. No `correct_answer` or hidden question payload before answer submission.

**Browser/E2E (manual at minimum):** Start, answer wrong, reload after feedback, leave and resume, complete, close/reopen, two tabs, press Back, choose a new round, try small viewport and keyboard navigation. Keep focus in the answer field on an unanswered question; announce feedback to screen readers.

**Test hygiene:** Prefer per-test row queries scoped by `session_id` over `ORDER BY started_at DESC LIMIT 1`; timestamp ties cause flaky tests. Add explicit concurrent requests rather than simply issuing two sequential requests.

### 3.7 Suggested implementation PR sequence

**PR A — M2.1.1 safety/reproducibility (first):** destructive-test safeguards; generated Docker completeness; Apache regression smoke check; migration-failure guard/tests; README/plan accuracy. No gameplay behaviour change.

**PR B — M2.2 schema and repository:** migration `002`, safe historic-data transition, DB-backed round/query methods and transaction/concurrency tests. No frontend change until backend contract is ready.

**PR C — M2.2 API/service/frontend:** DB-authoritative game, idempotent answer/next with question identities, recoverable `state`, Resume UX and end-to-end tests. Do not ship backend/front end out of sync.

**PR D — M2.2 acceptance:** staging migration and complete manual recovery/concurrency verification; consolidate documentation and fix issues found. Only merge after CI and manual acceptance.

A single coordinated PR for B+C is fine if needed to avoid a temporarily incompatible API, provided its commits/tests remain reviewable.

## 4. Staging verification and release checklist (owner + dev team)

**Never run the destructive PHPUnit integration bootstrap against staging or production.** Keep it bound to the isolated local/CI DB only.

1. Before schema changes: identify live `DB_NAME` and server safely (do not paste credentials); take a DB backup and verify restore procedure; record baseline completed-round and attempt counts.
2. Check the exact deployment ref and the existing migration ledger. Run `php bin/migrate.php --status` on the host CLI; do not expose `bin/` over HTTP.
3. For environments with pre-ledger schema, compare schema and arrange a safe baseline rather than assuming `CREATE TABLE IF NOT EXISTS` validates structure.
4. Apply only pending reviewed migrations via host CLI, ideally in a maintenance/deployment window. Verify schema, indexes, ledger, pre-existing data and health check. Restore or repair according to runbook if interrupted.
5. Confirm the intended direct-to-`public_html` layout has Apache rewrite and deny rules active: attempts to access `/.env`, `/config.local.php`, `/src/bootstrap.php`, `/tests/`, `/database/migrations/001_init.sql`, `/.git/config` must return 403/404 (never content).
6. Verify HTTPS, Secure/HttpOnly/SameSite cookie settings, private DB credentials, phpMyAdmin not public, and generic error handling.
7. Run **non-destructive** Apache smoke checks for unauthorised POST (419), bad input (422), wrong method (405), home/assets (200) and health (200).
8. Use a disposable browser guest to practise a full mixed round, including a wrong first answer. Record expected totals, then retry refresh/reopen and concurrency scenarios. Verify existing historical results remain unchanged.
9. For M2.2, retain `mm_guest` while deleting the PHP session cookie; confirm exact round/Q number and feedback return after reload, with fresh CSRF.
10. Confirm old and new sessions don't mix across two browsers; verify abandoned games do not inflate completed-round stats.
11. Record staging evidence (date, commit SHA, migration names, safe test cases, screenshots or sanitized logs) in `docs/` or the PR. Owner explicitly signs off browser/staging acceptance.

## 5. M2.3 — next backlog after M2.2, not part of current build

- Guest retention and purge policy (cookie lifetime alone does not delete DB rows), scheduled CLI cleanup, explicit Reset My Progress and documented privacy controls.
- Same-origin session security tightening, rate limiting, request size validation, error/request correlation with no child PII.
- Security/privacy/accessibility review appropriate for ages 9+ and public staging/demo; WCAG 2.2 AA testing.
- Deterministic deployment checks, backups/rollback, structured release notes and protected `main` CI branch requirements.
- Then M3: a child-tested skill registry, worked methods, contextual hints and **Learn a Trick**. Do **not** conflate merely raising operands with a genuine learning progression.

## 6. Definition of done / handback format

The development handback for each PR must contain:

1. Commit/PR URL and exact scope; changed files and migration names.
2. Confirmed CI job URLs and counts (native, DB, HTTP and any Apache smoke).
3. SQL migration/rollback or repair notes, including impact on existing M2.1 data.
4. Documented status of every numbered acceptance case; call out scenarios that remain manual.
5. Known issues, unresolved risks and any decision needed from the owner.
6. Copy/pastable **safe staging steps** that never require running the destructive test suite on live data.

**M2.2 is complete only when** a guest's in-progress round survives a PHP session reset, interrupted responses and simultaneous tabs without question loss, answer leakage, duplicate score inflation or corruption; full MariaDB+HTTP tests and CI are green; the staging owner has verified the round-trip and migration upgrade.

---

**Scope note:** All findings above are grounded in the `dbfacbe` repository files or explicitly labelled recommendations. No changes to running environments or production data were made during this review.
