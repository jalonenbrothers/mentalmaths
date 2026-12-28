# M2.3 proposal — privacy, retention, security, accessibility (pre-implementation)

Per the M2.2 review: implementation begins after successful staging
sign-off. Architecture unchanged: no frameworks, vanilla HTML/CSS/JS,
generated/untracked Docker arrangement. Accounts, gamification and PWA
stay deferred. Four reviewable PRs, each small, independently testable
and independently deployable:

## PR D — Retention and deletion controls (data layer)
- `bin/prune.php` + `scripts/prune-<host>.sh`: delete guest profiles
  (and cascading rounds/questions/attempts) idle beyond the retention
  window; safe by default (`--dry-run` first-class, `--force` required
  to write); shared-hosting cron compatible.
- `POST api.php?action=forget` (CSRF-protected): self-service "clear my
  data" for the current guest — deletes the guest profile and all its
  data, resets the cookie, confirms on screen. Child-appropriate wording.
- Configurable retention window (default 90 days, matches the guest
  cookie) with the value shown on the privacy page.
- Tests: prune dry-run/writes with age-boundary cases; forget endpoint
  over HTTP incl. cookie reset and isolation; completed-history check.

## PR E — Rate limiting and session security (hardening)
- DB-backed per-guest + per-IP rate limits on the mutating endpoints
  (start/answer/next/forget) with generous child-typing-friendly
  thresholds (e.g. answer: 30/min), HTTP 429 + Retry-After, no lockout
  of normal play; `whodoyoutrust`-style simple limiter, no framework.
- Session hardening: explicit cookie params (HttpOnly, SameSite=Lax,
  Secure when HTTPS), session id regeneration on guest bootstrap,
  tighter session idle timeout; verify with the apache-smoke job.
- Tests: limiter unit + HTTP 429 behaviour + normal-play-never-limited;
  cookie attribute assertions.

## PR F — Accessibility (WCAG 2.2 AA)
- Audit + fixes: keyboard-only full flow (tab order, focus visibility,
  no keyboard traps), aria-live for feedback/question changes, form
  labels + error announcements, contrast pass, reduced-motion support,
  touch targets, 2.5.8 target size minimums.
- Child-appropriate readability: plain language, large type scale.
- Tests: what is automatable (labels, roles, contrast values) in the
  PHPUnit suite; documented manual checklist for the rest.

## PR G — Child-appropriate privacy notice
- `/privacy` page: plain-language, child-readable ("what we keep, why,
  how to delete it"), linked from the home footer; honest statement of
  anonymous local practice data + retention window + forget control.
- Records the documented risk assessment placeholder required by the
  development plan before any public children's service (explicitly not
  legal certification; UK ICO Children's code referenced).
- Tests: page reachable, renders, links work, non-destructive.

## Sequencing
D → E → F → G; D and E touch the API, F and G are frontend/content.
Each PR: native + integration tests, CI all three jobs, browser QA
evidence on the dev Apache, honest reporting of anything not covered.

## Out of scope (deferred, unchanged)
Accounts, gamification (XP/streaks), PWA/offline — deferred until after
M2.3, ahead of the educational milestone (structured skills, guided
methods, adaptive practice).
