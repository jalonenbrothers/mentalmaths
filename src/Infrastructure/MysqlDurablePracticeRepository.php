<?php
declare(strict_types=1);

namespace App\Infrastructure;

use App\Contracts\DurablePracticeRepository;
use App\Math\Problem;
use PDO;
use RuntimeException;
use Throwable;

/**
 * MariaDB implementation of the durable (M2.2) round storage.
 *
 * Concurrency model: every mutation opens a transaction and takes a
 * row lock on the session (or guest) it mutates before deciding
 * anything, performs all related writes, then commits. Two tabs, two
 * processes or a retry after a lost response therefore serialise on
 * the same rows and can never double-score or create two active rounds
 * for one guest.
 */
final class MysqlDurablePracticeRepository implements DurablePracticeRepository
{
    public function __construct(private readonly PDO $pdo)
    {
        // DDL auto-commits taught us this lesson once already: never let a
        // partially-executed file silently continue. All repository work
        // here is DML and genuinely transactional.
    }

    public function abandonRound(string $sessionId, int $profileId): bool
    {
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('SELECT * FROM practice_sessions WHERE id = ? FOR UPDATE');
            $stmt->execute([$sessionId]);
            $round = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($round === false || (int) $round['profile_id'] !== $profileId || $round['status'] !== 'active') {
                $this->pdo->commit();
                return false;
            }
            $update = $this->pdo->prepare("UPDATE practice_sessions SET status = 'abandoned', abandoned_at = CURRENT_TIMESTAMP WHERE id = ?");
            $update->execute([$sessionId]);
            $this->pdo->commit();
            return true;
        } catch (Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    public function startRound(string $sessionId, int $profileId, string $skill, string $difficulty, int $total, Problem $firstQuestion): void
    {
        $this->pdo->beginTransaction();
        try {
            // Serialize round creation per guest: the profile-row lock means
            // a concurrent start waits, sees this round, and abandons it —
            // never two active rounds for one guest.
            $lock = $this->pdo->prepare('SELECT id FROM guest_profiles WHERE id = ? FOR UPDATE');
            $lock->execute([$profileId]);
            if ($lock->fetchColumn() === false) {
                throw new RuntimeException('Guest profile not found.');
            }
            $abandon = $this->pdo->prepare("UPDATE practice_sessions SET status = 'abandoned', abandoned_at = CURRENT_TIMESTAMP WHERE profile_id = ? AND status = 'active'");
            $abandon->execute([$profileId]);
            $insert = $this->pdo->prepare('INSERT INTO practice_sessions (id, profile_id, skill, difficulty, total_questions, current_question_no, last_activity_at) VALUES (?, ?, ?, ?, ?, 1, CURRENT_TIMESTAMP)');
            $insert->execute([$sessionId, $profileId, $skill, $difficulty, $total]);
            $q = $this->pdo->prepare('INSERT INTO practice_questions (question_id, session_id, question_no, left_operand, operator_symbol, right_operand) VALUES (?, ?, 1, ?, ?, ?)');
            $q->execute([$this->newQuestionId(), $sessionId, $firstQuestion->left, $firstQuestion->operator, $firstQuestion->right]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    public function findActiveRound(int $profileId): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM practice_sessions WHERE profile_id = ? AND status = 'active' ORDER BY started_at DESC, id DESC LIMIT 1");
        $stmt->execute([$profileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public function findCompletedRound(int $profileId): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM practice_sessions WHERE profile_id = ? AND status = 'completed' ORDER BY finished_at DESC, id DESC LIMIT 1");
        $stmt->execute([$profileId]);
        $round = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($round === false) {
            return null;
        }
        $attempts = $this->pdo->prepare('SELECT question_no, is_correct, submitted_answer, correct_answer FROM attempts WHERE session_id = ? ORDER BY question_no');
        $attempts->execute([$round['id']]);
        $round['attempts'] = $attempts->fetchAll(PDO::FETCH_ASSOC);
        return $round;
    }

    public function question(string $sessionId, int $questionNo): ?Problem
    {
        $q = $this->questionWithIdentity($sessionId, $questionNo);
        return $q === null ? null : $q['problem'];
    }

    public function questionWithIdentity(string $sessionId, int $questionNo): ?array
    {
        $stmt = $this->pdo->prepare('SELECT question_id, left_operand, operator_symbol, right_operand FROM practice_questions WHERE session_id = ? AND question_no = ?');
        $stmt->execute([$sessionId, $questionNo]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        return [
            'question_id' => (string) $row['question_id'],
            'question_no' => $questionNo,
            'problem' => Problem::fromArray([
                'left' => (int) $row['left_operand'],
                'operator' => (string) $row['operator_symbol'],
                'right' => (int) $row['right_operand'],
            ]),
        ];
    }

    public function questionNoFor(string $sessionId, string $questionId): ?int
    {
        $stmt = $this->pdo->prepare('SELECT question_no FROM practice_questions WHERE session_id = ? AND question_id = ?');
        $stmt->execute([$sessionId, $questionId]);
        $no = $stmt->fetchColumn();
        return $no === false ? null : (int) $no;
    }

    public function attemptFor(string $sessionId, int $questionNo): ?array
    {
        $stmt = $this->pdo->prepare('SELECT submitted_answer, is_correct FROM attempts WHERE session_id = ? AND question_no = ?');
        $stmt->execute([$sessionId, $questionNo]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : [
            'submitted_answer' => (int) $row['submitted_answer'],
            'is_correct' => (bool) $row['is_correct'],
        ];
    }

    public function answerQuestion(string $sessionId, int $profileId, int $questionNo, int $submitted, ?string $questionId = null): array
    {
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('SELECT * FROM practice_sessions WHERE id = ? FOR UPDATE');
            $stmt->execute([$sessionId]);
            $round = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($round === false || (int) $round['profile_id'] !== $profileId) {
                $this->pdo->commit();
                return ['outcome' => self::ANSWER_STALE, 'problem' => null, 'correct' => null];
            }

            // Identity check under the same lock: PR C requires the exact
            // persisted question identity on every mutation.
            $stored = $this->questionWithIdentity($sessionId, $questionNo);
            if ($stored === null) {
                $this->pdo->commit();
                return ['outcome' => self::ANSWER_STALE, 'problem' => null, 'correct' => null];
            }
            if ($questionId !== null && !hash_equals($stored['question_id'], $questionId)) {
                $this->pdo->commit();
                return ['outcome' => self::ANSWER_STALE, 'problem' => null, 'correct' => null];
            }
            $problem = $stored['problem'];
            $correct = $problem->answer() === $submitted;

            $isActive = $round['status'] === 'active' && (int) $round['current_question_no'] === $questionNo;
            // Completed-round final-answer replay: a lost final response is
            // recoverable when the submitted answer matches the committed
            // one — identical feedback, zero writes.
            $isFinalReplay = $round['status'] === 'completed'
                && (int) $round['current_question_no'] === $questionNo
                && (int) $round['total_questions'] === $questionNo;
            if (!$isActive && !$isFinalReplay) {
                $this->pdo->commit();
                return ['outcome' => self::ANSWER_STALE, 'problem' => null, 'correct' => null];
            }

            // Exactly-once: the attempts unique key (session_id, question_no)
            // plus this explicit check make retries no-op reads. An IDENTICAL
            // submission recovers the committed feedback (duplicate); a
            // DIFFERENT submission is a conflict — the original attempt and
            // score always stay authoritative.
            $existing = $this->pdo->prepare('SELECT is_correct, submitted_answer FROM attempts WHERE session_id = ? AND question_no = ?');
            $existing->execute([$sessionId, $questionNo]);
            $attempt = $existing->fetch(PDO::FETCH_ASSOC);
            if ($attempt !== false) {
                $this->pdo->commit();
                $same = (int) $attempt['submitted_answer'] === $submitted;
                return [
                    'outcome' => $same ? self::ANSWER_DUPLICATE : self::ANSWER_CONFLICT,
                    'problem' => $problem,
                    'correct' => (bool) $attempt['is_correct'],
                ];
            }

            $final = $questionNo === (int) $round['total_questions'];
            $attempt = $this->pdo->prepare('INSERT INTO attempts (session_id, question_no, operator_symbol, left_operand, right_operand, submitted_answer, correct_answer, is_correct) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $attempt->execute([$sessionId, $questionNo, $problem->operator, $problem->left, $problem->right, $submitted, $problem->answer(), (int) $correct]);
            $update = $this->pdo->prepare('UPDATE practice_sessions SET correct_count = correct_count + ?, current_question_no = ?, last_activity_at = CURRENT_TIMESTAMP, status = ?, finished_at = CASE WHEN ? = 1 THEN CURRENT_TIMESTAMP ELSE finished_at END WHERE id = ?');
            $update->execute([(int) $correct, $questionNo, $final ? 'completed' : 'active', (int) $final, $sessionId]);
            $this->pdo->commit();
            return ['outcome' => self::ANSWER_SCORED, 'problem' => $problem, 'correct' => $correct];
        } catch (Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    public function ensureQuestion(string $sessionId, int $profileId, int $questionNo, Problem $generated, ?string $questionId = null): ?Problem
    {
        // $questionId, when provided, identifies the question the caller is
        // coming FROM (the answered one at questionNo-1, per the handoff's
        // `next {question_id}` contract). Identities are immutable, so this
        // read needs no lock; the positional/answered checks below run under
        // the session-row lock.
        if ($questionId !== null) {
            $from = $this->questionWithIdentity($sessionId, $questionNo - 1);
            if ($from === null || !hash_equals($from['question_id'], $questionId)) {
                return null;
            }
        }
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('SELECT * FROM practice_sessions WHERE id = ? FOR UPDATE');
            $stmt->execute([$sessionId]);
            $round = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($round === false
                || (int) $round['profile_id'] !== $profileId
                || $round['status'] !== 'active') {
                $this->pdo->commit();
                return null;
            }
            $current = (int) $round['current_question_no'];
            if ($current !== $questionNo - 1 && $current !== $questionNo) {
                // Not the immediately preceding position, and not an
                // idempotent retry of an already-advanced `next`.
                $this->pdo->commit();
                return null;
            }
            if ($current === $questionNo - 1) {
                // The handoff invariant: `next` requires the current
                // question to be ANSWERED (an attempt exists), not merely
                // displayed.
                $answered = $this->pdo->prepare('SELECT 1 FROM attempts WHERE session_id = ? AND question_no = ?');
                $answered->execute([$sessionId, $current]);
                if ($answered->fetchColumn() === false) {
                    $this->pdo->commit();
                    return null;
                }
            }
            // Idempotent `next`: a lost-response retry returns the already
            // persisted question instead of generating another.
            $existing = $this->question($sessionId, $questionNo);
            if ($existing !== null) {
                $this->pdo->commit();
                return $existing;
            }
            $insert = $this->pdo->prepare('INSERT INTO practice_questions (question_id, session_id, question_no, left_operand, operator_symbol, right_operand) VALUES (?, ?, ?, ?, ?, ?)');
            $insert->execute([$this->newQuestionId(), $sessionId, $questionNo, $generated->left, $generated->operator, $generated->right]);
            $update = $this->pdo->prepare('UPDATE practice_sessions SET current_question_no = ?, last_activity_at = CURRENT_TIMESTAMP WHERE id = ?');
            $update->execute([$questionNo, $sessionId]);
            $this->pdo->commit();
            return $generated;
        } catch (Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    public function stats(int $profileId): array
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) AS sessions, COALESCE(SUM(correct_count), 0) AS correct, COALESCE(SUM(total_questions), 0) AS questions FROM practice_sessions WHERE profile_id = ? AND status = 'completed'");
        $stmt->execute([$profileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $questions = (int) $row['questions'];
        return [
            'sessions' => (int) $row['sessions'],
            'correct' => (int) $row['correct'],
            'questions' => $questions,
            'accuracy' => $questions > 0 ? (int) round(((int) $row['correct']) * 100 / $questions) : 0,
        ];
    }

    private function rollback(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    private function newQuestionId(): string
    {
        return bin2hex(random_bytes(16));
    }
}
