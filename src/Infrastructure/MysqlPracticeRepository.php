<?php
declare(strict_types=1);

namespace App\Infrastructure;

use App\Contracts\PracticeRepository;
use App\Math\Problem;
use PDO;
use RuntimeException;
use Throwable;

final class MysqlPracticeRepository implements PracticeRepository
{
    public function __construct(private readonly PDO $pdo) {}

    public function start(string $id, int $profileId, string $skill, string $difficulty, int $total): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO practice_sessions (id, profile_id, skill, difficulty, total_questions) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$id, $profileId, $skill, $difficulty, $total]);
    }

    public function recordAnswer(string $id, int $profileId, int $questionNumber, Problem $problem, int $submitted, bool $correct, bool $final): void
    {
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('INSERT INTO attempts (session_id, question_no, operator_symbol, left_operand, right_operand, submitted_answer, correct_answer, is_correct) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$id, $questionNumber, $problem->operator, $problem->left, $problem->right, $submitted, $problem->answer(), (int) $correct]);
            $stmt = $this->pdo->prepare('UPDATE practice_sessions SET correct_count = correct_count + ?, status = ?, finished_at = CASE WHEN ? = 1 THEN CURRENT_TIMESTAMP ELSE finished_at END WHERE id = ? AND profile_id = ? AND status = ?');
            $stmt->execute([(int) $correct, $final ? 'completed' : 'active', (int) $final, $id, $profileId, 'active']);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('Practice session changed unexpectedly.');
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function stats(int $profileId): array
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) AS sessions, COALESCE(SUM(correct_count), 0) AS correct, COALESCE(SUM(total_questions), 0) AS questions FROM practice_sessions WHERE profile_id = ? AND status = 'completed'");
        $stmt->execute([$profileId]);
        $row = $stmt->fetch();
        $questions = (int) $row['questions'];
        $correct = (int) $row['correct'];
        return [
            'sessions' => (int) $row['sessions'],
            'correct' => $correct,
            'questions' => $questions,
            'accuracy' => $questions > 0 ? (int) round($correct * 100 / $questions) : 0,
        ];
    }
}
