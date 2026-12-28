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

    public const ANSWER_SCORED = 'scored';
    public const ANSWER_DUPLICATE = 'duplicate';
    public const ANSWER_STALE = 'stale';

    /**
     * Grade the stored question under a session-row lock, exactly once.
     *
     * Returns one of:
     *  - ['outcome' => ANSWER_SCORED, 'problem' => Problem, 'correct' => bool]
     *    — attempt inserted, score updated (completed on the final question)
     *  - ['outcome' => ANSWER_DUPLICATE, 'problem' => Problem, 'correct' => bool]
     *    — identical retry of an already-answered question: no writes at all,
     *    the original attempt stays authoritative
     *  - ['outcome' => ANSWER_STALE]
     *    — the question does not match the round's current position, the
     *    round is not active, or the caller does not own it.
     *
     * @return array{outcome:string, problem:?Problem, correct:?bool}
     */
    public function answerQuestion(string $sessionId, int $profileId, int $questionNo, int $submitted): array;

    /**
     * Persist question (questionNo) once. Idempotent: if it already
     * exists (e.g. a lost-response retry of `next`), the existing
     * question is returned and nothing is written. Returns null when
     * the round is not active, not owned, or the caller's position does
     * not immediately precede the requested question.
     */
    public function ensureQuestion(string $sessionId, int $profileId, int $questionNo, Problem $generated): ?Problem;

    /** Aggregate stats for a guest (completed sessions only). @return array{sessions:int,correct:int,questions:int,accuracy:int} */
    public function stats(int $profileId): array;
}
