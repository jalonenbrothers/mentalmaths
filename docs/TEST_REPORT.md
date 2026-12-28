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

---

# Test report addendum — M2.1 and M2.1.1 (28 December 2026)

**Baseline:** commit `dbfacbe` (M2.1), followed by the M2.1.1 corrective
PR on branch `m2-1-1-safety-reproducibility`. CI evidence: GitHub Actions
run `52293821638` (M2.1) — `unit-tests` and `integration-tests` jobs both
green; the M2.1.1 run adds an `apache-smoke` job.

| Check | Result | Notes |
| --- | --- | --- |
| PHP lint | PASS | `src/`, `public/`, `tests/`, `bin/` under PHP 8.4. |
| Native unit tests | PASS | 8/8 (preserved unchanged from the starter). |
| PHPUnit integration — database | PASS | Full round persistence; wrong-first-answer persistence (FOUND_ROWS regression); double submission scored once; unique `(session_id, question_no)` constraint; stats accuracy; session loss keeps DB stats. |
| PHPUnit integration — HTTP API | PASS | Lifecycle over HTTP; CSRF 419 (status-line regression); invalid JSON 400; wrong method 405; bad skill 422; duplicate 409 without score inflation; cross-browser guest isolation; session loss. |
| PHPUnit integration — destructive-bootstrap guard | PASS (M2.1.1) | Hostile/misconfigured `DB_TEST_NAME` values, non-local hosts, missing reset marker, missing dedicated admin credentials all refused with ZERO SQL executed. |
| PHPUnit integration — migration runner | PASS (M2.1.1) | Repeated invocation no-op; edited/missing applied file rejected; bad SQL records a FAILED:: marker, blocks further runs, requires `--repair` after manual reconciliation (DDL partial state verified to persist — no fake rollback). |
| Apache/mod_php smoke (CI + dev) | PASS (M2.1.1) | `scripts/smoke.sh` + CI `apache-smoke` job: home/health/assets 200; `src`, `.env`, `.git`, SQL and `bin/migrate.php` all 403 (the `bin/` gap was caught by the smoke script and closed); CSRF POST 419 over mod_php; 422; 405. |
| Fresh-clone reproduction | PASS (M2.1.1) | `vendor/` deleted; generated image rebuilt; `scripts/test.sh` installed Composer deps in-container and ran all suites green. No host Composer assumed. |
| Upgrade-path testing (M2.2) | PENDING | Migration 002 must be tested against a seeded M2.1 schema snapshot as well as a new database. |
| Browser accessibility / child-privacy audit | NOT EXECUTED | Still requires manual, production-specific review (M2.3 backlog). |

**Still not verified here:** staging deployment (owner action — see the
M2_1 review handoff §4 for the non-destructive staging checklist).

---

# Test report addendum — PR B / M2.2 durable storage (28 December 2026)

**Scope:** migration 002 + `DurablePracticeRepository` + locking and
concurrency tests only. No API/frontend change (PR C).

| Check | Result | Notes |
| --- | --- | --- |
| Migration upgrade from seeded M2.1 schema | PASS | Scratch DB applies 001, seeds a completed round (10 attempts) + an active round (1 attempt), applies 002: completed round and attempts byte-preserved; legacy active round explicitly `abandoned` with `abandoned_at`, its history kept, **no questions fabricated**; new columns present; ledger records both; repeat run no-op. |
| Fresh database, both migrations | PASS | All five tables created; zero rounds. |
| Durable lifecycle (repository level) | PASS | Atomic start (session + Q1 in one tx); new round explicitly abandons the old; answer exactly-once with `scored`/`duplicate`/`stale` outcomes; wrong-first-answer persists (FOUND_ROWS regression, durable edition); `next` idempotent (lost-response retry returns the persisted question, cannot skip questions, requires the current question ANSWERED); full round completes; completed results read-only and recoverable; abandoned rounds never inflate stats; unanswered questions never expose their answer. |
| Real concurrency | PASS | Held guest-row lock blocks a concurrent `start` (short lock-wait timeout), then exactly one active round after release; two independent connections racing an answer produce exactly one `scored` + one `duplicate` with one attempt row and the correct authoritative score; stale-tab answer after `next` is `stale`, never re-graded; guest isolation across connections enforced via profile_id ownership. |
| Latent bug found and fixed | — | `practice_sessions.skill` was `VARCHAR(12)` but `'multiplication'` is 14 characters — a multiplication round could never be persisted in strict mode. Widened to `VARCHAR(20)` in 002 (forward-only; 001 untouched). |

**Design notes carried into the code:** attempts keep NO foreign key to
`practice_questions` (pre-002 attempts reference never-durable questions;
an FK would need a lossy backfill — canonical join remains
`(session_id, question_no)`); correct answers are never stored — they are
derived from the immutable persisted operands; the legacy-abandon UPDATE
in 002 runs after the ALTER that adds `abandoned_at` (an ordering bug the
integration suite caught before it could ever reach staging).

---

# Test report addendum — PR C / M2.2 durable service (28 December 2026)

**Scope:** DB-authoritative service + question-identity API + idempotent
recovery + Resume UX. The old PHP-session game state and the old
`PracticeRepository`/`MysqlPracticeRepository` are REMOVED (the durable
repository from PR B is the only round storage).

| Check | Result | Notes |
| --- | --- | --- |
| Native unit suite | PASS | 9 tests: generator (400×15 questions), Problem validation, arithmetic correctness, full lifecycle with duplicate-retry/conflict coverage, session-loss invisibility (state derives from DB), incorrect answers, guest isolation incl. foreign question identity, out-of-range answers. |
| HTTP lifecycle | PASS | Full round over HTTP with question identities required on answer/next (missing identity → 422). |
| Identical retry | PASS | HTTP 200 with the ORIGINAL feedback, zero writes, no score inflation; changed answer → 409. |
| Duplicate next | PASS | Lost-response retry returns the same persisted question (200); next-before-answering → 409. |
| Session loss, guest cookie retained (handoff case 12) | PASS | New tab sharing only the guest cookie resumes the exact question number, settings, answered state, feedback and question identity; continues with a fresh CSRF token. |
| Two tabs, one guest | PASS | Second session sees the SAME round (no phantom round, stats untouched); tab B answers, tab A's identical answer is a 200 recovery with no double score; after B advances, A's stale answer is 409 and does not move the round. |
| Completion recovery | PASS | Completed result recoverable from a fresh session until a new round starts; changed final answer → 409; history preserved in stats. |
| Answer leakage | PASS | No answer key and no correct value anywhere in state/start responses before submission (checked on the wire). |
| Migration cutover | PASS | PR B's MigrationUpgradeTest (M2.1 schema+data → 002) continues green; PR B and PR C deploy together per the review's release condition. |
| Browser QA (real Apache, dev layout) | PASS | Start → correct answer with feedback → Back to choices shows the Resume card ("question 1 of 10") → full page RELOAD keeps the card (DB-derived) → Resume returns to the SAME answered question with its feedback → Next advances to Q2 with correct running score; no console errors. |

**Acceptance gate status:** a child can interrupt (navigate home, close
the tab, lose the PHP session entirely) and resume at the exact question
with the same feedback, without duplicating a score or seeing a different
question; Quick Practice works with no registration, exactly as before.
