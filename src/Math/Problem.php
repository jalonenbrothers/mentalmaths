<?php
declare(strict_types=1);

namespace App\Math;

use InvalidArgumentException;

final readonly class Problem
{
    public function __construct(
        public int $left,
        public string $operator,
        public int $right,
    ) {
        if ($left < 0 || $right < 0 || !in_array($operator, ['+', '-', '×', '÷'], true) || ($operator === '÷' && ($right === 0 || $left % $right !== 0))) {
            throw new InvalidArgumentException('Invalid arithmetic problem.');
        }
    }

    public function answer(): int
    {
        return match ($this->operator) {
            '+' => $this->left + $this->right,
            '-' => $this->left - $this->right,
            '×' => $this->left * $this->right,
            '÷' => intdiv($this->left, $this->right),
        };
    }

    public function expression(): string
    {
        return "{$this->left} {$this->operator} {$this->right}";
    }

    public function hint(): string
    {
        return match ($this->operator) {
            '+' => 'Try breaking the second number into tens and ones, then add each part.',
            '-' => 'Take away tens first, then ones. You can count up to check.',
            '×' => 'Split one number into smaller groups, such as 5 and the rest.',
            '÷' => 'Think: what number multiplied by ' . $this->right . ' equals ' . $this->left . '?',
        };
    }

    public function explanation(): string
    {
        $a = $this->left;
        $b = $this->right;
        $ans = $this->answer();
        if ($this->operator === '+') {
            $tens = intdiv($b, 10) * 10;
            $ones = $b - $tens;
            if ($tens > 0 && $ones > 0) {
                $first = $a + $tens;
                return "Split {$b} into {$tens} and {$ones}. {$a} + {$tens} = {$first}, then {$first} + {$ones} = {$ans}.";
            }
            return "Add {$b} to {$a} to get {$ans}. Count forward or use a number line.";
        }
        if ($this->operator === '-') {
            $tens = intdiv($b, 10) * 10;
            $ones = $b - $tens;
            if ($tens > 0 && $ones > 0) {
                $first = $a - $tens;
                return "Take away {$tens} first: {$a} − {$tens} = {$first}. Then take away {$ones}: {$first} − {$ones} = {$ans}.";
            }
            return "Take away {$b} from {$a}. Check by adding: {$ans} + {$b} = {$a}.";
        }
        if ($this->operator === '×') {
            if ($a > 5) {
                $rest = $a - 5;
                $first = 5 * $b;
                $second = $rest * $b;
                return "Split {$a} into 5 and {$rest}. 5 × {$b} = {$first} and {$rest} × {$b} = {$second}. Add them to get {$ans}.";
            }
            return "Think of {$a} groups of {$b}. Altogether those groups make {$ans}.";
        }
        return "Use the related multiplication fact: {$b} × {$ans} = {$a}, so {$a} ÷ {$b} = {$ans}.";
    }

    /** @return array{left:int,operator:string,right:int} */
    public function toArray(): array
    {
        return ['left' => $this->left, 'operator' => $this->operator, 'right' => $this->right];
    }

    /** @param array{left:int,operator:string,right:int} $data */
    public static function fromArray(array $data): self
    {
        return new self($data['left'], $data['operator'], $data['right']);
    }
}
