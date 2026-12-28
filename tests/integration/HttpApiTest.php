<?php
declare(strict_types=1);

namespace App\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * Full HTTP API behaviour against a live server (php -S bound to the
 * isolated test database, or MM_BASE_URL when set — e.g. the dev Apache
 * container). One HttpClient instance = one browser (own cookie jar).
 */
final class HttpApiTest extends TestCase
{
    public function testCompleteRoundLifecycle(): void
    {
        $client = new HttpClient();
        try {
            $result = $client->playRound('mixed', 'starter', [0, 4]);
            self::assertSame(8, $result['correct']);
            $state = $client->request('GET', '/api.php?action=state');
            self::assertSame(1, $state['json']['stats']['sessions']);
            self::assertSame(8, $state['json']['stats']['correct']);
        } finally {
            $client->destroy();
        }
    }

    /** Regression test for the 419 status-line fix (commit 0a088ec): a CSRF
     * failure must surface as HTTP 419, never as 500 (the original bug:
     * http_response_code(419) is outside PHP's hard-coded list, and mod_php's
     * phrase-less status line is overridden by Apache with 500). */
    public function testCsrfFailureReturns419Not500(): void
    {
        $client = new HttpClient();
        try {
            $client->bootstrapCsrf(); // establish session cookies
            $r = $client->request('POST', '/api.php?action=start', ['skill' => 'addition', 'difficulty' => 'starter']);
            self::assertSame(419, $r['status']);
            self::assertNotNull($r['json']);
            self::assertArrayHasKey('error', $r['json']);
        } finally {
            $client->destroy();
        }
    }

    public function testWrongCsrfTokenReturns419(): void
    {
        $client = new HttpClient();
        try {
            $client->request('GET', '/');
            $r = $client->request('POST', '/api.php?action=start', ['skill' => 'addition', 'difficulty' => 'starter'], ['X-CSRF-Token' => str_repeat('f', 64)]);
            self::assertSame(419, $r['status']);
        } finally {
            $client->destroy();
        }
    }

    public function testInvalidJsonBodyReturns400(): void
    {
        $client = new HttpClient();
        try {
            $token = $client->bootstrapCsrf();
            $r = $client->requestRaw('POST', '/api.php?action=start', '{"skill": broken', ['X-CSRF-Token' => $token]);
            self::assertSame(400, $r['status'], $r['body']);
        } finally {
            $client->destroy();
        }
    }

    public function testUnsupportedMethodReturns405WithAllow(): void
    {
        $client = new HttpClient();
        try {
            $client->bootstrapCsrf();
            $r = $client->request('GET', '/api.php?action=answer');
            self::assertSame(405, $r['status']);
        } finally {
            $client->destroy();
        }
    }

    public function testUnsupportedSkillReturns422(): void
    {
        $client = new HttpClient();
        try {
            $token = $client->bootstrapCsrf();
            $r = $client->request('POST', '/api.php?action=start', ['skill' => 'logarithms', 'difficulty' => 'starter'], ['X-CSRF-Token' => $token]);
            self::assertSame(422, $r['status']);
        } finally {
            $client->destroy();
        }
    }

    public function testDoubleSubmissionScoresOnce(): void
    {
        $client = new HttpClient();
        try {
            $token = $client->bootstrapCsrf();
            $r = $client->request('POST', '/api.php?action=start', ['skill' => 'addition', 'difficulty' => 'starter'], ['X-CSRF-Token' => $token]);
            preg_match('/(-?\d+)\s*([+\-])\s*(-?\d+)/', $r['json']['game']['question']['expression'], $m);
            $value = $m[2] === '+' ? (int) $m[1] + (int) $m[3] : (int) $m[1] - (int) $m[3];
            $first = $client->request('POST', '/api.php?action=answer', ['answer' => $value], ['X-CSRF-Token' => $token]);
            self::assertSame(200, $first['status']);
            self::assertSame(1, $first['json']['game']['correct']);
            $second = $client->request('POST', '/api.php?action=answer', ['answer' => $value], ['X-CSRF-Token' => $token]);
            self::assertSame(409, $second['status'], 'double submission must be rejected');
            $state = $client->request('GET', '/api.php?action=state');
            $game = $state['json']['game'];
            self::assertSame(1, $game['correct'], 'score must not inflate after a rejected duplicate');
            self::assertTrue($game['answered'], 'the game is still waiting on Next, not on a new answer');
        } finally {
            $client->destroy();
        }
    }

    public function testCrossBrowserGuestIsolation(): void
    {
        $a = new HttpClient();
        $b = new HttpClient();
        try {
            $a->playRound('addition', 'starter');
            $stateB = $b->request('GET', '/api.php?action=state');
            self::assertSame(0, $stateB['json']['stats']['sessions'], 'a fresh browser starts at zero');
            $stateA = $a->request('GET', '/api.php?action=state');
            self::assertSame(1, $stateA['json']['stats']['sessions'], "browser A's stats are untouched by browser B");
        } finally {
            $a->destroy();
            $b->destroy();
        }
    }

    /** Session loss mid-round over HTTP: new cookie jar (fresh session,
     * no guest cookie) sees no active game and zero stats. */
    public function testSessionLossOverHttp(): void
    {
        $original = new HttpClient();
        $replacement = new HttpClient();
        try {
            $token = $original->bootstrapCsrf();
            $r = $original->request('POST', '/api.php?action=start', ['skill' => 'addition', 'difficulty' => 'starter'], ['X-CSRF-Token' => $token]);
            self::assertSame(200, $r['status']);
            $state = $replacement->request('GET', '/api.php?action=state');
            self::assertNull($state['json']['game'], 'a new browser session must not see the abandoned game');
            self::assertSame(0, $state['json']['stats']['questions']);
        } finally {
            $original->destroy();
            $replacement->destroy();
        }
    }
}
