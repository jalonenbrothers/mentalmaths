<?php
declare(strict_types=1);

use App\Contracts\DurablePracticeRepository;
use App\Math\Problem;
use App\Math\ProblemGenerator;
use App\Service\PracticeService;

require dirname(__DIR__) . '/src/bootstrap.php';

/** In-memory durable repository for pure service tests (no database). */
final class FakeDurableRepository implements DurablePracticeRepository
{
    /** @var array<string, array<string,mixed>> sessionId => round */
    public array $rounds = [];
    /** @var array<string, array<int, array{question_id:string, problem:Problem}>> sessionId => [no => ...] */
    public array $questions = [];
    /** @var array<string, array<int, array{submitted_answer:int, is_correct:bool}>> sessionId => [no => attempt] */
    public array $attempts = [];
    public int $starts = 0;

    public function abandonRound(string $sessionId, int $profileId): bool
    {
        $round =& $this->rounds[$sessionId];
        if ($round['profile_id'] !== $profileId || $round['status'] !== 'active') { return false; }
        $round['status'] = 'abandoned';
        $round['abandoned_at'] = 'x';
        return true;
    }
    public function startRound(string $sessionId, int $profileId, string $skill, string $difficulty, int $total, Problem $firstQuestion): void
    {
        $this->starts++;
        foreach ($this->rounds as $round) {
            if ($round['profile_id'] === $profileId && $round['status'] === 'active') { $round['status'] = 'abandoned'; $round['abandoned_at'] = 'x'; }
        }
        $this->rounds[$sessionId] = ['id' => $sessionId, 'profile_id' => $profileId, 'skill' => $skill, 'difficulty' => $difficulty,
            'total_questions' => $total, 'correct_count' => 0, 'status' => 'active', 'current_question_no' => 1];
        $this->questions[$sessionId] = [1 => ['question_id' => bin2hex(random_bytes(16)), 'problem' => $firstQuestion]];
        $this->attempts[$sessionId] = [];
    }
    public function findActiveRound(int $profileId): ?array
    {
        // MySQL semantics: newest active round first.
        foreach (array_reverse($this->rounds, true) as $round) {
            if ($round['profile_id'] === $profileId && $round['status'] === 'active') { return $round; }
        }
        return null;
    }
    public function findCompletedRound(int $profileId): ?array
    {
        $found = null;
        foreach ($this->rounds as $round) {
            if ($round['profile_id'] === $profileId && $round['status'] === 'completed') { $found = $round; }
        }
        if ($found !== null) { $found['attempts'] = $this->attempts[$found['id']]; }
        return $found;
    }
    public function question(string $sessionId, int $questionNo): ?Problem { return $this->questions[$sessionId][$questionNo]['problem'] ?? null; }
    public function questionWithIdentity(string $sessionId, int $questionNo): ?array
    {
        $q = $this->questions[$sessionId][$questionNo] ?? null;
        return $q === null ? null : ['question_id' => $q['question_id'], 'question_no' => $questionNo, 'problem' => $q['problem']];
    }
    public function questionNoFor(string $sessionId, string $questionId): ?int
    {
        foreach ($this->questions[$sessionId] ?? [] as $no => $q) {
            if ($q['question_id'] === $questionId) { return $no; }
        }
        return null;
    }
    public function attemptFor(string $sessionId, int $questionNo): ?array { return $this->attempts[$sessionId][$questionNo] ?? null; }
    public function answerQuestion(string $sessionId, int $profileId, int $questionNo, int $submitted, ?string $questionId = null): array
    {
        $round =& $this->rounds[$sessionId];
        if ($round['profile_id'] !== $profileId) { return ['outcome' => self::ANSWER_STALE, 'problem' => null, 'correct' => null]; }
        if ($questionId !== null && $this->questions[$sessionId][$questionNo]['question_id'] !== $questionId) {
            return ['outcome' => self::ANSWER_STALE, 'problem' => null, 'correct' => null];
        }
        $problem = $this->questions[$sessionId][$questionNo]['problem'];
        $finalReplay = $round['status'] === 'completed' && $round['current_question_no'] === $questionNo && $round['total_questions'] === $questionNo;
        $isActive = $round['status'] === 'active' && $round['current_question_no'] === $questionNo;
        if (!$isActive && !$finalReplay) { return ['outcome' => self::ANSWER_STALE, 'problem' => null, 'correct' => null]; }
        $existing = $this->attempts[$sessionId][$questionNo] ?? null;
        if ($existing !== null) {
            $same = $existing['submitted_answer'] === $submitted;
            return ['outcome' => $same ? self::ANSWER_DUPLICATE : self::ANSWER_CONFLICT, 'problem' => $problem, 'correct' => $existing['is_correct']];
        }
        $correct = $problem->answer() === $submitted;
        $this->attempts[$sessionId][$questionNo] = ['submitted_answer' => $submitted, 'is_correct' => $correct];
        $round['correct_count'] += (int) $correct;
        $round['current_question_no'] = $questionNo;
        if ($questionNo === $round['total_questions']) { $round['status'] = 'completed'; }
        return ['outcome' => self::ANSWER_SCORED, 'problem' => $problem, 'correct' => $correct];
    }
    public function ensureQuestion(string $sessionId, int $profileId, int $questionNo, Problem $generated, ?string $questionId = null): ?Problem
    {
        $round =& $this->rounds[$sessionId];
        if ($round['profile_id'] !== $profileId || $round['status'] !== 'active') { return null; }
        if ($questionId !== null && $this->questions[$sessionId][$questionNo - 1]['question_id'] !== $questionId) { return null; }
        $current = $round['current_question_no'];
        if ($current !== $questionNo - 1 && $current !== $questionNo) { return null; }
        if ($current === $questionNo - 1 && !isset($this->attempts[$sessionId][$current])) { return null; }
        if (!isset($this->questions[$sessionId][$questionNo])) {
            $this->questions[$sessionId][$questionNo] = ['question_id' => bin2hex(random_bytes(16)), 'problem' => $generated];
        }
        $round['current_question_no'] = $questionNo;
        return $this->questions[$sessionId][$questionNo]['problem'];
    }
    public function stats(int $profileId): array
    {
        $sessions = 0; $correct = 0; $questions = 0;
        foreach ($this->rounds as $round) {
            if ($round['profile_id'] === $profileId && $round['status'] === 'completed') {
                $sessions++; $correct += $round['correct_count']; $questions += $round['total_questions'];
            }
        }
        return ['sessions' => $sessions, 'correct' => $correct, 'questions' => $questions, 'accuracy' => $questions > 0 ? (int) round($correct * 100 / $questions) : 0];
    }
}

$passed = 0;
function test(string $name, callable $fn): void
{
    global $passed;
    try { $fn(); echo "PASS  {$name}\n"; $passed++; }
    catch (Throwable $e) { fwrite(STDERR, "FAIL  {$name}: {$e->getMessage()}\n"); exit(1); }
}
function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
function expects(string $exception, callable $fn): void
{
    try { $fn(); }
    catch (Throwable $e) { if ($e instanceof $exception) return; throw $e; }
    throw new RuntimeException("Expected {$exception} to be thrown.");
}

$generator = new ProblemGenerator();
test('Generation creates 400 valid questions for each skill / difficulty', static function () use ($generator): void {
    foreach (ProblemGenerator::SKILLS as $skill) foreach (ProblemGenerator::DIFFICULTIES as $level) {
        for ($i = 0; $i < 400; $i++) {
            $p = $generator->generate($skill, $level);
            check($p->left >= 0 && $p->right > 0 && $p->answer() >= 0, 'Unexpected negative problem or zero divisor');
            check(!str_contains($p->hint(), (string) 'NaN'), 'Invalid hint');
            if ($p->operator === '÷') check($p->answer() * $p->right === $p->left, 'Division is not exact');
            check(str_contains($p->explanation(), (string) $p->answer()), 'Explanation misses result');
        }
    }
});
test('Problem rejects invalid division by zero and impossible division', static function (): void {
    expects(InvalidArgumentException::class, static fn () => new Problem(11, '÷', 0));
    expects(InvalidArgumentException::class, static fn () => new Problem(11, '÷', 3));
    expects(InvalidArgumentException::class, static fn () => new Problem(-2, '+', 3));
});
test('Reject unsupported modes / difficulty levels', static function () use ($generator): void {
    expects(InvalidArgumentException::class, static fn () => $generator->generate('fractions', 'starter'));
    expects(InvalidArgumentException::class, static fn () => $generator->generate('addition', 'impossible'));
});
test('Arithmetic answers and explanations are correct', static function (): void {
    foreach ([[27, '+', 18, 45], [83, '-', 26, 57], [12, '×', 8, 96], [84, '÷', 7, 12]] as [$a, $op, $b, $expected]) {
        $p = new Problem($a, $op, $b);
        check($p->answer() === $expected, 'Incorrect answer');
        check(str_contains($p->explanation(), (string) $expected), 'Explanation should include answer');
    }
});
test('Ten-answer lifecycle, correct scoring, no answer leakage', static function () use ($generator): void {
    $repo = new FakeDurableRepository();
    $service = new PracticeService($repo, $generator);
    $state = $service->start(7, 'mixed', 'starter');
    check($state['game']['number'] === 1, 'Question index should be 1');
    check(!array_key_exists('answer', $state['game']['question']), 'Question leaks answer');
    for ($i = 1; $i <= 10; $i++) {
        $questionId = $state['game']['question']['id'];
        $correctAnswer = $repo->questionNoFor(array_key_first($repo->rounds), $questionId) !== null
            ? $repo->questions[array_key_first($repo->rounds)][$i]['problem']->answer() : null;
        $state = $service->answer(7, $questionId, $correctAnswer);
        check($state['game']['correct'] === $i, 'Score is incorrect');
        // Identical retry recovers the same feedback without a second score.
        $retry = $service->answer(7, $questionId, $correctAnswer);
        check($retry['game']['correct'] === $i, 'Identical retry re-scored');
        // Changed answer for an answered question is rejected.
        expects(LogicException::class, static fn () => $service->answer(7, $questionId, $correctAnswer + 1));
        if ($i < 10) {
            $state = $service->next(7, $questionId);
            check($state['game']['number'] === $i + 1, 'Next question increment failed');
            check($state['game']['answered'] === false, 'New question already answered');
        }
    }
    check($state['game']['status'] === 'completed', 'Round did not finish');
    check($repo->stats(7) === ['sessions' => 1, 'correct' => 10, 'questions' => 10, 'accuracy' => 100], 'Incorrect persistence count');
    // Duplicate `next` retry on the last question: rejected, no Q11.
    $lastId = $state['game']['question']['id'];
    expects(LogicException::class, static fn () => $service->next(7, $lastId));
    // Completed results remain recoverable; a lost final response replays.
    $again = $service->state(7);
    check($again['game']['status'] === 'completed' && $again['game']['correct'] === 10, 'Completed results not recoverable');
});
test('Session loss is invisible: state derives from the database', static function () use ($generator): void {
    $repo = new FakeDurableRepository();
    $service = new PracticeService($repo, $generator);
    $state = $service->start(11, 'addition', 'starter');
    $questionId = $state['game']['question']['id'];
    $problem = $repo->questions[array_key_first($repo->rounds)][1]['problem'];
    $service->answer(11, $questionId, $problem->answer());
    // A brand-new "session" (no PHP session at all) sees the exact same
    // question number, score and feedback.
    $resumed = $service->state(11);
    check($resumed['game']['number'] === 1, 'Resume lost position');
    check($resumed['game']['answered'] === true, 'Resume lost answered state');
    check($resumed['game']['feedback']['correct'] === true, 'Resume lost feedback');
});
test('Incorrect answers do not award credit', static function () use ($generator): void {
    $repo = new FakeDurableRepository();
    $service = new PracticeService($repo, $generator);
    $state = $service->start(11, 'division', 'steady');
    $questionId = $state['game']['question']['id'];
    $problem = $repo->questions[array_key_first($repo->rounds)][1]['problem'];
    $state = $service->answer(11, $questionId, $problem->answer() + 1);
    check(!$state['game']['feedback']['correct'], 'Incorrect answer accepted');
    check($state['game']['correct'] === 0, 'Incorrect answer counted');
    check($state['game']['feedback']['answer'] === $problem->answer(), 'Feedback must reveal correct answer');
});
test('Only the current guest can access a game', static function () use ($generator): void {
    $repo = new FakeDurableRepository();
    $service = new PracticeService($repo, $generator);
    $state = $service->start(11, 'addition', 'starter');
    $questionId = $state['game']['question']['id'];
    check($service->state(12)['game'] === null, 'Game leaked between guests');
    expects(LogicException::class, static fn () => $service->answer(12, $questionId, 2));
    expects(LogicException::class, static fn () => $service->answer(11, str_repeat('f', 32), 2), 'Foreign question identity accepted');
});
test('Legacy non-durable active rounds are retired, durable rounds resume unaltered', static function () use ($generator): void {
    $repo = new FakeDurableRepository();
    $service = new PracticeService($repo, $generator);
    // A durable round in progress.
    $durable = $service->start(21, 'addition', 'steady')['game'];
    // Simulate the cutover window: the OLD service creates an active
    // round with NO persisted question (non-durable, newer started_at).
    $repo->rounds['legacy123'] = ['id' => 'legacy123', 'profile_id' => 21, 'skill' => 'mixed', 'difficulty' => 'starter',
        'total_questions' => 10, 'correct_count' => 2, 'status' => 'active', 'current_question_no' => 1];
    $repo->attempts['legacy123'] = [1 => ['submitted_answer' => 4, 'is_correct' => true]];
    // state() retires the legacy round and NEVER offers it as resumable...
    $state = $service->state(21);
    check($state['game'] !== null, 'The durable round must still be offered');
    check($state['game']['question'] !== null, 'No question:null game may ever be rendered');
    check($repo->rounds['legacy123']['status'] === 'abandoned', 'Legacy round not retired');
    check(isset($repo->attempts['legacy123'][1]), 'Legacy history must be preserved');
    // ...and the durable round resumes at its exact position with feedback.
    check($state['game']['number'] === $durable['number'], 'Durable position changed');
    // Stats never counted the abandoned rounds.
    check($state['stats']['sessions'] === 0, 'Abandoned rounds must not count');
});
test('Out-of-range user answers are rejected', static function () use ($generator): void {
    $repo = new FakeDurableRepository();
    $service = new PracticeService($repo, $generator);
    $state = $service->start(11, 'addition', 'starter');
    $questionId = $state['game']['question']['id'];
    expects(InvalidArgumentException::class, static fn () => $service->answer(11, $questionId, 1000000));
});

echo "\n{$passed} tests passed.\n";
