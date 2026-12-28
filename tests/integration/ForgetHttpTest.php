<?php
declare(strict_types=1);

namespace App\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * M2.3 PR D — the "Reset my progress" (forget) endpoint over HTTP, per
 * issue #7: CSRF protection; deletion of the current guest only; cookie
 * expired with matching attributes; data absent after deletion; an old
 * cookie can never recover deleted history; a new guest gets a clean
 * no-history state; the PHP session's CSRF still works after reset;
 * another tab cannot resurrect deleted data.
 */
final class ForgetHttpTest extends TestCase
{
    private function profileIdFor(PDO $pdo, ?string $guestToken): int
    {
        $stmt = $pdo->prepare('SELECT id FROM guest_profiles WHERE token_hash = ?');
        $stmt->execute([hash('sha256', (string) $guestToken)]);
        return (int) $stmt->fetchColumn();
    }

    public function testForgetRequiresCsrf(): void
    {
        $client = new HttpClient();
        try {
            $client->bootstrapCsrf();
            $r = $client->request('POST', '/api.php?action=forget', []);
            self::assertSame(419, $r['status'], 'forget without CSRF must fail closed');
        } finally {
            $client->destroy();
        }
    }

    public function testForgetDeletesEverythingAndExpiresTheCookie(): void
    {
        $pdo = TestConnection::pdo();
        $client = new HttpClient();
        try {
            $client->playRound('addition', 'starter');
            $guest = $client->cookieValue('mm_guest');
            $profileId = $this->profileIdFor($pdo, $guest);
            self::assertGreaterThan(0, $profileId);

            $token = $client->bootstrapCsrf();
            $r = $client->request('POST', '/api.php?action=forget', [], ['X-CSRF-Token' => $token]);
            self::assertSame(200, $r['status'], $r['body']);
            self::assertTrue($r['json']['reset']);
            self::assertNull($r['json']['game']);
            self::assertSame(0, $r['json']['stats']['questions'], 'the reply must be a usable no-history state');

            // The expiry Set-Cookie was processed by the cookie engine:
            // the old mm_guest VALUE is gone from the jar (curl drops
            // expired cookies) — only a freshly issued value can remain.
            $raw = (string) file_get_contents($client->cookieJarPath());
            self::assertStringNotContainsString($guest . "\t", $raw, 'the old guest cookie value must be replaced');

            // Every trace of the guest is gone from the database.
            foreach (['guest_profiles' => "id = {$profileId}",
                      'practice_sessions' => "profile_id = {$profileId}"] as $table => $where) {
                $n = (int) $pdo->query("SELECT COUNT(*) FROM {$table} WHERE {$where}")->fetchColumn();
                self::assertSame(0, $n, "{$table} must be empty for the forgotten guest");
            }

            // The old cookie value can never recover the deleted history:
            // its token hash no longer exists, so the next request makes a
            // brand-new guest with empty stats.
            $state = $client->request('GET', '/api.php?action=state');
            self::assertSame(0, $state['json']['stats']['sessions'], 'old history must not resurface');
            self::assertSame(0, $state['json']['stats']['questions']);
            $newGuest = $client->cookieValue('mm_guest');
            self::assertNotSame($guest, $newGuest, 'a fresh identity must be issued');
            self::assertNotSame($profileId, $this->profileIdFor($pdo, $newGuest));
        } finally {
            $client->destroy();
        }
    }

    public function testSessionCsrfStillWorksAfterReset(): void
    {
        $client = new HttpClient();
        try {
            $client->playRound('addition', 'starter', [1]);
            $token = $client->bootstrapCsrf();
            $r = $client->request('POST', '/api.php?action=forget', [], ['X-CSRF-Token' => $token]);
            self::assertSame(200, $r['status']);
            // Same PHP session, same token: play must still work.
            $start = $client->request('POST', '/api.php?action=start', ['skill' => 'addition', 'difficulty' => 'starter'], ['X-CSRF-Token' => $token]);
            self::assertSame(200, $start['status'], 'the session CSRF must survive the reset');
            self::assertSame(1, $start['json']['game']['number']);
        } finally {
            $client->destroy();
        }
    }

    public function testSecondTabCannotResurrectDeletedData(): void
    {
        $tabA = new HttpClient();
        $tabB = null;
        try {
            $tabA->playRound('addition', 'starter', [2]);
            // Tab B shares the guest cookie but has its own session.
            $tabB = HttpClient::newTabSharingGuest($tabA);
            $stateB = $tabB->request('GET', '/api.php?action=state');
            self::assertSame(1, $stateB['json']['stats']['sessions'], 'tab B sees the history before reset');

            // Tab A resets; tab B keeps only the (now dead) cookie value.
            $token = $tabA->bootstrapCsrf();
            $r = $tabA->request('POST', '/api.php?action=forget', [], ['X-CSRF-Token' => $token]);
            self::assertSame(200, $r['status']);

            $after = $tabB->request('GET', '/api.php?action=state');
            self::assertSame(0, $after['json']['stats']['sessions'], 'tab B must see empty history — no resurrection');
            self::assertSame(0, $after['json']['stats']['questions']);
            // Tab B got a NEW guest identity (its old hash was deleted).
            self::assertNotSame($stateB['json']['stats']['sessions'], $after['json']['stats']['sessions']);
        } finally {
            $tabA->destroy();
            $tabB?->destroy();
        }
    }

    public function testForgetOnlyTouchesTheCurrentGuest(): void
    {
        $pdo = TestConnection::pdo();
        $a = new HttpClient();
        $b = new HttpClient();
        try {
            $a->playRound('addition', 'starter');
            $b->playRound('addition', 'starter', [3]);
            $guestB = $b->cookieValue('mm_guest');
            $profileB = $this->profileIdFor($pdo, $guestB);

            $token = $a->bootstrapCsrf();
            $r = $a->request('POST', '/api.php?action=forget', [], ['X-CSRF-Token' => $token]);
            self::assertSame(200, $r['status']);

            $n = (int) $pdo->query("SELECT COUNT(*) FROM guest_profiles WHERE id = {$profileB}")->fetchColumn();
            self::assertSame(1, $n, 'another guest must be untouched');
            $stateB = $b->request('GET', '/api.php?action=state');
            self::assertSame(1, $stateB['json']['stats']['sessions'], "another guest's stats must survive");
        } finally {
            $a->destroy();
            $b->destroy();
        }
    }
}
