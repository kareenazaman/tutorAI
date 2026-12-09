<?php
/**
 * TutorAI — admin console (role checked in PHP on EVERY action)
 *   GET   admin.php?action=summary
 *   GET   admin.php?action=users&q=&status=
 *   PATCH admin.php?action=user-status&id=usr_1002   { status, reason }
 *   GET   admin.php?action=lectures
 *   GET   admin.php?action=activity&limit=12
 *   GET   admin.php?action=settings                  admin_settings rows
 *   PATCH admin.php?action=settings-update           { key: value, … } (validated per key)
 * Admins see account details and usage COUNTS only — never chats, notes or answers.
 */
declare(strict_types=1);
require_once __DIR__ . '/quiz_lib.php';   // notify_user()

$admin = require_role('admin');

switch (action()) {
    case 'summary':     require_method('GET'); summary(); break;
    case 'users':       require_method('GET'); users(); break;
    case 'user-status': require_method('PATCH'); set_status($admin); break;
    case 'lectures':    require_method('GET'); lectures(); break;
    case 'activity':    require_method('GET'); activity(); break;
    case 'settings':    require_method('GET'); json_ok(admin_settings_rows());
    case 'settings-update': require_method('PATCH'); update_admin_settings($admin);
    default:            json_error('Unknown action.', 404);
}

function summary(): void
{
    $since7 = now_db('-7 days');
    $since30 = now_db('-30 days');
    $s = q("SELECT
        COUNT(*) AS students,
        COALESCE(SUM(created_at >= ?), 0) AS new30,
        COALESCE(SUM(status <> 'active'), 0) AS deactivated,
        COALESCE(SUM(status = 'active' AND (last_login_at >= ? OR EXISTS
            (SELECT 1 FROM activity_log a WHERE a.user_id = users.user_id AND a.created_at >= ?))), 0) AS active_users
        FROM users WHERE role = 'student'", [$since30, $since7, $since7])->fetch();
    $c = q("SELECT COUNT(*) AS total, COALESCE(SUM(status = 'archived'), 0) AS archived FROM courses")->fetch();
    $l = q("SELECT COUNT(*) AS total,
        COALESCE(SUM(status = 'ready'), 0) AS ready,
        COALESCE(SUM(status IN ('uploading','extracting','processing')), 0) AS in_progress,
        COALESCE(SUM(status = 'failed'), 0) AS failed FROM lectures")->fetch();
    json_ok([
        'students'         => (int)$s['students'],
        'newStudents30d'   => (int)$s['new30'],
        'deactivated'      => (int)$s['deactivated'],
        'activeUsers'      => (int)$s['active_users'],
        'activeWindowDays' => 7,
        'courses'          => (int)$c['total'],
        'archivedCourses'  => (int)$c['archived'],
        'lectures'         => (int)$l['total'],
        'lecturesByStatus' => ['ready' => (int)$l['ready'], 'inProgress' => (int)$l['in_progress'], 'failed' => (int)$l['failed']],
    ]);
}

/** Student rows with usage counts. $where/$params narrow the list. */
function user_rows(string $where = '', array $params = []): array
{
    $rows = q("SELECT u.*,
        (SELECT COUNT(*) FROM courses c WHERE c.user_id = u.user_id) AS n_courses,
        (SELECT COUNT(*) FROM lectures l JOIN courses c ON c.course_id = l.course_id WHERE c.user_id = u.user_id) AS n_lectures,
        (SELECT COUNT(*) FROM attempts a WHERE a.user_id = u.user_id AND a.status = 'submitted') AS n_quizzes,
        (SELECT COUNT(*) FROM conversations v WHERE v.user_id = u.user_id) AS n_conversations,
        (SELECT MAX(created_at) FROM activity_log a WHERE a.user_id = u.user_id) AS last_activity,
        (SELECT CONCAT_WS('|', x.action, DATE_FORMAT(x.created_at, '%Y-%m-%d %H:%i:%s.%f'), x.reason) FROM admin_actions x
           WHERE x.user_id = u.user_id ORDER BY x.created_at DESC, x.action_id DESC LIMIT 1) AS last_action
        FROM users u WHERE u.role = 'student' $where ORDER BY u.created_at DESC, u.user_id DESC", $params)->fetchAll();

    return array_map(function ($u) {
        $last = max((string)$u['last_login_at'], (string)$u['last_activity']);
        $change = null;
        if ($u['last_action']) {
            [$act, $at, $reason] = explode('|', $u['last_action'], 3);
            $change = ['action' => $act, 'reason' => $reason, 'at' => iso(substr($at, 0, 23))];
        }
        return [
            'id' => pub_id('usr', $u['user_id']), 'firstName' => $u['first_name'], 'lastName' => $u['last_name'],
            'email' => $u['email'], 'avatarColor' => $u['avatar_color'], 'institution' => $u['institution'],
            'program' => $u['program'], 'status' => $u['status'], 'createdAt' => iso($u['created_at']),
            'lastLoginAt' => iso($u['last_login_at']), 'lastActiveAt' => $last !== '' ? iso($last) : null,
            'counts' => [
                'courses' => (int)$u['n_courses'], 'lectures' => (int)$u['n_lectures'],
                'quizzesTaken' => (int)$u['n_quizzes'], 'conversations' => (int)$u['n_conversations'],
            ],
            'lastStatusChange' => $change,
        ];
    }, $rows);
}

function users(): void
{
    $where = '';
    $params = [];
    $term = trim((string)($_GET['q'] ?? ''));
    $status = (string)($_GET['status'] ?? '');
    if ($term !== '') {
        $where .= " AND CONCAT(u.first_name, ' ', u.last_name, ' ', u.email) LIKE ?";
        $params[] = '%' . addcslashes(mb_substr($term, 0, 100), '%_\\') . '%';
    }
    if ($status !== '') {
        if (!in_array($status, ['active', 'deactivated'], true)) json_invalid(['status' => 'Unknown status.']);
        $where .= ' AND u.status = ?';
        $params[] = $status;
    }
    json_ok(user_rows($where, $params));
}

function set_status(array $admin): void
{
    $id = parse_id('usr', $_GET['id'] ?? '');
    $user = $id ? q("SELECT * FROM users WHERE user_id = ? AND role = 'student'", [$id])->fetch() : null;
    if (!$user) json_error('Student not found', 404);

    $in = read_json_body();
    $status = (string)($in['status'] ?? '');
    $why = str_in($in, 'reason');
    $errors = [];
    if (!in_array($status, ['active', 'deactivated'], true)) $errors['status'] = 'Choose activate or deactivate.';
    if ($why === '') $errors['reason'] = 'Give a reason for this change.';
    elseif (mb_len($why) < 5) $errors['reason'] = 'Use at least 5 characters.';
    elseif (mb_len($why) > 300) $errors['reason'] = 'Use 300 characters or fewer.';
    if ($errors) json_invalid($errors);
    if ($user['status'] === $status) json_error("This account is already $status.", 409);

    $now = now_db();
    $pdo = db();
    $pdo->beginTransaction();
    q('UPDATE users SET status = ?, status_changed_at = ? WHERE user_id = ?', [$status, $now, $id]);
    if ($status !== 'active') forget_all_remember_tokens($id);   // no automatic sign-in for a deactivated account
    q('INSERT INTO admin_actions (admin_id, user_id, action, from_status, to_status, reason, created_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
      [$admin['user_id'], $id, $status === 'active' ? 'activate' : 'deactivate', $user['status'], $status, $why, $now, $admin['user_id']]);
    // The student is told (system notices can't be switched off); they see it when they can sign in again
    notify_user($id, 'system', $status === 'active' ? 'Your account was reactivated' : 'Your account was deactivated',
                $status === 'active' ? 'An administrator reactivated your account. Welcome back!' : "An administrator deactivated your account. Reason: $why",
                null, (int)$admin['user_id']);
    $pdo->commit();
    // A deactivated student's open sessions end on their next request (current_user() re-checks status)
    json_ok(user_rows('AND u.user_id = ?', [$id])[0]);
}

function lectures(): void
{
    $counts = array_fill_keys(['uploading', 'extracting', 'processing', 'ready', 'failed'], 0);
    foreach (q('SELECT status, COUNT(*) AS n FROM lectures GROUP BY status')->fetchAll() as $r) $counts[$r['status']] = (int)$r['n'];
    $rows = q("SELECT l.lecture_id, l.title, l.status, l.file_size_kb, l.uploaded_at, c.course_id, c.code,
                      u.user_id, u.first_name, u.last_name
               FROM lectures l JOIN courses c ON c.course_id = l.course_id JOIN users u ON u.user_id = c.user_id
               WHERE l.status <> 'ready' ORDER BY l.uploaded_at DESC LIMIT 20")->fetchAll();
    $items = array_map(fn($r) => [
        'id' => pub_id('lec', $r['lecture_id']), 'title' => $r['title'], 'status' => $r['status'],
        'fileSizeKb' => (int)$r['file_size_kb'], 'uploadedAt' => iso($r['uploaded_at']),
        'course' => ['id' => pub_id('crs', $r['course_id']), 'code' => $r['code']],
        'student' => ['id' => pub_id('usr', $r['user_id']), 'name' => trim($r['first_name'] . ' ' . $r['last_name'])],
    ], $rows);
    json_ok(['counts' => $counts, 'items' => $items]);
}

function activity(): void
{
    $labels = [
        'course_created' => 'Added a course', 'course_updated' => 'Updated a course', 'course_deleted' => 'Deleted a course',
        'lecture_uploaded' => 'Uploaded a lecture', 'lecture_failed' => 'Lecture processing failed', 'lecture_deleted' => 'Deleted a lecture',
        'lecture_viewed' => 'Read a lecture', 'chat_message' => 'Asked the AI Tutor', 'notes_generated' => 'Generated study notes',
        'quiz_created' => 'Created a quiz', 'quiz_submitted' => 'Submitted a quiz',
    ];
    $limit = max(1, min(50, (int)($_GET['limit'] ?? 12)));
    // $limit is a validated int, so it is safe to place in the SQL
    $rows = q("SELECT a.activity_id, a.type, a.created_at, u.user_id, u.first_name, u.last_name, c.code
               FROM activity_log a JOIN users u ON u.user_id = a.user_id AND u.role = 'student'
               LEFT JOIN courses c ON c.course_id = a.course_id
               ORDER BY a.created_at DESC, a.activity_id DESC LIMIT $limit")->fetchAll();
    json_ok(array_map(fn($r) => [
        'id' => pub_id('act', $r['activity_id']), 'type' => $r['type'], 'label' => $labels[$r['type']] ?? 'Activity',
        'createdAt' => iso($r['created_at']),
        'student' => ['id' => pub_id('usr', $r['user_id']), 'name' => trim($r['first_name'] . ' ' . $r['last_name'])],
        'course' => $r['code'] ? ['code' => $r['code']] : null,
    ], $rows));
}

/* ---- Admin settings ---------------------------------------------------------- */
function admin_settings_rows(): array
{
    return array_map(fn($r) => [
        'id' => (int)$r['setting_id'], 'key' => $r['setting_key'], 'value' => $r['setting_value'], 'description' => $r['description'],
        'updatedAt' => iso($r['updated_at']), 'createdBy' => pub_id('usr', $r['created_by']),
    ], q('SELECT * FROM admin_settings ORDER BY setting_id')->fetchAll());
}

function update_admin_settings(array $admin): void
{
    $in = read_json_body();
    $known = array_column(admin_settings_rows(), 'value', 'key');
    $save = [];
    $errors = [];
    $serverMaxMb = (int)min(40, (int)ini_get('upload_max_filesize') ?: 40, (int)ini_get('post_max_size') ?: 40);
    foreach ($in as $key => $value) {
        if (!array_key_exists($key, $known)) { $errors[$key] = 'Unknown setting.'; continue; }
        $v = trim((string)$value);
        switch ($key) {
            case 'max_upload_mb':
                if (filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $serverMaxMb]]) === false) $errors[$key] = "Use a whole number from 1 to $serverMaxMb (the server's PHP upload limit).";
                break;
            case 'allowed_file_types':
                $types = array_values(array_unique(array_filter(array_map('trim', explode(',', strtolower($v))))));
                if (!$types || array_diff($types, ['pdf'])) $errors[$key] = 'TutorAI can only read PDF lecture files, so this must be “pdf”.';
                $v = implode(',', $types);
                break;
            case 'default_quiz_questions':
                if (!in_array($v, ['5', '10', '15', '20'], true)) $errors[$key] = 'Choose 5, 10, 15 or 20.';
                break;
            case 'ai_enabled':
            case 'registration_open':
                if (!in_array($v, ['0', '1'], true)) $errors[$key] = 'Use 1 (on) or 0 (off).';
                break;
            case 'maintenance_message':
                if (mb_len($v) > 300) $errors[$key] = 'Use 300 characters or fewer.';
                break;
        }
        $save[$key] = $v;
    }
    if ($errors) json_invalid($errors, 'Check the highlighted settings.');
    $stmt = db()->prepare('UPDATE admin_settings SET setting_value = ? WHERE setting_key = ?');
    foreach ($save as $key => $v) $stmt->execute([$v, $key]);
    json_ok(admin_settings_rows());
}
