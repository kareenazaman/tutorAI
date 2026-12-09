<?php
/**
 * TutorAI — courses (owner only: every query filters on user_id = session user)
 *   GET    courses.php?action=list
 *   GET    courses.php?action=get&id=crs_2001
 *   POST   courses.php?action=access&id=crs_2001
 *   POST   courses.php?action=create              { code, title, instructor, term, color, description }
 *   PATCH  courses.php?action=update&id=crs_2001  any of the above + status
 *   DELETE courses.php?action=delete&id=crs_2001
 */
declare(strict_types=1);
require_once __DIR__ . '/quiz_lib.php';   // course_stats(): progress, mastery, quiz counts

$user = require_login();
$uid = (int)$user['user_id'];

switch (action()) {
    case 'list':
        require_method('GET');
        json_ok(courses_with_stats(course_rows('c.user_id = ?', [$uid]), $uid));
    case 'get':
        require_method('GET');
        $c = own_course($user, $_GET['id'] ?? '');
        json_ok(courses_with_stats(course_rows('c.course_id = ?', [$c['course_id']]), $uid)[0]);
    case 'access':
        require_method('POST');
        $c = own_course($user, $_GET['id'] ?? '');
        q('UPDATE courses SET last_accessed_at = ? WHERE course_id = ?', [now_db(), $c['course_id']]);
        json_ok(courses_with_stats(course_rows('c.course_id = ?', [$c['course_id']]), $uid)[0]);
    case 'create':
        require_method('POST');
        create_course($uid);
    case 'update':
        require_method('PATCH');
        update_course($user);
    case 'delete':
        require_method('DELETE');
        delete_course($user);
    default:
        json_error('Unknown action.', 404);
}

/** Validate course fields (partial for PATCH). Returns column => value. */
function validate_course(array $in, int $uid, bool $partial, int $exceptId = 0): array
{
    $has = fn(string $k) => !$partial || array_key_exists($k, $in);
    $out = [];
    $errors = [];
    if ($has('code')) {
        $code = strtoupper(preg_replace('/\s+/', ' ', str_in($in, 'code')));
        if ($code === '') $errors['code'] = 'Enter a course code.';
        elseif (mb_len($code) > 20) $errors['code'] = 'Use 20 characters or fewer.';
        elseif (q('SELECT 1 FROM courses WHERE user_id = ? AND code = ? AND course_id <> ?', [$uid, $code, $exceptId])->fetchColumn()) {
            json_invalid(['code' => "You already have a course with the code $code."], 'That course code is already in use.', 409);
        }
        $out['code'] = $code;
    }
    if ($has('title')) {
        $out['title'] = str_in($in, 'title');
        if ($out['title'] === '') $errors['title'] = 'Enter a course title.';
        elseif (mb_len($out['title']) > 120) $errors['title'] = 'Use 120 characters or fewer.';
    }
    if ($has('instructor')) {
        $out['instructor'] = str_in($in, 'instructor');
        if (mb_len($out['instructor']) > 80) $errors['instructor'] = 'Use 80 characters or fewer.';
    }
    if ($has('term')) {
        $out['term'] = str_in($in, 'term');
        if ($out['term'] === '') $errors['term'] = 'Choose a term.';
        elseif (mb_len($out['term']) > 40) $errors['term'] = 'Use 40 characters or fewer.';
    }
    if ($has('color')) {
        $out['color'] = str_in($in, 'color') ?: 'lavender';
        if (!in_array($out['color'], COURSE_COLORS, true)) $errors['color'] = 'Choose one of the colours.';
    }
    if ($has('description')) {
        $out['description'] = str_in($in, 'description');
        if (mb_len($out['description']) > 500) $errors['description'] = 'Use 500 characters or fewer.';
    }
    if (array_key_exists('status', $in)) $out['status'] = $in['status'] === 'archived' ? 'archived' : 'active';
    if ($errors) json_invalid($errors);
    return $out;
}

function create_course(int $uid): void
{
    $v = validate_course(read_json_body(), $uid, false);
    $now = now_db();
    q('INSERT INTO courses (user_id, code, title, instructor, term, color, description, created_at, last_accessed_at, created_by)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
      [$uid, $v['code'], $v['title'], $v['instructor'], $v['term'], $v['color'], $v['description'], $now, $now, $uid]);
    $id = (int)db()->lastInsertId();
    log_activity($uid, 'course_created', $id, "Added {$v['code']} — {$v['title']}");
    json_ok(courses_with_stats(course_rows('c.course_id = ?', [$id]), $uid)[0], 201);
}

function update_course(array $user): void
{
    $uid = (int)$user['user_id'];
    $c = own_course($user, $_GET['id'] ?? '');
    $v = validate_course(read_json_body(), (int)$user['user_id'], true, (int)$c['course_id']);
    if ($v) {
        // Column names come from validate_course's fixed keys, never from the request
        $cols = implode(', ', array_map(fn($k) => "$k = ?", array_keys($v)));
        q("UPDATE courses SET $cols WHERE course_id = ? AND user_id = ?", [...array_values($v), $c['course_id'], $user['user_id']]);
        $verb = isset($v['status']) && $v['status'] !== $c['status'] ? ($v['status'] === 'archived' ? 'Archived' : 'Restored') : 'Updated';
        $code = $v['code'] ?? $c['code'];
        $title = $v['title'] ?? $c['title'];
        log_activity((int)$user['user_id'], 'course_updated', (int)$c['course_id'], "$verb $code — $title");
    }
    json_ok(courses_with_stats(course_rows('c.course_id = ?', [$c['course_id']]), $uid)[0]);
}

function delete_course(array $user): void
{
    $c = own_course($user, $_GET['id'] ?? '');
    $cid = (int)$c['course_id'];
    $removed = [
        'lectures' => (int)q('SELECT COUNT(*) FROM lectures WHERE course_id = ?', [$cid])->fetchColumn(),
        'quizzes' => (int)q('SELECT COUNT(*) FROM quizzes WHERE course_id = ?', [$cid])->fetchColumn(),
        'conversations' => (int)q('SELECT COUNT(*) FROM conversations WHERE course_id = ?', [$cid])->fetchColumn(),
    ];
    $files = q('SELECT storage_path FROM lectures WHERE course_id = ?', [$cid])->fetchAll(PDO::FETCH_COLUMN);
    // ON DELETE CASCADE removes lectures, pages, quizzes, conversations…; activity keeps its history (course_id → NULL)
    q('DELETE FROM courses WHERE course_id = ? AND user_id = ?', [$cid, $user['user_id']]);
    foreach ($files as $f) delete_upload($f);
    log_activity((int)$user['user_id'], 'course_deleted', null, "Deleted {$c['code']} — {$c['title']}");
    json_ok(['ok' => true, 'removed' => $removed]);
}
