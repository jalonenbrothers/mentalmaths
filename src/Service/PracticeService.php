<?php
declare(strict_types=1);

namespace App\Service;

use App\Contracts\PracticeRepository;
use App\Math\Problem;
use App\Math\ProblemGenerator;
use InvalidArgumentException;
use LogicException;

/** The browser never receives the hidden correct answer until it submits an answer. */
final class PracticeService
{
    private const QUESTIONS = 10;
    /** @var array<string,mixed> */
    private array $session;

    /** @param array<string,mixed> $session PHP session storage passed by reference */
    public function __construct(
        private readonly PracticeRepository $repository,
        private readonly ProblemGenerator $generator,
        array &$session,
    ) {
        $this->session =& $session;
    }

    public function start(int $profileId, string $skill, string $difficulty): array
    {
        ProblemGenerator::validate($skill, $difficulty);
        $game = [
            'id' => bin2hex(random_bytes(16)),
            'profile_id' => $profileId,
            'skill' => $skill,
            'difficulty' => $difficulty,
            'total' => self::QUESTIONS,
            'index' => 0,
            'correct' => 0,
            'status' => 'active',
            'answered' => false,
            'feedback' => null,
            'problem' => $this->generator->generate($skill, $difficulty)->toArray(),
        ];
        $this->repository->start($game['id'], $profileId, $skill, $difficulty, self::QUESTIONS);
        $this->session['game'] = $game;
        return $this->state($profileId);
    }

    public function answer(int $profileId, int $answer): array
    {
        if ($answer < -999999 || $answer > 999999) {
            throw new InvalidArgumentException('Please enter a number between -999999 and 999999.');
        }
        $game = $this->currentGame($profileId);
        if ($game['status'] !== 'active' || $game['answered']) {
            throw new LogicException('This question has already been answered.');
        }
        $problem = Problem::fromArray($game['problem']);
        $correct = $problem->answer() === $answer;
        $final = $game['index'] + 1 === $game['total'];
        // Persist first, so database failure cannot award a score in memory.
        $this->repository->recordAnswer($game['id'], $profileId, $game['index'] + 1, $problem, $answer, $correct, $final);
        $game['correct'] += (int) $correct;
        $game['answered'] = true;
        $game['status'] = $final ? 'completed' : 'active';
        $game['feedback'] = [
            'correct' => $correct,
            'answer' => $problem->answer(),
            'explanation' => $problem->explanation(),
            'message' => $correct ? 'You got it! Great thinking.' : 'Good try! Every question helps you learn.',
        ];
        $this->session['game'] = $game;
        return $this->state($profileId);
    }

    public function next(int $profileId): array
    {
        $game = $this->currentGame($profileId);
        if ($game['status'] !== 'active' || !$game['answered']) {
            throw new LogicException('Answer the current question first.');
        }
        $game['index']++;
        $game['answered'] = false;
        $game['feedback'] = null;
        $game['problem'] = $this->generator->generate($game['skill'], $game['difficulty'])->toArray();
        $this->session['game'] = $game;
        return $this->state($profileId);
    }

    public function state(int $profileId): array
    {
        $game = $this->session['game'] ?? null;
        if (is_array($game) && ($game['profile_id'] ?? null) !== $profileId) {
            $game = null;
        }
        if ($game === null) {
            return ['game' => null, 'stats' => $this->repository->stats($profileId)];
        }
        $problem = Problem::fromArray($game['problem']);
        return [
            'game' => [
                'skill' => $game['skill'],
                'difficulty' => $game['difficulty'],
                'total' => $game['total'],
                'number' => $game['index'] + 1,
                'correct' => $game['correct'],
                'status' => $game['status'],
                'answered' => $game['answered'],
                'question' => [
                    'expression' => $problem->expression(),
                    'hint' => $problem->hint(),
                ],
                'feedback' => $game['feedback'],
            ],
            'stats' => $this->repository->stats($profileId),
        ];
    }

    /** @return array<string,mixed> */
    private function currentGame(int $profileId): array
    {
        $game = $this->session['game'] ?? null;
        if (!is_array($game) || ($game['profile_id'] ?? null) !== $profileId) {
            throw new LogicException('No active practice session. Start a new one.');
        }
        return $game;
    }
}
