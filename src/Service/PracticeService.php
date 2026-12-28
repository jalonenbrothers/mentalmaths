<?php
declare(strict_types=1);

namespace App\Service;

use App\Contracts\DurablePracticeRepository;
use App\Math\Problem;
use App\Math\ProblemGenerator;
use InvalidArgumentException;
use LogicException;

/**
 * Database-authoritative practice orchestration (M2.2). The PHP session
 * carries CSRF/security state only — every question, answer and score
 * lives in the durable repository, so an interrupted browser, a lost
 * response or a second tab always converges on the same database truth.
 *
 * The browser never receives a hidden correct answer until it submits
 * an answer; the correct value only ever appears inside feedback.
 */
final class PracticeService
{
    private const QUESTIONS = 10;

    public function __construct(
        private readonly DurablePracticeRepository $rounds,
        private readonly ProblemGenerator $generator,
    ) {
    }

    /** Atomically abandon any active round and start a new one with Q1 persisted. */
    public function start(int $profileId, string $skill, string $difficulty): array
    {
        ProblemGenerator::validate($skill, $difficulty);
        $first = $this->generator->generate($skill, $difficulty);
        $this->rounds->startRound(bin2hex(random_bytes(16)), $profileId, $skill, $difficulty, self::QUESTIONS, $first);
        return $this->state($profileId);
    }

    /**
     * Grade the persisted question identified by $questionId, exactly
     * once. Identical retries (including a lost FINAL response on a
     * completed round) recover the committed feedback; a changed answer
     * for an already-answered question is a conflict; anything stale is
     * rejected so a delayed tab can never score against a newer question.
     */
    public function answer(int $profileId, string $questionId, int $answer): array
    {
        if ($answer < -999999 || $answer > 999999) {
            throw new InvalidArgumentException('Please enter a number between -999999 and 999999.');
        }
        $round = $this->currentOrCompletedRound($profileId);
        $questionNo = $this->rounds->questionNoFor($round['id'], $questionId);
        if ($questionNo === null) {
            throw new LogicException('This question does not belong to your current round.');
        }
        $result = $this->rounds->answerQuestion($round['id'], $profileId, $questionNo, $answer, $questionId);
        return match ($result['outcome']) {
            DurablePracticeRepository::ANSWER_SCORED,
            DurablePracticeRepository::ANSWER_DUPLICATE => $this->state($profileId),
            DurablePracticeRepository::ANSWER_CONFLICT => throw new LogicException('This question was already answered — your first answer is the one that counts.'),
            default => throw new LogicException('This question is no longer current. Your round has moved on.'),
        };
    }

    /**
     * Advance to the question after $questionId (which must be the
     * round's current, answered question). Idempotent: a retry of a
     * `next` whose response was lost returns the already-persisted next
     * question (HTTP 200), never generates a second one.
     */
    public function next(int $profileId, string $questionId): array
    {
        $round = $this->rounds->findActiveRound($profileId);
        if ($round === null) {
            throw new LogicException('No active practice round. Start a new one.');
        }
        $current = (int) $round['current_question_no'];
        $questionNo = $this->rounds->questionNoFor($round['id'], $questionId);
        if ($questionNo === $current) {
            $nextProblem = $this->generator->generate((string) $round['skill'], (string) $round['difficulty']);
            $moved = $this->rounds->ensureQuestion($round['id'], $profileId, $questionNo + 1, $nextProblem, $questionId);
            if ($moved === null) {
                throw new LogicException('Answer the current question first.');
            }
        } elseif ($questionNo !== $current - 1) {
            // Not the current question and not an idempotent retry of the
            // immediately preceding one: stale tab.
            throw new LogicException('This question is no longer current. Your round has moved on.');
        }
        return $this->state($profileId);
    }

    /**
     * The recoverable view: the guest's active round (exact question and
     * feedback), or the latest completed round until a new round starts,
     * or nothing — derived entirely from the database.
     */
    public function state(int $profileId): array
    {
        $stats = $this->rounds->stats($profileId);
        $round = $this->reconciledActiveRound($profileId);
        $round ??= $this->rounds->findCompletedRound($profileId);
        if ($round === null) {
            return ['game' => null, 'stats' => $stats];
        }
        $view = $this->gameView((string) $round['id'], $round);
        // Defence in depth: never render a resumable game without its
        // persisted question (a legacy round could slip through only if
        // its question vanished mid-reconciliation).
        if ($view['question'] === null) {
            return ['game' => null, 'stats' => $stats];
        }
        return ['game' => $view, 'stats' => $stats];
    }

    /**
     * Deployment-cutover fail-safe (the promise migration 002 documents):
     * the OLD service — still running between migration 002 and the PR C
     * cutover — can create 'active' rounds with NO durable questions.
     * Such a round is unrecoverable by design; it is explicitly abandoned
     * under its session-row lock (history and attempts preserved, never
     * fabricated), and never offered as a resumable game. Durable rounds
     * are untouched. The loop handles a guest with several legacy rows:
     * each is reconciled until a genuinely durable active round (or none)
     * remains.
     *
     * @return array<string,mixed>|null
     */
    private function reconciledActiveRound(int $profileId): ?array
    {
        for ($i = 0; $i < 10; $i++) {
            $round = $this->rounds->findActiveRound($profileId);
            if ($round === null) {
                return null;
            }
            $stored = $this->rounds->questionWithIdentity((string) $round['id'], (int) $round['current_question_no']);
            if ($stored !== null) {
                return $round; // genuinely durable: resume unaltered
            }
            // Legacy non-durable round: retire it explicitly, keep history.
            $this->rounds->abandonRound((string) $round['id'], $profileId);
        }
        return null;
    }

    /** @param array<string,mixed> $round */
    private function gameView(string $sessionId, array $round): array
    {
        $number = (int) $round['current_question_no'];
        $stored = $this->rounds->questionWithIdentity($sessionId, $number);
        $attempt = $this->rounds->attemptFor($sessionId, $number);
        $problem = $stored['problem'] ?? null;
        return [
            'skill' => (string) $round['skill'],
            'difficulty' => (string) $round['difficulty'],
            'total' => (int) $round['total_questions'],
            'number' => $number,
            'correct' => (int) $round['correct_count'],
            'status' => (string) $round['status'],
            'answered' => $attempt !== null,
            'question' => $problem === null ? null : [
                'id' => $stored['question_id'],
                'expression' => $problem->expression(),
                'hint' => $problem->hint(),
            ],
            'feedback' => $this->feedbackView($problem, $attempt),
        ];
    }

    /** @param array{submitted_answer:int, is_correct:bool}|null $attempt */
    private function feedbackView(?Problem $problem, ?array $attempt): ?array
    {
        if ($problem === null || $attempt === null) {
            return null;
        }
        $correct = $attempt['is_correct'];
        return [
            'correct' => $correct,
            'answer' => $problem->answer(),
            'explanation' => $problem->explanation(),
            'message' => $correct ? 'You got it! Great thinking.' : 'Good try! Every question helps you learn.',
        ];
    }

    /** @return array<string,mixed> */
    private function currentOrCompletedRound(int $profileId): array
    {
        $round = $this->rounds->findActiveRound($profileId) ?? $this->rounds->findCompletedRound($profileId);
        if ($round === null) {
            throw new LogicException('No active practice round. Start a new one.');
        }
        return $round;
    }
}
