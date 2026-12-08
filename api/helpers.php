<?php
/**
 * TutorAI — shared API helpers
 *   Responses:  { "success": true, "data": … }
 *               { "success": false, "message": "…", "errors": { field: "…" } }
 *   Sessions:   httponly cookie, SameSite=Lax; $_SESSION['user_id'] only.
 *   IDs:        INT 1001 ⇄ "usr_1001" (prefix per table).
 */
declare(strict_types=1);

require_once __DIR__ . '/db.php';

date_default_timezone_set('UTC');
ini_set('display_errors', '0');          // never leak PHP errors into JSON
error_reporting(E_ALL);
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

/* ---- Errors: anything uncaught becomes a generic 500 (details go to the PHP log) ---- */
set_error_handler(function (int $no, string $msg, string $file, int $line) {
    if (!(error_reporting() & $no)) return false;
    throw new ErrorException($msg, 0, $no, $file, $line);
});
set_exception_handler(function (Throwable $e) {
    error_log('[TutorAI] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    json_error('Something went wrong on our side. Please try again.', 500);
});

/* ---- Session ---- */
session_name('TUTORAISESSID');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'httponly' => true,
    'samesite' => 'Lax',
    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);
ini_set('session.use_strict_mode', '1');
session_start();

/* ---- Responses ---- */
function json_ok($data = null, int $code = 200): void
{
    http_response_code($code);
    echo json_encode(['success' => true, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function json_error(string $msg, int $code = 400, ?array $errors = null): void
{
    http_response_code($code);
    $out = ['success' => false, 'message' => $msg];
    if ($errors) $out['errors'] = $errors;
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** 422 with field errors, keyed by the camelCase JSON field. */
function json_invalid(array $errors, string $msg = 'Check the highlighted fields.', int $code = 422): void
{
    json_error($msg, $code, $errors);
}

/** Decoded JSON request body (always an array). */
function read_json_body(): array
{
    static $body = null;
    if ($body === null) {
        $raw = file_get_contents('php://input');
        $body = $raw !== '' && $raw !== false ? json_decode($raw, true) : [];
        if (!is_array($body)) json_error('The request body must be JSON.', 400);
    }
    return $body;
}

function method(): string { return $_SERVER['REQUEST_METHOD'] ?? 'GET'; }

function require_method(string ...$allowed): void
{
    if (!in_array(method(), $allowed, true)) json_error('Method not allowed.', 405);
}

function action(): string { return (string)($_GET['action'] ?? ''); }

/* ---- Auth ---- */
/** The signed-in, ACTIVE user's row (fresh from MySQL), or null. Ends the session of a deactivated user. */
function current_user(): ?array
{
    static $user = false;
    if ($user !== false) return $user;
    $user = null;
    if (!empty($_SESSION['user_id'])) {
        $row = q('SELECT * FROM users WHERE user_id = ?', [(int)$_SESSION['user_id']])->fetch();
        if ($row && $row['status'] === 'active') {
            $user = $row;
        } else {
            end_session();
        }
    }
    return $user;
}

function require_login(): array
{
    $u = current_user();
    if (!$u) json_error('Please sign in to continue.', 401);
    return $u;
}

/** Role check in PHP — the browser's check is UX only. */
function require_role(string $role): array
{
    $u = require_login();
    if ($u['role'] !== $role) json_error('Only administrators can do that.', 403);
    return $u;
}

function end_session(): void
{
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'httponly' => true, 'samesite' => 'Lax', 'secure' => $p['secure']]);
        session_destroy();
    }
}

/* ---- IDs and formatting ---- */
function pub_id(string $prefix, $id): ?string
{
    return $id === null ? null : $prefix . '_' . $id;
}

/** "crs_2001" → 2001 (also accepts a bare number). 0 when malformed or the wrong prefix. */
function parse_id(string $prefix, $value): int
{
    $value = (string)$value;
    if (preg_match('/^' . preg_quote($prefix, '/') . '_(\d{1,10})$/', $value, $m)) return (int)$m[1];
    if (preg_match('/^\d{1,10}$/', $value)) return (int)$value;
    return 0;
}

/** MySQL DATETIME (UTC) → ISO-8601 "2026-12-08T15:04:05.123Z". */
function iso(?string $dt): ?string
{
    if ($dt === null || $dt === '') return null;
    $d = DateTime::createFromFormat('Y-m-d H:i:s.u', strlen($dt) === 19 ? $dt . '.000' : $dt, new DateTimeZone('UTC'));
    return $d ? $d->format('Y-m-d\TH:i:s.v\Z') : null;
}

/** Current UTC time for DATETIME(3) columns. */
function now_db(string $modify = ''): string
{
    $d = new DateTime('now', new DateTimeZone('UTC'));
    if ($modify) $d->modify($modify);
    return $d->format('Y-m-d H:i:s.v');
}

/** ISO string from the browser → DATETIME(3), or null. */
function db_time(?string $iso): ?string
{
    if (!$iso) return null;
    try { return (new DateTime($iso))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v'); }
    catch (Exception $e) { return null; }
}

function str_in(array $src, string $key): string { return trim((string)($src[$key] ?? '')); }

function mb_len(string $s): int { return mb_strlen($s, 'UTF-8'); }

/** users row → the camelCase user object api.js expects (never the hash). */
function user_out(array $u): array
{
    return [
        'id'              => pub_id('usr', $u['user_id']),
        'role'            => $u['role'],
        'firstName'       => $u['first_name'],
        'lastName'        => $u['last_name'],
        'email'           => $u['email'],
        'institution'     => $u['institution'],
        'program'         => $u['program'],
        'yearOfStudy'     => $u['year_of_study'] === null ? null : (int)$u['year_of_study'],
        'bio'             => $u['bio'],
        'avatarUrl'       => $u['avatar_url'],
        'title'           => $u['title'],
        'avatarColor'     => $u['avatar_color'],
        'status'          => $u['status'],
        'statusChangedAt' => iso($u['status_changed_at']),
        'createdAt'       => iso($u['created_at']),
        'lastLoginAt'     => iso($u['last_login_at']),
    ];
}

/** Same rule as validation.js strongPassword('fair'): 8+ chars and 3 of the 4 checks. */
function password_problem(string $pw): ?string
{
    $checks = [
        strlen($pw) >= 8,
        preg_match('/[a-z]/', $pw) && preg_match('/[A-Z]/', $pw),
        (bool)preg_match('/\d/', $pw),
        (bool)preg_match('/[^A-Za-z0-9\s]/', $pw),
    ];
    $score = count(array_filter($checks));
    if (strlen($pw) > 200) return 'Use 200 characters or fewer.';
    return ($checks[0] && $score >= 3) ? null : 'Use at least 8 characters with a mix of letters, numbers and symbols.';
}

function log_activity(int $userId, string $type, ?int $courseId, string $title, ?string $refId = null): void
{
    q('INSERT INTO activity_log (user_id, type, course_id, ref_id, title) VALUES (?, ?, ?, ?, ?)',
      [$userId, $type, $courseId, $refId, mb_substr($title, 0, 200)]);
}
