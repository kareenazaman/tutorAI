<?php
/**
 * TutorAI — the signed-in student's own data
 *   GET  account.php?action=export   everything stored about you, as one JSON document (never the password hash)
 *   POST account.php?action=delete   { password, confirm: "DELETE" } — deletes the account and everything it owns
 *
 * Delete: the current password must be re-entered (password_verify) and DELETE typed. The users
 * row is removed and the foreign keys cascade to courses, lectures (+ pages, summaries, notes),
 * quizzes (+ questions, attempts, answers), conversations (+ messages), settings, activity,
 * notifications and reset tokens. The uploaded PDFs in uploads/{userId}/ are deleted and the
 * session ends. Admin accounts can't delete themselves here.
 */
declare(strict_types=1);
require_once __DIR__ . '/tutor_lib.php';
require_once __DIR__ . '/quiz_lib.php';

$user = require_login();
$uid = (int)$user['user_id'];

switch (action()) {
    case 'export': require_method('GET');  export_data($user); break;
    case 'delete': require_method('POST'); delete_account($user); break;
    default:       json_error('Unknown action.', 404);
}

function export_data(array $user): void
{
    $uid = (int)$user['user_id'];
    $courses = courses_with_stats(course_rows('c.user_id = ?', [$uid]), $uid);
    $lectures = array_map('lecture_out', q('SELECT l.* FROM lectures l JOIN courses c ON c.course_id = l.course_id
                                            WHERE c.user_id = ? ORDER BY l.course_id, l.lecture_id', [$uid])->fetchAll());
    foreach ($lectures as &$l) unset($l['failureReason']);
    unset($l);

    $conversations = q('SELECT * FROM conversations WHERE user_id = ? ORDER BY created_at, conversation_id', [$uid])->fetchAll();
    $messages = q('SELECT m.* FROM messages m JOIN conversations v ON v.conversation_id = m.conversation_id
                   WHERE v.user_id = ? ORDER BY m.conversation_id, m.created_at, m.message_id', [$uid])->fetchAll();

    // Quizzes with their questions. Correct answers and explanations only for quizzes you have
    // already submitted (as on the results page) — an export must not reveal answers early.
    $quizzes = [];
    foreach (q('SELECT * FROM quizzes WHERE user_id = ? ORDER BY created_at, quiz_id', [$uid])->fetchAll() as $qz) {
        $submitted = (bool)q("SELECT 1 FROM attempts WHERE quiz_id = ? AND user_id = ? AND status = 'submitted' LIMIT 1", [$qz['quiz_id'], $uid])->fetchColumn();
        $row = quiz_row($qz, $uid);
        $row['status'] = $qz['status'] === 'draft' ? 'preview' : $row['status'];
        $row['questions'] = array_map(fn($q) => $submitted ? $q : question_public($q), quiz_questions((int)$qz['quiz_id']));
        $row['answersIncluded'] = $submitted;
        $quizzes[] = $row;
    }
    $attempts = array_map(function ($a) {
        return attempt_out($a, ($v = q('SELECT time_limit_min FROM quizzes WHERE quiz_id = ?', [$a['quiz_id']])->fetchColumn()) === null || $v === false ? null : (int)$v);
    }, q('SELECT * FROM attempts WHERE user_id = ? ORDER BY started_at, attempt_id', [$uid])->fetchAll());

    $profile = user_out($user);   // user_out() never includes password_hash
    json_ok([
        'format' => 'TutorAI data export v2',
        'exportedAt' => iso(now_db()),
        'profile' => $profile,
        'settings' => user_settings($uid),
        'courses' => $courses,
        'lectures' => $lectures,
        'quizzes' => $quizzes,
        'attempts' => $attempts,
        'conversations' => array_map('conversation_out', $conversations),
        'messages' => array_map('message_out', $messages),
    ]);
}

function delete_account(array $user): void
{
    $uid = (int)$user['user_id'];
    if ($user['role'] === 'admin') json_error('Admin accounts can’t be deleted here.', 403);
    $in = read_json_body();
    $errors = [];
    if (trim((string)($in['confirm'] ?? '')) !== 'DELETE') $errors['confirm'] = 'Type DELETE in capital letters.';
    $password = (string)($in['password'] ?? '');
    if ($password === '') $errors['password'] = 'Enter your current password.';
    elseif (!password_verify($password, $user['password_hash'])) $errors['password'] = 'Your password is incorrect.';
    if ($errors) json_invalid($errors, isset($errors['password']) && $password !== '' ? 'Your password is incorrect.' : 'Check the highlighted fields.');

    // Foreign keys cascade from users to everything the student owns
    q('DELETE FROM users WHERE user_id = ? AND role = \'student\'', [$uid]);
    delete_upload_folder($uid);
    clear_remember_cookie();   // its tokens were deleted with the user (ON DELETE CASCADE)
    end_session();
    json_ok(['ok' => true]);
}

/** Remove uploads/{userId}/ and the files in it (only inside UPLOAD_DIR). */
function delete_upload_folder(int $uid): void
{
    $base = realpath(UPLOAD_DIR);
    $dir = $base ? realpath($base . DIRECTORY_SEPARATOR . $uid) : false;
    if (!$dir || strpos($dir, $base . DIRECTORY_SEPARATOR) !== 0 || !is_dir($dir)) return;
    foreach (scandir($dir) as $f) {
        if ($f === '.' || $f === '..') continue;
        $path = $dir . DIRECTORY_SEPARATOR . $f;
        if (is_file($path) && !is_link($path)) @unlink($path);
    }
    @rmdir($dir);
    if (is_dir($dir)) error_log("[TutorAI] could not remove upload folder for user $uid");
}
