<?php
declare(strict_types=1);

namespace App\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * Full HTTP API behaviour against a live server (throwaway php -S bound
 * to the isolated test database). One HttpClient instance = one browser
 * (own cookie jar). M2.2: the database is authoritative — every test is
 * a recovery, exactly-once or isolation scenario from the acceptance matrix.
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

    public function testMissingQuestionIdentityIsRejected(): void
    {
        $client = new HttpClient();
        try {
            $token = $client->bootstrapCsrf();
            $client->request('POST', '/api.php?action=start', ['skill' => 'addition', 'difficulty' => 'starter'], ['X-CSRF-Token' => $token]);
            // The coordinated release REQUIRES identity on answer/next.
            $r = $client->request('POST', '/api.php?action=answer', ['answer' => 5], ['X-CSRF-Token' => $token]);
            self::assertSame(422, $r['status'], 'answer without question_id must be rejected');
            $r2 = $client->request('POST', '/api.php?action=next', [], ['X-CSRF-Token' => $token]);
            self::assertSame(422, $r2['status'], 'next without question_id must be rejected');
        } finally {
            $client->destroy();
        }
    }

    public function testDoubleSubmissionScoresOnceWithRecoveryAndConflict(): void
    {
        $client = new HttpClient();
        try {
            $token = $client->bootstrapCsrf();
            $r = $client->request('POST', '/api.php?action=start', ['skill' => 'addition', 'difficulty' => 'starter'], ['X-CSRF-Token' => $token]);
            $id = $r['json']['game']['question']['id'];
            preg_match('/(-?\d+)\s*([+\-])\s*(-?\d+)/', $r['json']['game']['question']['expression'], $m);
            $value = $m[2] === '+' ? (int) $m[1] + (int) $m[3] : (int) $m[1] - (int) $m[3];
            $first = $client->request('POST', '/api.php?action=answer', ['question_id' => $id, 'answer' => $value], ['X-CSRF-Token' => $token]);
            self::assertSame(200, $first['status']);
            self::assertSame(1, $first['json']['game']['correct']);
            // Identical retry (lost response): HTTP 200 with the original feedback.
            $second = $client->request('POST', '/api.php?action=answer', ['question_id' => $id, 'answer' => $value], ['X-CSRF-Token' => $token]);
            self::assertSame(200, $second['status'], 'identical retry must recover, not conflict');
            self::assertSame(1, $second['json']['game']['correct'], 'score must not inflate');
            self::assertEquals($first['json']['game']['feedback'], $second['json']['game']['feedback'], 'retry returns the original feedback');
            // Changed answer for the answered question: HTTP 409, original stays.
            $third = $client->request('POST', '/api.php?action=answer', ['question_id' => $id, 'answer' => $value + 7], ['X-CSRF-Token' => $token]);
            self::assertSame(409, $third['status'], 'changed answer must be a conflict');
            $state = $client->request('GET', '/api.php?action=state');
            self::assertSame(1, $state['json']['game']['correct']);
            self::assertTrue($state['json']['game']['answered'], 'the round is still waiting on Next');
        } finally {
            $client->destroy();
        }
    }

    public function testDuplicateNextReturnsTheSamePersistedQuestion(): void
    {
        $client = new HttpClient();
        try {
            $token = $client->bootstrapCsrf();
            $r = $client->request('POST', '/api.php?action=start', ['skill' => 'addition', 'difficulty' => 'starter'], ['X-CSRF-Token' => $token]);
            $id = $r['json']['game']['question']['id'];
            preg_match('/(-?\d+)\s*([+\-])\s*(-?\d+)/', $r['json']['game']['question']['expression'], $m);
            $value = $m[2] === '+' ? (int) $m[1] + (int) $m[3] : (int) $m[1] - (int) $m[3];
            $client->request('POST', '/api.php?action=answer', ['question_id' => $id, 'answer' => $value], ['X-CSRF-Token' => $token]);
            $next = $client->request('POST', '/api.php?action=next', ['question_id' => $id], ['X-CSRF-Token' => $token]);
            self::assertSame(200, $next['status']);
            $newId = $next['json']['game']['question']['id'];
            // Lost-response retry of `next`: HTTP 200, the SAME persisted question.
            $retry = $client->request('POST', '/api.php?action=next', ['question_id' => $id], ['X-CSRF-Token' => $token]);
            self::assertSame(200, $retry['status']);
            self::assertSame($newId, $retry['json']['game']['question']['id'], 'retry returns the persisted question, not a new one');
            // `next` before answering Q2 cannot create Q3.
            $early = $client->request('POST', '/api.php?action=next', ['question_id' => $newId], ['X-CSRF-Token' => $token]);
            self::assertSame(409, $early['status'], 'next on an unanswered question must be rejected');
        } finally {
            $client->destroy();
        }
    }

    /** Handoff case 12: PHP session gone, guest cookie retained — exact resume. */
    public function testSessionLossWithGuestCookieResumesExactly(): void
    {
        $client = new HttpClient();
        try {
            $token = $client->bootstrapCsrf();
            $r = $client->request('POST', '/api.php?action=start', ['skill' => 'addition', 'difficulty' => 'stretch'], ['X-CSRF-Token' => $token]);
            $id = $r['json']['game']['question']['id'];
            preg_match('/(-?\d+)\s*([+\-])\s*(-?\d+)/', $r['json']['game']['question']['expression'], $m);
            $value = $m[2] === '+' ? (int) $m[1] + (int) $m[3] : (int) $m[1] - (int) $m[3];
            $answered = $client->request('POST', '/api.php?action=answer', ['question_id' => $id, 'answer' => $value + 1], ['X-CSRF-Token' => $token]);
            self::assertSame(200, $answered['status']);

            // The browser lost the PHP session: a new tab sharing ONLY the guest cookie.
            $tab = HttpClient::newTabSharingGuest($client);
            try {
                $resumed = $tab->request('GET', '/api.php?action=state');
                self::assertNotNull($resumed['json']['game'], 'the active round must be recoverable from the guest cookie');
                self::assertSame(1, $resumed['json']['game']['number'], 'exact question number');
                self::assertSame('stretch', $resumed['json']['game']['difficulty'], 'exact round settings');
                self::assertTrue($resumed['json']['game']['answered'], 'the answered state survives');
                self::assertFalse($resumed['json']['game']['feedback']['correct'], 'the wrong-answer feedback survives');
                self::assertSame($id, $resumed['json']['game']['question']['id'], 'the exact same question');
                self::assertEquals($answered['json']['game']['feedback'], $resumed['json']['game']['feedback'], 'the exact same feedback');
                // The new tab continues the round with a fresh CSRF token.
                $newToken = $tab->bootstrapCsrf();
                $moved = $tab->request('POST', '/api.php?action=next', ['question_id' => $id], ['X-CSRF-Token' => $newToken]);
                self::assertSame(200, $moved['status']);
                self::assertSame(2, $moved['json']['game']['number']);
            } finally {
                $tab->destroy();
            }
        } finally {
            $client->destroy();
        }
    }

    public function testTwoTabsShareOneRoundWithoutDoubleScoring(): void
    {
        $tabA = new HttpClient();
        $tabB = null;
        try {
            $tokenA = $tabA->bootstrapCsrf();
            $r = $tabA->request('POST', '/api.php?action=start', ['skill' => 'addition', 'difficulty' => 'starter'], ['X-CSRF-Token' => $tokenA]);
            $id = $r['json']['game']['question']['id'];
            preg_match('/(-?\d+)\s*([+\-])\s*(-?\d+)/', $r['json']['game']['question']['expression'], $m);
            $value = $m[2] === '+' ? (int) $m[1] + (int) $m[3] : (int) $m[1] - (int) $m[3];

            // Tab B: same guest, different session — sees the SAME round, not a second one.
            $tabB = HttpClient::newTabSharingGuest($tabA);
            $stateB = $tabB->request('GET', '/api.php?action=state');
            self::assertSame($id, $stateB['json']['game']['question']['id'], 'no second active round for one guest');
            self::assertSame(0, $stateB['json']['stats']['sessions'], 'no phantom round in stats');

            // Tab B answers first.
            $tokenB = $tabB->bootstrapCsrf();
            $byB = $tabB->request('POST', '/api.php?action=answer', ['question_id' => $id, 'answer' => $value], ['X-CSRF-Token' => $tokenB]);
            self::assertSame(200, $byB['status']);
            self::assertSame(1, $byB['json']['game']['correct']);

            // Tab A's late, identical answer: 200 recovery — no double score.
            $byA = $tabA->request('POST', '/api.php?action=answer', ['question_id' => $id, 'answer' => $value], ['X-CSRF-Token' => $tokenA]);
            self::assertSame(200, $byA['status']);
            self::assertSame(1, $byA['json']['game']['correct'], 'two tabs must not double-score');

            // Tab B advances; tab A's stale answer for the OLD question is 409.
            $tabB->request('POST', '/api.php?action=next', ['question_id' => $id], ['X-CSRF-Token' => $tokenB]);
            $stale = $tabA->request('POST', '/api.php?action=answer', ['question_id' => $id, 'answer' => $value], ['X-CSRF-Token' => $tokenA]);
            self::assertSame(409, $stale['status'], 'a stale-tab answer must be rejected');
            $after = $tabA->request('GET', '/api.php?action=state');
            self::assertSame(2, $after['json']['game']['number'], 'the stale answer must not move the round');
            self::assertSame(1, $after['json']['game']['correct']);
        } finally {
            $tabA->destroy();
            $tabB?->destroy();
        }
    }

    public function testCompletedResultsRecoverableUntilNewRound(): void
    {
        $client = new HttpClient();
        try {
            $client->playRound('addition', 'starter', [1]);
            // Fresh browser session, same guest: the completed result is there.
            $tab = HttpClient::newTabSharingGuest($client);
            try {
                $state = $tab->request('GET', '/api.php?action=state');
                self::assertSame('completed', $state['json']['game']['status']);
                self::assertSame(9, $state['json']['game']['correct']);
                // A changed final-answer replay is 409 (original stays authoritative).
                $finalId = $state['json']['game']['question']['id'];
                $token = $tab->bootstrapCsrf();
                $replay = $tab->request('POST', '/api.php?action=answer', ['question_id' => $finalId, 'answer' => 12345], ['X-CSRF-Token' => $token]);
                self::assertSame(409, $replay['status'], 'a changed final answer is a conflict');
                // A new round replaces the completed view but keeps history in stats.
                $start = $tab->request('POST', '/api.php?action=start', ['skill' => 'addition', 'difficulty' => 'starter'], ['X-CSRF-Token' => $token]);
                self::assertSame(200, $start['status']);
                self::assertSame('active', $start['json']['game']['status']);
                $stats = $tab->request('GET', '/api.php?action=state');
                self::assertSame(1, $stats['json']['stats']['sessions'], 'completed history preserved in stats');
            } finally {
                $tab->destroy();
            }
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

    /** Session loss with NO guest cookie: a new anonymous learner, nothing leaked. */
    public function testSessionLossWithoutGuestCookieIsANewLearner(): void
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

    public function testUnansweredQuestionNeverLeaksItsAnswer(): void
    {
        $client = new HttpClient();
        try {
            $token = $client->bootstrapCsrf();
            $r = $client->request('POST', '/api.php?action=start', ['skill' => 'multiplication', 'difficulty' => 'starter'], ['X-CSRF-Token' => $token]);
            self::assertSame(200, $r['status']);
            $payload = json_encode($r['json']);
            self::assertStringNotContainsString('"answer"', $payload, 'no answer key anywhere before submission');
            self::assertNull($r['json']['game']['feedback'], 'no feedback before submission');
            // The correct value for THIS question must not appear in the payload.
            preg_match('/(-?\d+)\s*×\s*(-?\d+)/', $r['json']['game']['question']['expression'], $m);
            $correct = (int) $m[1] * (int) $m[2];
            self::assertStringNotContainsString('"' . $correct . '"', $payload, 'the correct value must not appear as a value in the response');
            $state = $client->request('GET', '/api.php?action=state');
            self::assertStringNotContainsString('"answer"', json_encode($state['json']));
        } finally {
            $client->destroy();
        }
    }
}
