<?php
declare(strict_types=1);

use App\Contracts\PracticeRepository;
use App\Math\Problem;
use App\Math\ProblemGenerator;
use App\Service\PracticeService;

require dirname(__DIR__) . '/src/bootstrap.php';

final class FakeRepository implements PracticeRepository
{
    public int $starts = 0;
    public int $attempts = 0;
    public int $correct = 0;
    public int $completed = 0;
    public function start(string $id, int $profileId, string $skill, string $difficulty, int $total): void { $this->starts++; }
    public function recordAnswer(string $id, int $profileId, int $questionNumber, Problem $problem, int $submitted, bool $correct, bool $final): void
    {
        $this->attempts++;
        $this->correct += (int) $correct;
        $this->completed += (int) $final;
    }
    public function stats(int $profileId): array { return ['sessions' => $this->completed, 'correct' => $this->correct, 'questions' => $this->completed * 10, 'accuracy' => $this->completed > 0 ? (int) round($this->correct * 10 / $this->completed) : 0]; }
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
    $session = [];
    $repo = new FakeRepository();
    $service = new PracticeService($repo, $generator, $session);
    $state = $service->start(7, 'mixed', 'starter');
    check($state['game']['number'] === 1, 'Question index should be 1');
    check(!array_key_exists('answer', $state['game']['question']), 'Question leaks answer');
    for ($i = 1; $i <= 10; $i++) {
        $p = Problem::fromArray($session['game']['problem']);
        $state = $service->answer(7, $p->answer());
        check($state['game']['correct'] === $i, 'Score is incorrect');
        expects(LogicException::class, static fn () => $service->answer(7, $p->answer()));
        if ($i < 10) {
            $state = $service->next(7);
            check($state['game']['number'] === $i + 1, 'Next question increment failed');
            check($state['game']['answered'] === false, 'New question already answered');
        }
    }
    check($state['game']['status'] === 'completed', 'Session did not finish');
    check($repo->attempts === 10 && $repo->completed === 1, 'Incorrect persistence count');
    expects(LogicException::class, static fn () => $service->next(7));
});
test('Incorrect answers do not award credit', static function () use ($generator): void {
    $session = [];
    $repo = new FakeRepository();
    $service = new PracticeService($repo, $generator, $session);
    $service->start(11, 'division', 'steady');
    $p = Problem::fromArray($session['game']['problem']);
    $state = $service->answer(11, $p->answer() + 1);
    check(!$state['game']['feedback']['correct'], 'Incorrect answer accepted');
    check($state['game']['correct'] === 0, 'Incorrect answer counted');
    check($state['game']['feedback']['answer'] === $p->answer(), 'Feedback must reveal correct answer');
});
test('Only the current guest can access a game', static function () use ($generator): void {
    $session = [];
    $service = new PracticeService(new FakeRepository(), $generator, $session);
    $service->start(11, 'addition', 'starter');
    check($service->state(12)['game'] === null, 'Game leaked between guests');
    expects(LogicException::class, static fn () => $service->answer(12, 2));
});
test('Out-of-range user answers are rejected', static function () use ($generator): void {
    $session = [];
    $service = new PracticeService(new FakeRepository(), $generator, $session);
    $service->start(11, 'addition', 'starter');
    expects(InvalidArgumentException::class, static fn () => $service->answer(11, 1000000));
});

echo "\n{$passed} tests passed.\n";
