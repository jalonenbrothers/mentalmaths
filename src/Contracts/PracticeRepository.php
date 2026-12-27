<?php
declare(strict_types=1);

namespace App\Contracts;

use App\Math\Problem;

interface PracticeRepository
{
    public function start(string $id, int $profileId, string $skill, string $difficulty, int $total): void;
    public function recordAnswer(string $id, int $profileId, int $questionNumber, Problem $problem, int $submitted, bool $correct, bool $final): void;
    /** @return array{sessions:int,correct:int,questions:int,accuracy:int} */
    public function stats(int $profileId): array;
}
