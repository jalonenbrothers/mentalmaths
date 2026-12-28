<?php
declare(strict_types=1);

namespace App\Contracts;

use App\Math\Problem;

/**
 * Database-authoritative round storage (M2.2). Every mutation locks the
 * relevant session row (SELECT ... FOR UPDATE), performs all writes in
 * one transaction, and derives its response from durable state — so a
 * crash before commit leaves the question answerable, and a retry after
 * commit returns the same result without duplicating writes.
 *
 * Ownership is always enforced through profile_id; question identity is
 * an opaque (session_id, question_no) pair, never an authorisation token.
 */
interface DurablePracticeRepository
{
    /**
     * Explicitly abandon a round under its session-row lock. Used by the
     * deployment cutover fail-safe for legacy non-durable rounds (created
     * by the old service after migration 002): their history and attempts
     * are PRESERVED; only the active status is retired. Returns true when
     * the round was active and owned by the guest and has now been
     * abandoned; false when there was nothing to abandon (not active, not
     * owned, or already abandoned).
     */
    public function abandonRound(string $sessionId, int $profileId): bool;

    /**
     * Atomically: lock the guest row, abandon any currently active round
     * for this guest, create a new round, and persist its first question.
     * Prevents two concurrent starts from producing two active rounds.
     */
    public function startRound(string $sessionId, int $profileId, string $skill, string $difficulty, int $total, Problem $firstQuestion): void;

    /** @return array<string,mixed>|null the guest's active round, or null */
    public function findActiveRound(int $profileId): ?array;

    /** @return array<string,mixed>|null the guest's latest completed round with its attempts, or null */
    public function findCompletedRound(int $profileId): ?array;

    /** The immutable persisted question, or null if it does not exist. */
    public function question(string $sessionId, int $questionNo): ?Problem;

    /**
     * The persisted question WITH its opaque identity, for read/state
     * responses: ['question_id' => string, 'question_no' => int,
     * 'problem' => Problem]. Null when it does not exist.
     *
     * @return array{question_id:string, question_no:int, problem:Problem}|null
     */
    public function questionWithIdentity(string $sessionId, int $questionNo): ?array;

    /**
     * Reverse lookup for API mutations: which question number does this
     * opaque question_id belong to within the round? Null when the
     * identity does not exist in that round. This is how the API accepts
     * client-supplied identities without trusting positions.
     */
    public function questionNoFor(string $sessionId, string $questionId): ?int;

    /**
     * The committed attempt for one question, for state/feedback views:
     * ['submitted_answer' => int, 'is_correct' => bool], or null when the
     * question has not been answered yet.
     *
     * @return array{submitted_answer:int, is_correct:bool}|null
     */
    public function attemptFor(string $sessionId, int $questionNo): ?array;

    public const ANSWER_SCORED = 'scored';
    public const ANSWER_DUPLICATE = 'duplicate';
    public const ANSWER_CONFLICT = 'conflict';
    public const ANSWER_STALE = 'stale';

    /**
     * Grade the stored question under a session-row lock, exactly once.
     *
     * Returns one of:
     *  - ['outcome' => ANSWER_SCORED, 'problem' => Problem, 'correct' => bool]
     *    — attempt inserted, score updated (completed on the final question)
     *  - ['outcome' => ANSWER_DUPLICATE, 'problem' => Problem, 'correct' => bool]
     *    — IDENTICAL retry (same submitted answer) of an already-answered
     *    question, including the final question after the round completed:
     *    the committed attempt/feedback is recovered, zero writes
     *  - ['outcome' => ANSWER_CONFLICT, 'problem' => Problem, 'correct' => bool]
     *    — a DIFFERENT answer for an already-answered question: rejected,
     *    the original attempt and score stay authoritative
     *  - ['outcome' => ANSWER_STALE]
     *    — the question does not match the round's current position, the
     *    round is not active (and not a final-answer replay), the caller
     *    does not own it, or the provided question identity does not match.
     *
     * When $questionId is provided it must equal the persisted opaque
     * identity of that question (validated under the same lock) — this is
     * how PR C requires the exact question identity on every mutation.
     *
     * @return array{outcome:string, problem:?Problem, correct:?bool}
     */
    public function answerQuestion(string $sessionId, int $profileId, int $questionNo, int $submitted, ?string $questionId = null): array;

    /**
     * Persist question (questionNo) once. Idempotent: if it already
     * exists (e.g. a lost-response retry of `next`), the existing
     * question is returned and nothing is written. Returns null when
     * the round is not active, not owned, or the caller's position does
     * not immediately precede the requested question.
     */
    public function ensureQuestion(string $sessionId, int $profileId, int $questionNo, Problem $generated, ?string $questionId = null): ?Problem;

    /** Aggregate stats for a guest (completed sessions only). @return array{sessions:int,correct:int,questions:int,accuracy:int} */
    public function stats(int $profileId): array;
}
