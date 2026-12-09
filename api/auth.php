<?php
/**
 * TutorAI — authentication
 *   POST auth.php?action=login            { email, password, remember }
 *   POST auth.php?action=register         { firstName, lastName, email, password, acceptTerms }
 *   POST auth.php?action=logout
 *   GET  auth.php?action=session          → { user } or { user: null } (never 401)
 *   POST auth.php?action=forgot-password  { email } → always 200 (+ demo link when enabled)
 *   POST auth.php?action=reset-password   { token, password }
 */
declare(strict_types=1);
require_once __DIR__ . '/helpers.php';

const RESET_MINUTES = 30;
const BAD_LOGIN = 'Incorrect email or password. Check your details and try again.';

switch (action()) {
    case 'login':           login(); break;
    case 'register':        register(); break;
    case 'logout':          require_method('POST'); forget_remember_token(); end_session(); json_ok(['ok' => true]);
    case 'session':         require_method('GET'); $u = current_user(); json_ok(['user' => $u ? user_out($u) : null]);
    case 'forgot-password': forgot_password(); break;
    case 'reset-password':  reset_password(); break;
    default:                json_error('Unknown action.', 404);
}

function login(): void
{
    require_method('POST');
    $in = read_json_body();
    $email = strtolower(str_in($in, 'email'));
    $password = (string)($in['password'] ?? '');
    if ($email === '' || $password === '') json_error(BAD_LOGIN, 401);

    $user = q('SELECT * FROM users WHERE email = ?', [$email])->fetch();
    // Same message whether the email or the password was wrong (no account enumeration)
    if (!$user || !password_verify($password, $user['password_hash'])) json_error(BAD_LOGIN, 401);
    if ($user['status'] !== 'active') {
        json_error('This account has been deactivated. Contact TutorAI support if you think this is a mistake.', 403);
    }
    if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
        q('UPDATE users SET password_hash = ? WHERE user_id = ?', [password_hash($password, PASSWORD_DEFAULT), $user['user_id']]);
    }
    start_user_session((int)$user['user_id'], !empty($in['remember']));
    q('UPDATE users SET last_login_at = ? WHERE user_id = ?', [now_db(), $user['user_id']]);
    $user = q('SELECT * FROM users WHERE user_id = ?', [$user['user_id']])->fetch();
    json_ok(user_out($user));
}

/**
 * New session id (prevents session fixation). The session cookie stays a session cookie;
 * "Remember me" adds the separate 30-day tutorai_remember cookie (see helpers.php).
 */
function start_user_session(int $userId, bool $remember): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = $userId;
    forget_remember_token();                // a token from an earlier sign-in on this browser
    if ($remember) issue_remember_token($userId);
}

function register(): void
{
    require_method('POST');
    if (app_setting('registration_open') !== '1') json_error('Registration is closed right now. Please try again later.', 403);
    $in = read_json_body();
    $first = str_in($in, 'firstName');
    $last = str_in($in, 'lastName');
    $email = strtolower(str_in($in, 'email'));
    $password = (string)($in['password'] ?? '');

    $errors = [];
    if ($first === '') $errors['firstName'] = 'Enter your first name.';
    elseif (mb_len($first) > 60) $errors['firstName'] = 'Use 60 characters or fewer.';
    if (mb_len($last) > 60) $errors['lastName'] = 'Use 60 characters or fewer.';
    if ($email === '') $errors['email'] = 'Enter your email address.';
    elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) $errors['email'] = 'Enter a valid email address.';
    if ($password === '') $errors['password'] = 'Create a password.';
    elseif ($p = password_problem($password)) $errors['password'] = $p;
    if (empty($in['acceptTerms'])) $errors['acceptTerms'] = 'You must accept the terms to create an account.';
    if ($errors) json_invalid($errors, isset($errors['acceptTerms']) && count($errors) === 1 ? 'Please accept the terms to continue.' : 'Check the highlighted fields.');

    if (q('SELECT 1 FROM users WHERE email = ?', [$email])->fetchColumn()) {
        json_invalid(['email' => 'This email is already registered. Try signing in instead.'], 'That email is already registered.', 409);
    }
    try {
        q('INSERT INTO users (role, first_name, last_name, email, password_hash, avatar_color, last_login_at)
           VALUES (\'student\', ?, ?, ?, ?, \'powder\', ?)',
          [$first, $last, $email, password_hash($password, PASSWORD_DEFAULT), now_db()]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') json_invalid(['email' => 'This email is already registered. Try signing in instead.'], 'That email is already registered.', 409);
        throw $e;
    }
    $id = (int)db()->lastInsertId();
    q('UPDATE users SET created_by = ? WHERE user_id = ?', [$id, $id]);   // self-registration: created by themselves
    start_user_session($id, false);   // signed in straight away
    json_ok(user_out(q('SELECT * FROM users WHERE user_id = ?', [$id])->fetch()), 201);
}

function forgot_password(): void
{
    require_method('POST');
    $email = strtolower(str_in(read_json_body(), 'email'));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) json_invalid(['email' => 'Enter a valid email address.']);

    $out = ['ok' => true];
    $user = q('SELECT user_id, status FROM users WHERE email = ?', [$email])->fetch();
    if ($user && $user['status'] === 'active') {
        $token = bin2hex(random_bytes(32));                   // sent to the user; only its hash is stored
        q('UPDATE password_resets SET used_at = ? WHERE user_id = ? AND used_at IS NULL', [now_db(), $user['user_id']]);
        q('INSERT INTO password_resets (user_id, reset_token_hash, expires_at, created_by) VALUES (?, ?, ?, ?)',
          [$user['user_id'], hash('sha256', $token), now_db('+' . RESET_MINUTES . ' minutes'), $user['user_id']]);   // requested for (and by) that account
        // No email server: in demo mode the link is returned so the page can show it
        if (DEMO_RESET_LINKS) $out['demoResetLink'] = 'pages/auth/reset-password.html?token=' . $token;
    }
    $out['expiresInMinutes'] = RESET_MINUTES;
    json_ok($out);
}

function reset_password(): void
{
    require_method('POST');
    $in = read_json_body();
    $token = str_in($in, 'token');
    $password = (string)($in['password'] ?? '');
    $expired = 'This reset link is invalid or has expired.';
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) json_error($expired, 410);

    $row = q('SELECT r.reset_id, r.user_id FROM password_resets r JOIN users u ON u.user_id = r.user_id
              WHERE r.reset_token_hash = ? AND r.used_at IS NULL AND r.expires_at > ? AND u.status = \'active\'',
             [hash('sha256', $token), now_db()])->fetch();
    if (!$row) json_error($expired, 410);
    if ($p = password_problem($password)) json_invalid(['password' => $p]);

    $pdo = db();
    $pdo->beginTransaction();
    q('UPDATE users SET password_hash = ? WHERE user_id = ?', [password_hash($password, PASSWORD_DEFAULT), $row['user_id']]);
    q('UPDATE password_resets SET used_at = ? WHERE user_id = ? AND used_at IS NULL', [now_db(), $row['user_id']]);
    forget_all_remember_tokens((int)$row['user_id']);   // remembered browsers must sign in with the new password
    $pdo->commit();
    json_ok(['ok' => true]);
}
