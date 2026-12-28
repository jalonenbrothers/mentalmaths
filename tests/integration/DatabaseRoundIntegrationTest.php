<?php
declare(strict_types=1);

namespace App\Tests\Integration;

use App\Infrastructure\GuestIdentity;
use App\Infrastructure\MysqlPracticeRepository;
use App\Math\Problem;
use App\Math\ProblemGenerator;
use App\Service\PracticeService;
use PDO;
use PHPUnit\Framework\TestCase;

final class DatabaseRoundIntegrationTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        // A FRESH guest cookie per test: avoids setcookie() in CLI and
        // isolates every test's guest profile (stats assertions would
        // otherwise see rows from earlier tests in the same process).
        $_COOKIE['mm_guest'] = bin2hex(random_bytes(32));
        // One explicit, verified, test-only connection — a local
        // config.local.php can never redirect these tests.
        $this->pdo = TestConnection::pdo();
    }

    private function service(array &$session = null): PracticeService
    {
        $session ??= [];
        return new PracticeService(new MysqlPracticeRepository($this->pdo), new ProblemGenerator(), $session);
    }

    /** Regression test for the MYSQL_ATTR_FOUND_ROWS fix (commit 0a088ec):
     * a WRONG first answer changes nothing in the sessions row (correct_count
     * stays 0, status stays 'active'), so a changed-rows rowCount() would
     * return 0 and the repository would wrongly roll the answer back. */
    public function testWrongFirstAnswerPersists(): void
    {
        $session = [];
        $service = $this->service($session);
        $profileId = GuestIdentity::ensure($this->pdo);
        $service->start($profileId, 'addition', 'starter');
        $problem = Problem::fromArray($session['game']['problem']);
        try {
            $service->answer($profileId, $problem->answer() + 1);
        } catch (\Throwable $e) {
            self::fail('Wrong first answer was rejected: ' . $e->getMessage());
        }
        $row = $this->pdo->query('SELECT correct_count, status FROM practice_sessions ORDER BY started_at DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        self::assertSame(0, (int) $row['correct_count']);
        self::assertSame('active', $row['status']);
        $attempt = $this->pdo->query('SELECT submitted_answer, correct_answer, is_correct FROM attempts ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        self::assertNotNull($attempt, 'the wrong answer must still be recorded');
        self::assertSame(0, (int) $attempt['is_correct']);
        self::assertSame($problem->answer(), (int) $attempt['correct_answer']);
    }

    public function testDoubleSubmissionThrowsAndScoresOnce(): void
    {
        $session = [];
        $service = $this->service($session);
        $profileId = GuestIdentity::ensure($this->pdo);
        $service->start($profileId, 'addition', 'starter');
        $problem = Problem::fromArray($session['game']['problem']);
        $service->answer($profileId, $problem->answer());
        $this->expectException(\LogicException::class);
        $service->answer($profileId, $problem->answer());
    }

    /** The database unique key (session_id, question_no) is the last line of
     * defence against double scoring; going under the service and writing
     * the same question twice directly must violate it. */
    public function testDuplicateAttemptUniqueConstraint(): void
    {
        $session = [];
        $service = $this->service($session);
        $profileId = GuestIdentity::ensure($this->pdo);
        $service->start($profileId, 'addition', 'starter');
        $gameId = $session['game']['id'];
        $problem = Problem::fromArray($session['game']['problem']);
        $repo = new MysqlPracticeRepository($this->pdo);
        $repo->recordAnswer($gameId, $profileId, 1, $problem, 1, true, false);
        $this->expectException(\PDOException::class);
        $repo->recordAnswer($gameId, $profileId, 1, $problem, 1, true, false);
    }

    public function testFullRoundPersistsAndStatsAreAccurate(): void
    {
        $session = [];
        $service = $this->service($session);
        $profileId = GuestIdentity::ensure($this->pdo);
        $service->start($profileId, 'mixed', 'starter');
        $correct = 0;
        for ($i = 0; $i < 10; $i++) {
            $problem = Problem::fromArray($session['game']['problem']);
            $answer = $i % 3 === 0 ? $problem->answer() + 1 : $problem->answer();
            $isCorrect = $answer === $problem->answer();
            $correct += (int) $isCorrect;
            $result = $service->answer($profileId, $answer);
            if ($i < 9) {
                $service->next($profileId);
            }
        }
        self::assertSame('completed', $result['game']['status']);
        $state = $service->state($profileId);
        self::assertSame(1, $state['stats']['sessions']);
        self::assertSame($correct, $state['stats']['correct']);
        self::assertSame(10, $state['stats']['questions']);
        // Attempt rows scoped to THIS session only (other tests run in the
        // same database during this suite run).
        $stmt = $this->pdo->prepare('SELECT COUNT(*) c, COALESCE(SUM(is_correct), 0) s FROM attempts WHERE session_id = ?');
        $stmt->execute([$session['game']['id']]);
        $rows = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertSame(10, (int) $rows['c']);
        self::assertSame($correct, (int) $rows['s']);
    }

    /** Session loss mid-round: a brand-new PHP session must not resurrect an
     * active game, but the completed DB stats must survive intact. */
    public function testSessionLossDropsActiveGameButKeepsStats(): void
    {
        $session = [];
        $service = $this->service($session);
        $profileId = GuestIdentity::ensure($this->pdo);
        $service->start($profileId, 'addition', 'starter');
        $problem = Problem::fromArray($session['game']['problem']);
        $service->answer($profileId, $problem->answer());

        // Simulate the browser losing the session: fresh session array,
        // same guest cookie (same profile id).
        $fresh = [];
        $lost = $this->service($fresh);
        $state = $lost->state($profileId);
        self::assertNull($state['game'], 'a lost session must not resurrect an active game');
        // The abandoned session stays 'active' in the DB and does NOT count
        // toward stats (only completed sessions count).
        self::assertSame(0, $state['stats']['sessions']);
        self::assertSame(0, $state['stats']['questions']);
    }

    public function testGuestIdentityIsStablePerCookie(): void
    {
        $first = GuestIdentity::ensure($this->pdo);
        $second = GuestIdentity::ensure($this->pdo); // same $_COOKIE token
        self::assertSame($first, $second);
    }
}
