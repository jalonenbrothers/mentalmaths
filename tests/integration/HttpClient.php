<?php
declare(strict_types=1);

namespace App\Tests\Integration;

/**
 * Tiny curl-based HTTP JSON client with an independent cookie jar per
 * instance — one instance models one browser (guest isolation tests
 * rely on the jars never sharing state).
 */
final class HttpClient
{
    private string $cookieJar;

    /** Path of the cookie jar (for asserting cookie attributes). */
    public function cookieJarPath(): string
    {
        return $this->cookieJar;
    }

    public function __construct()
    {
        $this->cookieJar = sys_get_temp_dir() . '/mm-test-' . bin2hex(random_bytes(8)) . '.cookies';
    }

    public function destroy(): void
    {
        @unlink($this->cookieJar);
    }

    /**
     * A new browser that SHARES the anonymous guest cookie but has a
     * fresh session (and therefore a fresh CSRF token): models a second
     * tab, or a PHP-session loss with the guest cookie retained.
     */
    public static function newTabSharingGuest(self $original): self
    {
        $new = new self();
        $guest = $original->cookieValue('mm_guest');
        if ($guest === null) {
            throw new \RuntimeException('original browser has no guest cookie yet');
        }
        file_put_contents($new->cookieJar, "# Netscape HTTP Cookie File\n127.0.0.1\tFALSE\t/\tFALSE\t0\tmm_guest\t{$guest}\n");
        return $new;
    }

    public function cookieValue(string $name): ?string
    {
        if (!is_file($this->cookieJar)) {
            return null;
        }
        foreach (file($this->cookieJar, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            // curl stores HttpOnly cookies with a '#HttpOnly_' domain prefix.
            $line = (string) preg_replace('/^#HttpOnly_/', '', $line);
            if (str_starts_with($line, '#')) { continue; }
            $parts = explode("\t", $line);
            if (count($parts) >= 7 && $parts[5] === $name) {
                return $parts[6];
            }
        }
        return null;
    }

    /** @return array{status:int, body:string, json:?array} */
    public function request(string $method, string $path, ?array $json = null, array $headers = []): array
    {
        $ch = curl_init(\MM_HTTP_BASE . $path);
        $allHeaders = ['Accept: application/json'];
        foreach ($headers as $name => $value) {
            $allHeaders[] = "{$name}: {$value}";
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEFILE => $this->cookieJar,
            CURLOPT_COOKIEJAR => $this->cookieJar,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => $allHeaders,
        ]);
        $raw = $json !== null ? json_encode($json, JSON_THROW_ON_ERROR) : null;
        if ($raw !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $raw);
            $allHeaders[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_HTTPHEADER, $allHeaders);
        }
        $body = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $decoded = json_decode($body, true);
        return ['status' => $status, 'body' => $body, 'json' => is_array($decoded) ? $decoded : null];
    }

    /** @return array{status:int, body:string, json:?array} */
    public function requestRaw(string $method, string $path, ?string $rawBody, array $headers = []): array
    {
        $ch = curl_init(\MM_HTTP_BASE . $path);
        $allHeaders = ['Accept: application/json'];
        foreach ($headers as $name => $value) {
            $allHeaders[] = "{$name}: {$value}";
        }
        if ($rawBody !== null) {
            $allHeaders[] = 'Content-Type: application/json';
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEFILE => $this->cookieJar,
            CURLOPT_COOKIEJAR => $this->cookieJar,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => $allHeaders,
            CURLOPT_POSTFIELDS => $rawBody ?? '',
        ]);
        $body = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $decoded = json_decode($body, true);
        return ['status' => $status, 'body' => $body, 'json' => is_array($decoded) ? $decoded : null];
    }

    /** Fetch the page and extract the CSRF token from the meta tag. */
    public function bootstrapCsrf(): string
    {
        $page = $this->request('GET', '/');
        preg_match('/name="csrf-token" content="([a-f0-9]+)"/', $page['body'], $m);
        if (!isset($m[1])) {
            throw new \RuntimeException('No CSRF token on the page: ' . substr($page['body'], 0, 200));
        }
        return $m[1];
    }

    /**
     * Run a full round through the HTTP API, answering correctly except
     * for the question numbers in $wrongOn (0-indexed).
     *
     * @param array<int> $wrongOn
     * @return array{correct:int, wrongGiven:array<int,int>} final score and the correct answers for the wrong questions
     */
    public function playRound(string $skill, string $difficulty, array $wrongOn = []): array
    {
        $token = $this->bootstrapCsrf();
        $r = $this->request('POST', '/api.php?action=start', ['skill' => $skill, 'difficulty' => $difficulty], ['X-CSRF-Token' => $token]);
        if ($r['status'] !== 200) {
            throw new \RuntimeException('start failed: ' . $r['body']);
        }
        $correct = 0;
        $wrongGiven = [];
        for ($i = 0; $i < 10; $i++) {
            $game = $r['json']['game'] ?? [];
            $questionId = $game['question']['id'] ?? null;
            if (!is_string($questionId)) {
                throw new \RuntimeException('no question identity in response');
            }
            if (!preg_match('/(-?\d+)\s*([+\-\x{00d7}\x{00f7}])\s*(-?\d+)/u', $game['question']['expression'] ?? '', $m)) {
                throw new \RuntimeException('cannot parse expression: ' . ($game['question']['expression'] ?? '?'));
            }
            $a = (int) $m[1];
            $b = (int) $m[3];
            $value = match ($m[2]) {
                '+' => $a + $b,
                '-' => $a - $b,
                "\u{00d7}" => $a * $b,
                "\u{00f7}" => intdiv($a, $b),
            };
            $isWrong = in_array($i, $wrongOn, true);
            $r = $this->request('POST', '/api.php?action=answer', ['question_id' => $questionId, 'answer' => $isWrong ? $value + 1 : $value], ['X-CSRF-Token' => $token]);
            if ($r['status'] !== 200) {
                throw new \RuntimeException("answer q{$i} failed: " . $r['body']);
            }
            $fb = $r['json']['game']['feedback'] ?? [];
            if (($fb['correct'] ?? null) !== !$isWrong) {
                throw new \RuntimeException("q{$i}: correctness flag does not match the submitted answer");
            }
            if ($isWrong) {
                if (($fb['answer'] ?? null) !== $value) {
                    throw new \RuntimeException("q{$i}: feedback did not reveal the correct answer");
                }
                $wrongGiven[$i] = $value;
            } else {
                $correct++;
            }
            if ($i < 9) {
                $r = $this->request('POST', '/api.php?action=next', ['question_id' => $questionId], ['X-CSRF-Token' => $token]);
                if ($r['status'] !== 200) {
                    throw new \RuntimeException("next q{$i} failed: " . $r['body']);
                }
            }
        }
        if (($r['json']['game']['status'] ?? '') !== 'completed') {
            throw new \RuntimeException('round did not complete');
        }
        if (($r['json']['game']['correct'] ?? -1) !== $correct) {
            throw new \RuntimeException("final score mismatch: expected {$correct}");
        }
        return ['correct' => $correct, 'wrongGiven' => $wrongGiven];
    }
}
