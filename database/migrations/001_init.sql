CREATE TABLE IF NOT EXISTS guest_profiles (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_last_seen (last_seen_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS practice_sessions (
    id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    profile_id BIGINT UNSIGNED NOT NULL,
    skill VARCHAR(12) NOT NULL,
    difficulty VARCHAR(12) NOT NULL,
    total_questions SMALLINT UNSIGNED NOT NULL,
    correct_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    status VARCHAR(16) NOT NULL DEFAULT 'active',
    started_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at TIMESTAMP NULL,
    KEY idx_profile_finished (profile_id, status, finished_at),
    CONSTRAINT fk_sessions_profile FOREIGN KEY (profile_id) REFERENCES guest_profiles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS attempts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    session_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    question_no SMALLINT UNSIGNED NOT NULL,
    operator_symbol VARCHAR(1) NOT NULL,
    left_operand INT NOT NULL,
    right_operand INT NOT NULL,
    submitted_answer INT NOT NULL,
    correct_answer INT NOT NULL,
    is_correct TINYINT(1) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_session_question (session_id, question_no),
    CONSTRAINT fk_attempts_session FOREIGN KEY (session_id) REFERENCES practice_sessions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Versioned migration: this file is applied by bin/migrate.php and
-- recorded in the schema_migrations ledger. Do not edit once applied
-- (the ledger checksum will fail closed); add a new migration instead.
