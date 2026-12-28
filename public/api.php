<?php
declare(strict_types=1);

use App\Http\InvalidCsrfToken;
use App\Http\SessionSecurity;
use App\Infrastructure\Database;
use App\Infrastructure\GuestIdentity;
use App\Infrastructure\MysqlDurablePracticeRepository;
use App\Service\PracticeService;

$appRoot = getenv('MM_APP_ROOT') ?: dirname(__DIR__);
$config = require $appRoot . '/src/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

// Status codes outside http_response_code()'s hard-coded list. For these,
// PHP emits a bare "HTTP/1.1 419" with no reason phrase, which recent
// Apache (2.4.72) treats as malformed and overrides with 500 — even though
// the access log records the intended code. Send well-formed lines instead.
const NONSTANDARD_STATUS_PHRASES = [419 => 'Page Expired'];

function respond(int $status, array $payload): never
{
    if (isset(NONSTANDARD_STATUS_PHRASES[$status])) {
        header('HTTP/1.1 ' . $status . ' ' . NONSTANDARD_STATUS_PHRASES[$status], true, $status);
    } else {
        http_response_code($status);
    }
    echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    SessionSecurity::start($config);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $action = $_GET['action'] ?? 'state';
    if (!is_string($action) || !in_array($action, ['state', 'start', 'answer', 'next', 'forget'], true)) {
        respond(404, ['error' => 'Unknown action.']);
    }
    if (($action === 'state' && $method !== 'GET') || ($action !== 'state' && $method !== 'POST')) {
        header('Allow: ' . ($action === 'state' ? 'GET' : 'POST'));
        respond(405, ['error' => 'Method not allowed.']);
    }
    $body = [];
    if ($method === 'POST') {
        SessionSecurity::verifyCsrf();
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 2048) {
            respond(413, ['error' => 'Request too large.']);
        }
        $json = file_get_contents('php://input', false, null, 0, 2049);
        $body = json_decode($json ?: '{}', true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($body) || array_is_list($body) && $body !== []) {
            respond(400, ['error' => 'Expected a JSON object.']);
        }
    }
    $pdo = Database::connect($config);
    $profileId = GuestIdentity::ensure($pdo, $config);
    // M2.2: the database is authoritative for round state; the PHP
    // session carries CSRF/security only. Question identities are
    // REQUIRED on answer/next (coordinated release with the frontend).
    $service = new PracticeService(new MysqlDurablePracticeRepository($pdo), new App\Math\ProblemGenerator());
    $questionId = static fn (): string => is_string($body['question_id'] ?? null) && $body['question_id'] !== ''
        ? $body['question_id']
        : throw new InvalidArgumentException('Your page is out of sync — reload and try again.');
    if ($action === 'forget') {
        // PR D: "Reset my progress" — delete THIS anonymous guest profile;
        // the schema's ON DELETE CASCADE removes its rounds, questions and
        // attempts with it (a single atomic statement, so a failure can
        // never leave a half-deleted state). The mm_guest cookie is expired
        // with attributes matching how it was set. We must NOT re-create a
        // guest in this request; the next visit starts a fresh identity
        // with empty history, and a second tab holding the old cookie
        // value gets a NEW guest too (the old token hash is gone).
        $del = $pdo->prepare('DELETE FROM guest_profiles WHERE id = ?');
        $del->execute([$profileId]);
        GuestIdentity::forget($config);
        respond(200, ['game' => null, 'stats' => ['sessions' => 0, 'correct' => 0, 'questions' => 0, 'accuracy' => 0], 'reset' => true]);
    }
    $result = match ($action) {
        'state' => $service->state($profileId),
        'start' => $service->start($profileId, is_string($body['skill'] ?? null) ? $body['skill'] : '', is_string($body['difficulty'] ?? null) ? $body['difficulty'] : ''),
        'answer' => $service->answer($profileId, $questionId(), is_int($body['answer'] ?? null) ? $body['answer'] : throw new InvalidArgumentException('Enter a whole number to answer.')),
        'next' => $service->next($profileId, $questionId()),
    };
    respond(200, $result);
} catch (InvalidCsrfToken $e) {
    respond(419, ['error' => $e->getMessage()]);
} catch (JsonException $e) {
    respond(400, ['error' => 'Invalid JSON request.']);
} catch (InvalidArgumentException $e) {
    respond(422, ['error' => $e->getMessage()]);
} catch (LogicException $e) {
    respond(409, ['error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('Mental Maths API error: ' . $e->getMessage());
    respond(500, ['error' => 'Something went wrong. Please try again shortly.']);
}
