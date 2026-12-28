# Manual acceptance checklist — Milestone 1

**Environment:** Win 11 + WSL2, Docker Desktop + Compose, modern desktop and mobile browser. Write the observed result and any bugs in your issue tracker.

## Setup
- [ ] `cp .env.example .env`, edit values; `docker compose up -d --build` finishes successfully.
- [ ] `docker compose ps` shows web, MariaDB and phpMyAdmin services healthy/running.
- [ ] `http://localhost:8088/health.php` reports `{"status":"ok"}`.
- [ ] `http://localhost:8088/` renders the home/setup screen and summary cards.
- [ ] `http://localhost:8089` opens phpMyAdmin and the user credentials from `.env` work.
- [ ] `docker compose exec web php tests/run.php` reports **8 tests passed**.

## Learning flow
- [ ] Start **Starter + Add**; first question is visible with no answer prematurely displayed.
- [ ] Type a wrong result; feedback gives the correct answer and explanation; Next appears.
- [ ] Type a correct result on the next question; feedback congratulates and explains.
- [ ] Hint expands and collapses, without revealing the exact answer.
- [ ] Use keyboard Enter to submit an answer, Tab to move between controls.
- [ ] Refresh mid-session; progress and the same question resume.
- [ ] Complete ten questions; result score is correct, including on final answer.
- [ ] Round stats show only **completed** sessions; abandoned rounds do not count.
- [ ] Try all four operations and all three difficulties; division gives only whole numbers, subtraction no negatives.
- [ ] Start another round; database stats increase accurately after completing it.
- [ ] Reload after completing; completed result remains in this browser session.

## Negative and privacy cases
- [ ] Try a decimal/letters/blank; no answer is submitted.
- [ ] Double-click Check or Next; score increments at most once.
- [ ] Attempt `POST api.php?action=answer` without CSRF; expect HTTP 419.
- [ ] Attempt POST with an unsupported skill; expect HTTP 422.
- [ ] Open an incognito window; stats begin at 0, separate from normal browser.
- [ ] Browser DevTools Network: no personal details or correct answer supplied before submission.
- [ ] Inspect SQL: one attempt per answered question; answer values and session records match.
- [ ] Browser console: no errors during a normal round.

## Deployment readiness (not part of the initial local milestone)
- [ ] PHP files in `src/`, `tests/`, `.env` and `config.local.php` cannot be fetched from public URL.
- [ ] Public site uses HTTPS and secure cookies; no phpMyAdmin exposed to the internet.
- [ ] Retention/deletion implemented and checked, rate limiting enabled, accessibility and child privacy review done.

---

# Addendum — M2.1/M2.1.1 automated coverage (28 December 2026)

The following items from the checklist above are now covered by the
automated suites (run `bash scripts/test.sh`; staging runs
`bash scripts/smoke.sh https://<host>` instead — the destructive test
suite must NEVER run against staging/production):

- Round start/answer/next/complete; wrong first answer persistence;
  double-click Check/Next scoring at most once (DB + HTTP).
- POST without CSRF → 419; unsupported skill → 422; decimal/letters →
  rejected without submission; one attempt per answered question (SQL
  unique constraint).
- Incognito/browser isolation; refresh mid-session; session loss keeps
  DB stats.
- Deployment hardening: src/tests/bin/database/docs/.git/.env all 403
  via the root .htaccess, verified by scripts/smoke.sh and the CI
  apache-smoke job.

Still manual: browser accessibility (keyboard-only, screen reader,
200% zoom, contrast), staging migration/round-trip verification
(M2.2 acceptance), and the privacy/child-welfare review.
