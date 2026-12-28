# Mental Maths Lab — Development Plan and Product Specification

**Revision:** 0.2 — 19 November 2026  
**Product:** Browser-based, child-friendly mental maths practice (roughly ages 9–10 and older)  
**Stack:** PHP 8.4 + Apache + MariaDB/MySQL + plain modern JavaScript + CSS. Libraries allowed when they solve a genuine need. No JS framework. No runtime Composer packages in the starter.  
**Architecture:** Modular monolith, PHP OOP domain services, a simple JSON API, MySQL persistence, progressively enhanced web UI.  
**Status:** Milestone 1 initial implementation supplied. It requires a Docker-backed run and integration testing before any public release.

## 1. What the supplied source covers — and how this plan improves it

The uploaded document starts with the final offline checklist in Phase 9, then includes push notifications, mobile UI, app store preparation, QA, deployment, maintenance and project-management guidelines. It mentions problem-generation algorithms, answer checking, confidence scores, XP, levels, achievements, daily practice, skill builder and analytics. It **does not include the earlier Phases 1–8** or a complete specification of the learning engine; the domain requirements below are therefore a proposed, web-first elaboration rather than a claim about earlier source content.

Keep from the source: extensive automated tests, accessibility, multiple screen sizes, small daily sessions, progress analytics, security, maintenance, and a testable definition of done. Change from the source: test at every milestone rather than after all features; avoid mandatory native apps, mobile app stores, FCM/APNs, complex infrastructure, JWT, Redis and 10,000-concurrent-user load tests for a small website. Move offline, push and social/community functionality behind separate, explicit product decisions.

**Principal product improvement:** Emphasise understanding *why an answer works*, not just speed and points. Encourage children to choose a level, learn a technique, try it themselves, then practise the same skill and see improvement. Avoid punitive streaks, countdown anxiety or competitive leaderboards in the core experience.

## 2. User groups and product philosophy

| Audience | Primary need | Design response |
| --- | --- | --- |
| 9–10-year-old learner | Quick, interesting, low-stakes exercises | Ten-question sessions, clear instructions, large controls, warm feedback, hints |
| Older child / teen | More challenging arithmetic and visible improvement | Higher level, more operations, later fractions/percentages, progress by skill |
| Adult learner | Useful practice without childish branding | Clean visual treatment, flexible settings, no cartoon dependency |
| Parent / educator (later) | View skills and support practice | Optional private linked accounts/consent, simple reports, no public data |

### Non-negotiable UX guidelines

- No login required for normal practice; private pseudonymous progress is allowed, but avoid collecting names, date of birth, school or location.
- Default to **untimed mode**. A personal time challenge can be opt-in later and must never block learning.
- Explain mistakes neutrally. Give learners opportunities to revisit relevant concepts rather than declaring failure.
- One main task per screen; progress indicator, current question, input, hint and next button.
- Keyboard-first as well as touch-first; logical focus, visible focus ring, appropriate labels and live regions. Use WCAG 2.2 AA as the target for later accessibility testing.
- No addictive pressure mechanics or commercial targeting of children; if monetisation is ever considered, evaluate privacy, advertising and child welfare first.

## 3. Product modes and roadmap

| Mode | Purpose | Priority | First implementation |
| --- | --- | --- | --- |
| **Quick Practice** | 10 untimed questions in one or mixed operations | P0 | Included |
| **Learn a Trick** | Interactive explanation of one arithmetic strategy followed by guided examples | P1 | Not yet |
| **Skill Builder** | A sequence targeting one specific weakness (e.g. bridging ten, tables of 7) | P1 | Not yet |
| **Daily Challenge** | Short varied practice that can be completed any day, without penalty | P1 | Not yet |
| **Mistake Review** | Revisit previously missed questions with spacing | P1 | Not yet |
| **Free Play** | Learner selects mode, level, length and timer preference | P2 | Partially via P0 settings |
| **Goal-based Lessons** | Short course from building blocks to mixed questions | P2 | Not yet |
| **Head-to-head / class challenge** | Shared group tasks under adult control | P3, separate safety review | Not yet |

### Teaching content ladder (a suggested structure, not a curriculum certification)

**Foundation:** place value; number bonds; complements to 10/100; addition/subtraction, one- and two-digit facts; tables 2, 5, 10; doubled/halved values.  
**Fluency:** bridging tens; regrouping; multiplication tables 3–12; division fact families; two-step mental calculations; estimating/checking.  
**Stretch:** three-digit calculations, multiplying by teens, dividing multiples, decimals, fractions, percentages and short word problems. These need new generators and worked explanation modules, not just larger random inputs.

A skill must have its own constraints, generation logic, hint templates, explanation examples, tests and measurable mastery criteria. Avoid assigning “hard” simply by raising numbers indiscriminately.

## 4. Architecture choices

### 4.1 Minimal modular monolith

```text
Browser (semantic HTML + CSS + ES modules/plain JavaScript)
    |
    | same-origin JSON API, session cookie + CSRF token
    v
Apache / PHP entrypoints (public/)
    |
    +-- Request / validation layer        (src/Http)
    +-- Practice orchestration            (src/Service)
    +-- Mathematical problem domain       (src/Math)
    +-- Persistence interface             (src/Contracts)
    +-- MySQL/PDO repository              (src/Infrastructure)
    |
    v
MariaDB / MySQL
```

Use session cookies rather than JWT for this same-origin web application. Use PDO prepared statements and explicit repository interfaces. Keep all mathematics, strategies and correctness checking server-side. Avoid server-rendering entire screens as HTML fragments from API responses; return small JSON states and let plain JS update semantic HTML.

**PHP guidelines:** `declare(strict_types=1)`; PSR-12-style formatting, simple namespace/autoload mapping, typed classes, pure functions in domain classes, constructor injection for dependencies, small interfaces at boundaries, no global state in domain calculations. Move the initial PHP-session array behind a session-store interface when expanding to course/multi-device features. Use Composer only when introducing a package that earns its overhead (PHPUnit is a good dev-only first candidate).

**JavaScript guidelines:** no framework, no bundler needed; small dedicated modules once the UI grows (api client, state/view router, accessibility helpers, exercise views). Delegate events and escape via `textContent`. No inline scripts; restrictive Content Security Policy. The starter uses a single script on purpose.

### 4.2 Data model

**Already in SQL**

- `guest_profiles` — random browser token is hashed in the database, timestamps; no email/name.
- `practice_sessions` — the 10-question round, skill, level, totals, status.
- `attempts` — per-question operands, submitted answer, correct answer and correctness. One unique row per session/question.

**Add when justified**

- `skills` and `skill_prerequisites` — tagged learning objectives and dependency graph.
- `lessons` and `lesson_steps` — versioned educational content with explanations and answer types.
- `skill_mastery` — rolling performance per learner/skill with evidence count and next review date.
- `review_queue` — spaced repetition items based on missed concepts, not raw duplicate questions.
- `achievements` / `learner_achievements` — optional privately visible accomplishments.
- `registered_accounts`, `account_links`, `parent_consents` — only after legal/privacy and account recovery design.
- `deletion_requests` / retention jobs — data lifecycle and accountability.

Store a content/generator version for future repeatability of analytics. Introduce SQL migrations (not schema-only init scripts) at Milestone 2. Keep indexes for `profile_id`, `session_id`, `skill` and timestamps proportionate to actual query patterns.

### 4.3 API contract (starter)

| Path | Method | Input | Output |
| --- | --- | --- | --- |
| `/api.php?action=state` | GET | None | Current game and aggregate stats |
| `/api.php?action=start` | POST | `{ "skill": "mixed", "difficulty": "starter" }` | New game and stats |
| `/api.php?action=answer` | POST | `{ "answer": 42 }` | Correctness, worked explanation, game and stats |
| `/api.php?action=next` | POST | `{}` | Next question, game and stats |
| `/health.php` | GET | None | `{"status":"ok"}` or 503 |

POST actions need `X-CSRF-Token` from the page metadata. No raw correct answer is sent before submission. Duplicate answers must not award another point. Expected errors: 400 invalid JSON, 405 method, 409 invalid game state, 419 invalid CSRF, 422 invalid answer/mode, 500 internal failure. The API shape deliberately avoids a router or rewrite dependency for the first milestone; later add conventional `/api/v1/...` routes if they improve client needs.

## 5. Step-by-step implementation backlog and acceptance gates

Each milestone is a separately deployable vertical slice, with TDD first, small source edits, a browser verification script, and updated README/documentation. The table gives a recommended implementation order, not a fixed calendar.

### Milestone 0 — Repository, local infrastructure, guardrails (INCLUDED)

**Tasks**

1. Create `public/` docroot, `src/` classes, `tests/`, `database/`, `docker/`, `docs/` and Git ignores.
2. Configure PHP 8.4 Apache container, MariaDB health check, phpMyAdmin and a named persistent database volume.
3. Configure a **private** app config outside webroot; local Docker `.env` is ignored by Git.
4. Establish a simple PSR-4-style autoloader and `PDO` connection helper.
5. Create source formatting and lint checks in CI; pass zero-dependency unit tests.
6. Write a developer README and a manual setup/test checklist.

**Accept when:** `docker compose up -d --build`, home page, `/health.php`, phpMyAdmin and unit tests all work. Confirm Apache serves `public/`, not repository root. Keep ports bound to localhost.

### Milestone 1 — Runnable Quick Practice vertical slice (INCLUDED)

**Tasks**

1. Write failing tests for mathematical correctness and mode/level bounds.
2. Implement immutable `Problem` objects and `ProblemGenerator`.
3. Provide accurate answers with 4 operators; subtraction never negative and division always whole-number.
4. Add explainers/hints, making them discoverable without spoiling questions.
5. Build 10-question game lifecycle: start → answer → feedback → next → final score.
6. Introduce repository interface, MySQL persistence, an anonymous cookie-based guest identifier and summary counters.
7. Wire HTML, responsive CSS, accessible forms and Fetch API requests; reject duplicate scoring.
8. Add basic CSRF/session security headers and a generic public-error message.
9. Test refresh mid-round and private/incognito session isolation; verify DB records with phpMyAdmin.

**Accept when:** All 8 included tests pass; a child can complete a round without instructions; answers and explanations are correct; scored attempts persist in DB; double submissions cannot inflate score. See README for manual scenarios.

### Milestone 2 — Technical hardening & testable contracts (NEXT)

**TDD tasks**

1. Add PHPUnit as a **dev-only** Composer dependency, or expand the native test runner if Composer installation is undesirable.
2. Implement a seeded/random source abstraction for reproducible problem fixtures.
3. Add Docker-backed API integration tests with independent test DB and rollback/cleanup.
4. Cover CSRF failure, invalid JSON, duplicate POST, concurrent tabs, guest cookie continuity, no answer leakage, DB errors and session recovery.
5. Replace `database/init` as the only schema change mechanism with versioned migrations and migrations ledger.
6. Add production rate limiting at app or proxy level, body size limits, audit-safe server logs, request IDs and error monitoring without child activity tracking.
7. Implement deletion/retention policy: anonymised guest data has a defined maximum lifetime; expired guests and their session data are purged safely.
8. Ensure atomic transaction and application state recovery if a request fails between SQL commit and PHP session persistence.
9. Add CI schema bootstrapping and HTTP smoke tests.

**Accept when:** Unit tests and actual MariaDB integration tests run from one documented command; no stale/missing DB state causes a corrupted game; expired data can be purged; no private files reachable by public URL. Target critical arithmetic/business logic coverage at least 90% and the broader codebase about 80%, not as a substitute for meaningful assertions.

### Milestone 3 — Actual maths teaching, not only quizzes

**TDD tasks**

1. Formalise a `Skill` registry: key, learner-facing title, prerequisites, question generator, explanation strategy and difficulty rubric.
2. Add 6 high-impact teaching cards: making 10, number bonds to 100, subtracting in parts, doubling/halving, distributive multiplication, division fact families.
3. Implement Learn a Trick (show → guided example → try alone → brief recap).
4. Introduce a lightweight learning-step renderer using reusable semantic HTML components / JS templates.
5. Add a reviewed content fixture for each strategy with at least 10 example tests and edge cases.
6. Label hints by depth: nudge → strategy → worked example, with learner choice.

**Accept when:** Every introduced explanation is mathematically correct, reviewed for age appropriateness, and users can complete one full guided lesson. The hint system does not automatically reveal the answer.

### Milestone 4 — Skill Builder & sensible adaptation

**TDD tasks**

1. Group questions by concept instead of merely operator and number range.
2. Record evidence by skill: attempts, correctness, whether a hint was used, repeated error categories and recency. Avoid using speed as the sole proxy for ability.
3. Implement a transparent mastery estimate (e.g., smoothed success ratio + sample size + recency), with minimum evidence thresholds. Call it skill *mastery*, not a claim about a learner's self-confidence.
4. Revisit weaker skills, mix previously learned material, prevent repetitive loops and offer manual override.
5. Explain recommendations with child-friendly copy: “Let's try a few more division facts.”
6. Add a `PracticePolicy` interface for skill selection; tests must verify progression and no lock-out after mistakes.

**Accept when:** Same starting evidence yields reproducible recommendation behavior; success increases appropriate challenge; difficulty decreases gently after repeated incorrect answers; a learner can choose another skill at any time.

### Milestone 5 — Progress, feedback and motivation

**Tasks**

1. Build a private progress view: completed rounds, accuracy trend, learned skills, review suggestions.
2. Add “my last round” and “things to revisit,” prioritising learning over leaderboards.
3. Add optional stars/XP for effort and new skills, with diminishing repetitive rewards. Never punish for missing a day.
4. Allow users to hide achievement visuals; add print-friendly parent-friendly summary only with explicit consent.
5. Validate graph calculations with unit tests and 0-record, low-sample and large-record fixtures.

**Accept when:** Charts and numbers match database fixtures exactly and remain understandable without colour alone.

### Milestone 6 — Personalisation and multiple learners (optional accounts)

**Tasks**

1. Add local learner profiles only after a shared-device privacy/access design. Define what is and is not truly private on a shared browser.
2. Add levels of accessibility preferences: reduced motion, larger text, optional sound, high contrast.
3. If genuine multi-device syncing is needed, design private opt-in account creation, parental controls/consent, verified email only when appropriate and a deletion/export process.
4. If accounts are enabled, use PHP password hashing, secure server-side sessions, optional third-party OAuth with maintained library, login throttling, account recovery and data migration from a guest token.

**Accept when:** Existing guest use still works with no registration; opt-in account features do not expose another learner's progress; account deletion clears associated data.

### Milestone 7 — Mobile and accessibility refinements

**Tasks**

1. Test small 320px layouts, landscape, keyboard-only, 200% zoom and large text.
2. Test with NVDA, VoiceOver and TalkBack; audit contrast/focus with axe and Lighthouse.
3. Improve touch controls and numeric keyboards; add on-screen number pad **only if usability tests show a benefit**.
4. Persist in-progress rounds robustly across mobile tab suspension and low connectivity; consider a text-only / print-friendly mode.
5. Add optional sound and haptics *only after opt-in*, with unobtrusive defaults.

**Accept when:** Every important action is keyboard-operable, touch targets are usable and correct/incorrect feedback can be understood without sound or colour.

### Milestone 8 — PWA and offline learning (optional, after online core stabilises)

**Tasks**

1. Add a manifest, icons, a carefully scoped service worker and explicit installation UI only if worthwhile.
2. Cache application shell/static educational content; don't cache authenticated API responses indiscriminately.
3. If offline answers are supported, design versioned client-generated IDs, queue, idempotent sync and server-generated deterministic problem sets.
4. Test offline completion, browser closure, resumption, multiple queued sessions, reconnect, duplicates and conflicts — exactly the scenarios the source plan calls for.
5. Make clear to the learner when progress is safely saved and when it has not yet synced.

**Accept when:** A given offline answer can sync **at most once** and network transitions cannot inflate XP/score or lose saved work. Defer browser push notifications; do not port FCM/APNs sections to a website by default.

### Milestone 9 — Comprehensive quality assurance (continuous, not end-loaded)

**Tasks**

1. Maintain a test pyramid: pure arithmetic tests, service tests, DB/API integration tests, focused E2E flows in Playwright.
2. Perform usability tests with supervised 9–10-year-old participants and older learners; get guardian consent where appropriate.
3. Verify WCAG 2.2 AA with automated and manual assistive-technology checks.
4. Run OWASP ASVS-aligned security review, session/CSRF/XSS/SQL injection tests, dependency audit and safe deployment checks.
5. Benchmark typical single-host LAMP load first (e.g. tens of simultaneous sessions), then scale targets based on measured real usage; don't start with expensive 10,000-user capacity assumptions.
6. Include formal privacy/child-welfare review and plain-language privacy notices before launch.

**Accept when:** Core user journeys pass on Chrome, Firefox, Edge, iOS Safari and Android Chrome; critical accessibility/security issues are resolved, and recovery from DB interruption is known.

### Milestone 10 — Git-driven public demo launch

**Tasks**

1. Clone the repo **outside** webroot and publish only `public/` to a dedicated `public_html` or subdomain document root. Use `scripts/deploy-shared-hosting.sh` or a properly validated Git hook/CI job.
2. Put config and secrets outside webroot, out of Git; check they are not exposed by the web server.
3. Set up HTTPS, production cookies, a restricted DB user, backups and a restore rehearsal.
4. Run migrations in the deployment step; run smoke and API checks, then atomically publish or roll back the release.
5. Add privacy, retention, delete-data guidance, accessibility statement, and parent/teacher information.
6. Run a small private beta and collect anonymous feedback with consent, then resolve highest-severity blockers.

**Accept when:** Secure demo reproducibly deploys on Git push, root has **only** public assets, rollback works, critical error logs are monitored, and all legal/privacy launch checks are signed off.

### Milestone 11 — Optional longer-term extensions

Content library, structured learning courses, problem-of-the-day, tutor voice readout, educator dashboards, passwordless parent-managed accounts, localised languages, carefully moderated classroom collaboration. Keep native app-store packaging, public leaderboards, direct messaging and engagement-push notifications off the default roadmap unless evidence shows real educational benefit and a safety review supports them.

## 6. TDD workflow for each story

1. Define one learner behaviour and its acceptance criteria, including unhappy paths.
2. Write a failing pure PHP test (generator, checker, scoring, explanation) or API test.
3. Implement the minimal OOP code that passes; keep data access out of domain classes.
4. Refactor duplication into a reusable, well-named function/service; don't invent abstractions before they help.
5. Add browser-focused acceptance checks and accessibility checks when UI changes.
6. Run format/lint, unit, integration tests and manual happy/edge paths.
7. Review against `Definition of Done`, update docs and merge a single reviewable change.

### Essential test matrix

| Area | Test cases |
| --- | --- |
| Addition | carries, no carry, upper/lower bounds, both operands order |
| Subtraction | zero difference, no negatives, crossing tens, upper/lower bounds |
| Multiplication | correct table facts, teens, commutativity, decomposition explanation |
| Division | no divide-by-zero, always integral, multiplication inverse, non-trivial divisors |
| Practice lifecycle | start/answer/next/end, double-click, refresh, wrong/invalid answer, abandoned round |
| Identity | separate incognito browser, expired cookie, changed guest token, multiple tabs |
| Storage | rollback if insert/update fails, duplicate attempt uniqueness, accurate aggregate stats |
| Security | CSRF, input size, request method, SQLi, XSS escaping, no secrets exposed |
| Children / accessibility | plain wording, keyboard, screen reader, colour contrast, motion, no forced speed |

**Definition of done:** Behaviour and error cases documented; automated tests green; browser tested locally; no secret in Git; migration written if needed; accessible focus and instructions; privacy impact checked; README and progress backlog updated.

## 6.5 Progress record (28 December 2026)

- **M2.1 delivered:** PHPUnit dev-only; versioned migrations with a
  fail-closed SHA-256 ledger (`bin/migrate.php`); isolated MariaDB
  integration database; DB + HTTP API integration suites (15 tests at
  delivery); CI integration job with a real MariaDB service; regression
  tests for the 419 status-line and MYSQL_ATTR_FOUND_ROWS fixes; tracked
  `scripts/dev-setup.sh` regenerating the deliberately untracked Docker
  dev environment; one-command `scripts/test.sh`.
- **M2.1.1 delivered (corrective pass per the M2.1 review):** destructive
  test-bootstrap guard (naming namespace, reset marker, APP_ENV=testing,
  host allowlist, dedicated admin credentials, `SELECT DATABASE()`
  verification, config.local.php-proof spawned servers; the MM_BASE_URL
  escape hatch removed in favour of non-destructive `scripts/smoke.sh`);
  generated Docker image completeness (Composer, zip/unzip — fresh-clone
  reproduction proven with vendor/ deleted); Apache/mod_php smoke job in
  CI; migration failure markers with a --repair barrier and baseline
  recording for pre-ledger schemas; README/plan/checklist aligned (no
  more database/init or conflicting deployment guidance).
- **M2.2 (next):** durable practice sessions — see the M2.1 review and
  M2.2 developer handoff document for the state machine, migration 002,
  concurrency model and the 20-case acceptance matrix.

## 7. Release gates: what is now true vs what remains unverified

**Completed in supplied code:** modular source layout, PHP/Apache/MariaDB Docker definitions, phpMyAdmin, SQL bootstrap, domain generator, explainers, server-side game lifecycle, anonymous hashed guest token, database repository, responsive frontend, CSRF/session logic, eight unit tests and a CI workflow.

**Verified during this answer:** PHP 8.4 syntax checks and native CLI test suite; see test output. **Not verified here:** the Docker image build, MariaDB-backed browser session, phpMyAdmin login, external hosting/deploy and child accessibility testing (this environment has no running Docker daemon). These are the first hands-on tests for the user.

**Highest-priority next work:** Milestone 2 (integration testing, migrations, error recovery, rate limiting and data retention), followed by educational content/skills. Avoid adding PWA, social or XP features before ensuring the arithmetic lessons are high quality.

## 8. References for later review

- PHP supported releases: https://www.php.net/supported-versions.php
- W3C WCAG 2.2: https://www.w3.org/TR/WCAG22/
- UK ICO Children's code: https://ico.org.uk/for-organisations/uk-gdpr-guidance-and-resources/childrens-information/childrens-code-guidance-and-resources/
- OWASP ASVS: https://owasp.org/www-project-application-security-verification-standard/

This plan is a product/engineering roadmap, not legal certification or a completed compliance audit. Before collecting children's data in a public service, obtain an appropriate privacy/legal review and document the risk assessment.
