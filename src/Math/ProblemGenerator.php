<?php
declare(strict_types=1);

namespace App\Math;

use InvalidArgumentException;

final class ProblemGenerator
{
    public const SKILLS = ['mixed', 'addition', 'subtraction', 'multiplication', 'division'];
    public const DIFFICULTIES = ['starter', 'steady', 'stretch'];

    public function generate(string $skill, string $difficulty): Problem
    {
        self::validate($skill, $difficulty);
        $operator = $skill === 'mixed'
            ? ['+', '-', '×', '÷'][random_int(0, 3)]
            : ['addition' => '+', 'subtraction' => '-', 'multiplication' => '×', 'division' => '÷'][$skill];

        if ($operator === '+') {
            [$low, $high] = match ($difficulty) {
                'starter' => [1, 20], 'steady' => [10, 120], 'stretch' => [100, 999],
            };
            return new Problem(random_int($low, $high), '+', random_int($low, $high));
        }
        if ($operator === '-') {
            [$low, $high] = match ($difficulty) {
                'starter' => [1, 30], 'steady' => [10, 200], 'stretch' => [100, 999],
            };
            $a = random_int($low, $high);
            $b = random_int($low, $high);
            return new Problem(max($a, $b), '-', min($a, $b));
        }
        [$low, $high] = match ($difficulty) {
            'starter' => [2, 10], 'steady' => [3, 12], 'stretch' => [6, 20],
        };
        $a = random_int($low, $high);
        $b = random_int($low, $high);
        if ($operator === '×') {
            return new Problem($a, '×', $b);
        }
        // Build division from multiplication, so the answer is always a whole number.
        return new Problem($a * $b, '÷', $a);
    }

    public static function validate(string $skill, string $difficulty): void
    {
        if (!in_array($skill, self::SKILLS, true) || !in_array($difficulty, self::DIFFICULTIES, true)) {
            throw new InvalidArgumentException('Choose a valid practice type and challenge level.');
        }
    }
}
