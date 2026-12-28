<?php
declare(strict_types=1);

namespace App\Tests\Integration;

use App\Infrastructure\MysqlDurablePracticeRepository;
use App\Math\ProblemGenerator;
use App\Service\PracticeService;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Deployment-cutover fail-safe (PR #4 review): rounds created by the OLD
 * service AFTER migration 002 but BEFORE the PR C cutover have no durable
 * questions. The new service must retire them explicitly (history and
 * attempts preserved, never fabricated, never offered as a resumable
 * game), while genuinely durable rounds resume unaltered.
 */
final class LegacyCutoverTest extends TestCase
{
    private PDO $pdo;
    private int $profileId;
    private PracticeService $service;

    protected function setUp(): void
    {
        $this->pdo = TestConnection::pdo();
        $this->profileId = TestSchema::newProfile($this->pdo);
        $this->service = new PracticeService(new MysqlDurablePracticeRepository($this->pdo), new ProblemGenerator());
    }

    protected function tearDown(): void
    {
        TestSchema::cleanupProfile($this->pdo, $this->profileId);
    }

    /** Seed an M2.1-style active round with history but NO practice_questions rows. */
    private function seedLegacyRound(int $attempts = 1): string
    {
        $id = 'legacy' . bin2hex(random_bytes(13));
        $stmt = $this->pdo->prepare("INSERT INTO practice_sessions (id, profile_id, skill, difficulty, total_questions, correct_count, status, started_at) VALUES (?, ?, 'mixed', 'starter', 10, ?, 'active', ?)");
        $stmt->execute([$id, $this->profileId, $attempts, date('Y-m-d H:i:s', time() + 5)]); // newer than any durable round
        $attempt = $this->pdo->prepare('INSERT INTO attempts (session_id, question_no, operator_symbol, left_operand, right_operand, submitted_answer, correct_answer, is_correct) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        for ($i = 1; $i <= $attempts; $i++) {
            $attempt->execute([$id, $i, '+', 5, $i, 5 + $i, 5 + $i, 1]);
        }
        return $id;
    }

    public function testLegacyActiveRoundIsRetiredWithHistoryPreservedAndNeverResumed(): void
    {
        $legacyId = $this->seedLegacyRound(2);

        // The service sees the legacy round as the newest active one and
        // must retire it — state never offers it as a resumable game.
        $state = $this->service->state($this->profileId);
        self::assertNull($state['game'], 'a legacy non-durable round must never be rendered as a resumable game');

        // Retired explicitly, not deleted; history preserved.
        $row = $this->pdo->prepare('SELECT status, abandoned_at FROM practice_sessions WHERE id = ?');
        $row->execute([$legacyId]);
        $session = $row->fetch(PDO::FETCH_ASSOC);
        self::assertSame('abandoned', $session['status']);
        self::assertNotNull($session['abandoned_at']);
        $attempts = $this->pdo->prepare('SELECT COUNT(*) FROM attempts WHERE session_id = ?');
        $attempts->execute([$legacyId]);
        self::assertSame(2, (int) $attempts->fetchColumn(), 'legacy attempts must be preserved');
        // And it never counted toward completed stats.
        self::assertSame(0, $state['stats']['sessions']);

        // Idempotent: a second state() call is stable (no game, no error).
        $again = $this->service->state($this->profileId);
        self::assertNull($again['game']);
    }

    public function testDurableRoundResumesUnalteredAlongsideLegacyRows(): void
    {
        // A durable round in progress, answered once.
        $started = $this->service->start($this->profileId, 'addition', 'steady');
        self::assertNotNull($started['game']);
        $questionId = $started['game']['question']['id'];
        $expr = $started['game']['question']['expression'];
        $number = $started['game']['number'];

        // Then the cutover window adds a legacy round that is NEWER — the
        // service must retire the legacy one and return the durable one
        // at its exact position with its exact question identity.
        $legacyId = $this->seedLegacyRound(1);
        $state = $this->service->state($this->profileId);
        self::assertNotNull($state['game'], 'the durable round must still be offered');
        self::assertSame($number, $state['game']['number'], 'durable position changed');
        self::assertSame($questionId, $state['game']['question']['id'], 'durable question identity changed');
        self::assertSame($expr, $state['game']['question']['expression'], 'durable question content changed');
        self::assertFalse($state['game']['answered'], 'durable answered state changed');
        $row = $this->pdo->prepare('SELECT status FROM practice_sessions WHERE id = ?');
        $row->execute([$legacyId]);
        self::assertSame('abandoned', $row->fetchColumn(), 'the legacy row was retired, not the durable one');
    }

    public function testHttpStateNeverServesQuestionNullForActiveGames(): void
    {
        $client = new HttpClient();
        try {
            $token = $client->bootstrapCsrf();
            $r = $client->request('POST', '/api.php?action=start', ['skill' => 'addition', 'difficulty' => 'starter'], ['X-CSRF-Token' => $token]);
            self::assertSame(200, $r['status']);
            $guest = $client->cookieValue('mm_guest');
            $stmt = $this->pdo->prepare('SELECT id FROM guest_profiles WHERE token_hash = ?');
            $stmt->execute([hash('sha256', (string) $guest)]);
            $profileId = (int) $stmt->fetchColumn();

            // The cutover window adds a NEWER legacy active round for this guest.
            $backup = $this->profileId;
            $this->profileId = $profileId;
            $this->seedLegacyRound(1);
            $this->profileId = $backup;

            $state = $client->request('GET', '/api.php?action=state');
            self::assertSame(200, $state['status']);
            $payload = json_encode($state['json']);
            self::assertStringNotContainsString('"question":null', $payload, 'question:null must never be served for an active game');
            self::assertNotNull($state['json']['game']['question'], 'the durable round is the resumable game');
        } finally {
            $client->destroy();
        }
    }
}
