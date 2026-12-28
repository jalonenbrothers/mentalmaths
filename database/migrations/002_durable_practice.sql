-- 002_durable_practice.sql — M2.2 durable practice state (forward-only).
--
-- The database becomes authoritative for the current question, answer
-- and progress; the PHP session keeps CSRF/security only.
--
-- Legacy handling (required by the M2.2 handoff): any 'active' session
-- created before this migration has no durable practice_questions rows
-- and cannot be resumed under the new model — it is explicitly marked
-- 'abandoned' further below (AFTER the column exists), preserving its
-- history. Completed sessions and attempts are untouched.

CREATE TABLE IF NOT EXISTS practice_questions (
    question_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    session_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    question_no SMALLINT UNSIGNED NOT NULL,
    left_operand INT NOT NULL,
    operator_symbol VARCHAR(1) NOT NULL,
    right_operand INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_session_question_no (session_id, question_no),
    CONSTRAINT fk_questions_session FOREIGN KEY (session_id)
        REFERENCES practice_sessions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Latent M2.1 bug surfaced by the durable tests: skill is VARCHAR(12)
-- but 'multiplication' (ProblemGenerator::SKILLS) is 14 characters, so a
-- multiplication round could never be persisted in strict mode. Widened
-- here rather than editing 001 (forward-only).
ALTER TABLE practice_sessions
    MODIFY COLUMN skill VARCHAR(20) NOT NULL,
    ADD COLUMN current_question_no SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    ADD COLUMN last_activity_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ADD COLUMN abandoned_at TIMESTAMP NULL,
    ADD INDEX idx_profile_active (profile_id, status);

-- Design notes (see also docs/M2_1_REVIEW_AND_M2_2_DEVELOPER_HANDOFF.md §3.2):
-- * attempts rows are preserved as-is and intentionally get NO foreign key
--   to practice_questions: pre-002 attempts (the M2.1 upgrade) reference
--   questions that were never persisted durably, so an FK would require a
--   lossy backfill. The canonical join for durable rounds remains
--   attempts (session_id, question_no) <-> practice_questions
--   (session_id, question_no); revisit an explicit question_id column on
--   attempts only if a future feature needs per-attempt question linkage
--   for legacy rows.
-- * The correct answer is NOT stored: it is derived from the immutable
--   operands (left_operand, operator_symbol, right_operand) — one canonical
--   source of truth.
-- * idx_profile_active serves the GET-state lookup (profile + status);
--   the existing idx_profile_finished and the attempts unique key are kept.

-- RELEASE COORDINATION (B + C): the legacy-abandon UPDATE above runs
-- once, at migration time. Between deploying this migration (PR B) and
-- the new service (PR C), the OLD service can still create non-durable
-- 'active' rounds (no practice_questions rows). Deploy B and C together,
-- or reconcile interim rows at cutover before switching the service:
--   UPDATE practice_sessions SET status='abandoned', abandoned_at=CURRENT_TIMESTAMP
--    WHERE status='active'
--      AND id NOT IN (SELECT session_id FROM practice_questions);
-- (the PR C service also refuses to resume rounds without durable
-- questions, as a second line of defence).

-- Legacy active rounds: explicitly abandoned, never fabricated into
-- durable questions, never resumable. Runs after the ALTER because it
-- writes the abandoned_at column that ALTER adds.
UPDATE practice_sessions
   SET status = 'abandoned',
       abandoned_at = CURRENT_TIMESTAMP
 WHERE status = 'active';
