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
if (!@session_start()) {
    // A stale cookie pointing at a session this server can't read (e.g. one made by
    // another PHP server on localhost): start over with a fresh, signed-out session.
    session_id(session_create_id());
    session_start();
}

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
    } elseif (!empty($_COOKIE[REMEMBER_COOKIE])) {
        // The PHP session has expired (or the browser was closed): sign in again from "Remember me"
        $user = login_from_remember_cookie();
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
    q('INSERT INTO activity_log (user_id, type, course_id, ref_id, title, created_by) VALUES (?, ?, ?, ?, ?, ?)',
      [$userId, $type, $courseId, $refId, mb_substr($title, 0, 200), actor_id() ?? $userId]);
}

/** created_by for INSERTs: the signed-in user (null when nobody is signed in, e.g. a CLI script). */
function actor_id(): ?int
{
    return !empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
}

/* ---- Courses & lectures (shared by courses.php, lectures.php, ai/) ---- */
const COURSE_COLORS = ['lavender', 'powder', 'sage', 'butter', 'pink', 'peach'];
const LECTURE_PIPELINE = ['uploading', 'extracting', 'processing'];

/** The course if it belongs to this user, else a 404 (never reveals other users' courses). */
function own_course(array $user, $courseId): array
{
    $id = parse_id('crs', $courseId);
    $c = $id ? q('SELECT * FROM courses WHERE course_id = ? AND user_id = ?', [$id, $user['user_id']])->fetch() : null;
    if (!$c) json_error('Course not found', 404);
    return $c;
}

/** The lecture if its course belongs to this user, else a 404. */
function own_lecture(array $user, $lectureId): array
{
    $id = parse_id('lec', $lectureId);
    $l = $id ? q('SELECT l.* FROM lectures l JOIN courses c ON c.course_id = l.course_id
                  WHERE l.lecture_id = ? AND c.user_id = ?', [$id, $user['user_id']])->fetch() : null;
    if (!$l) json_error('Lecture not found', 404);
    return $l;
}

function course_out(array $c): array
{
    $out = [
        'id' => pub_id('crs', $c['course_id']), 'userId' => pub_id('usr', $c['user_id']),
        'code' => $c['code'], 'title' => $c['title'], 'instructor' => $c['instructor'], 'term' => $c['term'],
        'color' => $c['color'], 'description' => $c['description'], 'status' => $c['status'],
        'createdAt' => iso($c['created_at']), 'lastAccessedAt' => iso($c['last_accessed_at']),
    ];
    if (array_key_exists('n_lectures', $c)) {
        $out['lectureCount'] = (int)$c['n_lectures'];
        $out['readyLectureCount'] = (int)$c['n_ready'];
    }
    return $out;
}

function lecture_out(array $l): array
{
    return [
        'id' => pub_id('lec', $l['lecture_id']), 'courseId' => pub_id('crs', $l['course_id']),
        'title' => $l['title'], 'lectureNumber' => $l['lecture_number'] === null ? null : (int)$l['lecture_number'],
        'topic' => $l['topic'], 'description' => $l['description'], 'fileName' => $l['file_name'],
        'fileSizeKb' => (int)$l['file_size_kb'], 'pageCount' => $l['page_count'] === null ? null : (int)$l['page_count'],
        'status' => $l['status'], 'failureReason' => $l['failure_reason'], 'uploadedAt' => iso($l['uploaded_at']),
    ];
}

/** Courses with lecture counts. $where is a fixed SQL fragment; values go in $params. */
function course_rows(string $where, array $params): array
{
    return q("SELECT c.*,
        (SELECT COUNT(*) FROM lectures l WHERE l.course_id = c.course_id) AS n_lectures,
        (SELECT COUNT(*) FROM lectures l WHERE l.course_id = c.course_id AND l.status = 'ready') AS n_ready
        FROM courses c WHERE $where ORDER BY c.last_accessed_at DESC, c.course_id DESC", $params)->fetchAll();
}

/** Delete a stored upload (only paths inside uploads/). */
function delete_upload(?string $storagePath): void
{
    if (!$storagePath || strpos($storagePath, 'uploads/') !== 0) return;
    $real = realpath(dirname(__DIR__) . '/' . $storagePath);
    $base = realpath(UPLOAD_DIR);
    if ($real && $base && strpos($real, $base . DIRECTORY_SEPARATOR) === 0 && is_file($real)) unlink($real);
}

/* ---- Admin settings (table admin_settings, edited in the admin console) ---- */
const APP_SETTING_DEFAULTS = [
    'max_upload_mb' => '20', 'allowed_file_types' => 'pdf', 'default_quiz_questions' => '10',
    'ai_enabled' => '1', 'registration_open' => '1', 'maintenance_message' => '',
];

/** One admin setting (string), falling back to the default when the row/table is missing. */
function app_setting(string $key): string
{
    static $cache = null;
    if ($cache === null) {
        $cache = APP_SETTING_DEFAULTS;
        try {
            foreach (q('SELECT setting_key, setting_value FROM admin_settings')->fetchAll() as $r) $cache[$r['setting_key']] = $r['setting_value'];
        } catch (PDOException $e) { /* table not created yet: defaults */ }
    }
    return $cache[$key] ?? '';
}

/** The settings the browser may know (no secrets). */
function public_app_settings(): array
{
    return [
        'maxUploadMb' => (int)app_setting('max_upload_mb'),
        'allowedFileTypes' => array_values(array_filter(array_map('trim', explode(',', strtolower(app_setting('allowed_file_types')))))),
        'defaultQuizQuestions' => (int)app_setting('default_quiz_questions'),
        'aiEnabled' => app_setting('ai_enabled') === '1',
        'registrationOpen' => app_setting('registration_open') === '1',
        'maintenanceMessage' => app_setting('maintenance_message'),
    ];
}

/* ---- "Remember me" (cookie tutorai_remember + table remember_tokens) -------------------
 * Cookie value: selector:validator (both random). The table stores the selector and only
 * sha256(validator), so a database leak can't be used to sign in. HttpOnly + SameSite=Lax
 * (+ Secure on HTTPS), 30 days. Each automatic sign-in replaces the token (rotation); a
 * wrong validator for a known selector looks like theft, so all of that user's tokens go.
 * The PHP session cookie (TUTORAISESSID) stays a session cookie (also HttpOnly). */
const REMEMBER_COOKIE = 'tutorai_remember';
const REMEMBER_DAYS = 30;

function remember_cookie_options(int $expires): array
{
    return ['expires' => $expires, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'];
}

/** New token for this user: a row in remember_tokens + the cookie. */
function issue_remember_token(int $userId): void
{
    $selector = bin2hex(random_bytes(12));      // 24 hex characters
    $validator = bin2hex(random_bytes(32));
    q('INSERT INTO remember_tokens (user_id, selector, token_hash, expires_at, created_by) VALUES (?, ?, ?, ?, ?)',
      [$userId, $selector, hash('sha256', $validator), now_db('+' . REMEMBER_DAYS . ' days'), $userId]);
    setcookie(REMEMBER_COOKIE, "$selector:$validator", remember_cookie_options(time() + REMEMBER_DAYS * 86400));
    $_COOKIE[REMEMBER_COOKIE] = "$selector:$validator";
}

function clear_remember_cookie(): void
{
    setcookie(REMEMBER_COOKIE, '', remember_cookie_options(time() - 3600));
    unset($_COOKIE[REMEMBER_COOKIE]);
}

/** Logout: delete this browser's token and its cookie. */
function forget_remember_token(): void
{
    [$selector] = explode(':', (string)($_COOKIE[REMEMBER_COOKIE] ?? ''), 2) + [''];
    if ($selector !== '') q('DELETE FROM remember_tokens WHERE selector = ?', [$selector]);
    clear_remember_cookie();
}

/** Password changed / reset, account deactivated: every remembered browser must sign in again. */
function forget_all_remember_tokens(int $userId): void
{
    q('DELETE FROM remember_tokens WHERE user_id = ?', [$userId]);
}

/** Valid cookie → start a session for its (active) user, rotate the token, return the user row. */
function login_from_remember_cookie(): ?array
{
    $parts = explode(':', (string)$_COOKIE[REMEMBER_COOKIE], 2);
    if (count($parts) !== 2 || !preg_match('/^[a-f0-9]{24}$/', $parts[0]) || !preg_match('/^[a-f0-9]{64}$/', $parts[1])) {
        clear_remember_cookie();
        return null;
    }
    [$selector, $validator] = $parts;
    $row = q('SELECT * FROM remember_tokens WHERE selector = ?', [$selector])->fetch();
    if (!$row) { clear_remember_cookie(); return null; }
    if (!hash_equals($row['token_hash'], hash('sha256', $validator))) {
        forget_all_remember_tokens((int)$row['user_id']);   // someone has an old/forged validator
        clear_remember_cookie();
        return null;
    }
    $user = q('SELECT * FROM users WHERE user_id = ?', [$row['user_id']])->fetch();
    q('DELETE FROM remember_tokens WHERE id = ?', [$row['id']]);   // one use only (rotated below)
    if ($row['expires_at'] < now_db() || !$user || $user['status'] !== 'active') {
        clear_remember_cookie();
        return null;
    }
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$user['user_id'];
    $_SESSION['via_remember'] = true;
    issue_remember_token((int)$user['user_id']);
    q('UPDATE remember_tokens SET last_used_at = ? WHERE selector = ?', [now_db(), explode(':', $_COOKIE[REMEMBER_COOKIE])[0]]);
    q('UPDATE users SET last_login_at = ? WHERE user_id = ?', [now_db(), $user['user_id']]);
    return $user;
}
