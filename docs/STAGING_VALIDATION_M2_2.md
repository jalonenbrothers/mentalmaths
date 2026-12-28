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
