<?php
/**
 * TutorAI — the signed-in user's profile
 *   GET   users.php?action=me
 *   PATCH users.php?action=me        { firstName, lastName, email, institution, program, yearOfStudy, bio }
 *   POST  users.php?action=password  { currentPassword, newPassword }
 */
declare(strict_types=1);
require_once __DIR__ . '/helpers.php';

$user = require_login();

switch (action()) {
    case 'me':
        if (method() === 'GET') json_ok(user_out($user));
        require_method('PATCH');
        update_profile($user);
        break;
    case 'password':
        require_method('POST');
        change_password($user);
        break;
    default:
        json_error('Unknown action.', 404);
}

function update_profile(array $user): void
{
    $in = read_json_body();
    $set = [];
    $errors = [];
    $text = [
        'firstName'   => ['first_name', 60, true],
        'lastName'    => ['last_name', 60, false],
        'institution' => ['institution', 120, false],
        'program'     => ['program', 120, false],
        'bio'         => ['bio', 280, false],
    ];
    foreach ($text as $key => [$col, $max, $required]) {
        if (!array_key_exists($key, $in)) continue;
        $v = str_in($in, $key);
        if ($required && $v === '') $errors[$key] = 'This field is required.';
        elseif (mb_len($v) > $max) $errors[$key] = "Use $max characters or fewer.";
        else $set[$col] = $v;
    }
    if (array_key_exists('email', $in)) {
        $email = strtolower(str_in($in, 'email'));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) $errors['email'] = 'Enter a valid email address.';
        elseif (q('SELECT 1 FROM users WHERE email = ? AND user_id <> ?', [$email, $user['user_id']])->fetchColumn()) {
            json_invalid(['email' => 'This email is already registered to another account.'], 'That email is already registered.', 409);
        } else $set['email'] = $email;
    }
    if (array_key_exists('yearOfStudy', $in)) {
        $y = $in['yearOfStudy'];
        if ($y === null || $y === '') $set['year_of_study'] = null;
        elseif (filter_var($y, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10]]) === false) $errors['yearOfStudy'] = 'Choose a year from 1 to 10.';
        else $set['year_of_study'] = (int)$y;
    }
    if ($errors) json_invalid($errors);

    if ($set) {
        // Column names come from the whitelist above, never from the request
        $cols = implode(', ', array_map(fn($c) => "$c = ?", array_keys($set)));
        q("UPDATE users SET $cols WHERE user_id = ?", [...array_values($set), $user['user_id']]);
    }
    json_ok(user_out(q('SELECT * FROM users WHERE user_id = ?', [$user['user_id']])->fetch()));
}

function change_password(array $user): void
{
    $in = read_json_body();
    $current = (string)($in['currentPassword'] ?? '');
    $new = (string)($in['newPassword'] ?? '');
    if (!password_verify($current, $user['password_hash'])) {
        json_invalid(['currentPassword' => 'Your current password is incorrect.'], 'Your current password is incorrect.');
    }
    if ($new === $current) json_invalid(['newPassword' => 'Your new password must be different from the current one.'], 'Choose a new password.');
    if ($p = password_problem($new)) json_invalid(['newPassword' => $p]);
    q('UPDATE users SET password_hash = ? WHERE user_id = ?', [password_hash($new, PASSWORD_DEFAULT), $user['user_id']]);
    session_regenerate_id(true);
    // Other remembered browsers must sign in again; this one keeps its session (and gets a fresh token if it had one)
    $hadToken = !empty($_COOKIE[REMEMBER_COOKIE]);
    forget_all_remember_tokens((int)$user['user_id']);
    if ($hadToken) issue_remember_token((int)$user['user_id']);
    json_ok(['ok' => true]);
}
