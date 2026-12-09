<?php
/**
 * TutorAI — lectures (owner only, through the course's user_id)
 *   GET    lectures.php?action=list&courseId=crs_2001
 *   GET    lectures.php?action=get&id=lec_3001
 *   GET    lectures.php?action=pages&id=lec_3001
 *   POST   lectures.php?action=view&id=lec_3001
 *   POST   lectures.php?action=upload&courseId=crs_2001   multipart: lecture_file, title, lecture_number, description
 *   POST   lectures.php?action=save-pages&id=lec_3022     { pages: [{ page, heading, text }] }  (text from PDF.js)
 *   PATCH  lectures.php?action=status&id=lec_3022         { status, reason? }
 *   DELETE lectures.php?action=delete&id=lec_3022
 */
declare(strict_types=1);
require_once __DIR__ . '/quiz_lib.php';   // lecture_best(), quiz_row()

$user = require_login();
$uid = (int)$user['user_id'];

const MAX_PAGES = 1000;
const MAX_PAGE_CHARS = 50000;

switch (action()) {
    case 'list':
        require_method('GET');
        $c = own_course($user, $_GET['courseId'] ?? '');
        $rows = q('SELECT * FROM lectures WHERE course_id = ? ORDER BY uploaded_at DESC, lecture_id DESC', [$c['course_id']])->fetchAll();
        $best = lecture_best($uid, ['courseId' => (int)$c['course_id']]);
        // bestScore: the lecture's best per-attempt percentage (its own questions only), null if never quizzed
        json_ok(array_map(fn($l) => lecture_out($l) + ['bestScore' => $best[$l['lecture_id']] ?? null], $rows));
    case 'get':
        require_method('GET');
        $l = own_lecture($user, $_GET['id'] ?? '');
        $c = q('SELECT * FROM courses WHERE course_id = ?', [$l['course_id']])->fetch();
        $out = lecture_out($l);
        $out['course'] = ['id' => pub_id('crs', $c['course_id']), 'code' => $c['code'], 'title' => $c['title'], 'color' => $c['color'],
                          'instructor' => $c['instructor'], 'term' => $c['term'], 'status' => $c['status']];
        // Saved quizzes made from this lecture (newest first)
        $quizzes = q('SELECT qz.* FROM quizzes qz JOIN quiz_lectures ql ON ql.quiz_id = qz.quiz_id
                      WHERE ql.lecture_id = ? AND qz.user_id = ? AND qz.status = \'ready\' ORDER BY qz.created_at DESC, qz.quiz_id DESC', [$l['lecture_id'], $uid])->fetchAll();
        $out['quizzes'] = array_map(fn($qz) => quiz_row($qz, $uid), $quizzes);
        // Saved (cached) summary and study notes — regenerated only when the student asks
        $out['summary'] = study_record((int)$l['lecture_id'], 'summary');
        $out['notes'] = study_record((int)$l['lecture_id'], 'notes');
        json_ok($out);
    case 'pages':
        require_method('GET');
        $l = own_lecture($user, $_GET['id'] ?? '');
        $rows = q('SELECT page_number, heading, body FROM lecture_pages WHERE lecture_id = ? ORDER BY page_number', [$l['lecture_id']])->fetchAll();
        json_ok(['lectureId' => pub_id('lec', $l['lecture_id']), 'generated' => false,
                 'pages' => array_map(fn($p) => ['page' => (int)$p['page_number'], 'heading' => $p['heading'], 'text' => $p['body']], $rows)]);
    case 'view':
        require_method('POST');
        $l = own_lecture($user, $_GET['id'] ?? '');
        $recent = q("SELECT 1 FROM activity_log WHERE user_id = ? AND type = 'lecture_viewed' AND ref_id = ? AND created_at > ?",
                    [$uid, pub_id('lec', $l['lecture_id']), now_db('-30 minutes')])->fetchColumn();
        if (!$recent) log_activity($uid, 'lecture_viewed', (int)$l['course_id'], "Read “{$l['title']}”", pub_id('lec', $l['lecture_id']));
        json_ok(['ok' => true]);
    case 'upload':
        require_method('POST');
        upload($user);
    case 'save-pages':
        require_method('POST');
        save_pages($user);
    case 'status':
        require_method('PATCH');
        set_status($user);
    case 'delete':
        require_method('DELETE');
        $l = own_lecture($user, $_GET['id'] ?? '');
        q('DELETE FROM lectures WHERE lecture_id = ?', [$l['lecture_id']]);   // pages, summary, notes cascade
        delete_upload($l['storage_path']);
        if (!in_array($l['status'], LECTURE_PIPELINE, true)) {
            log_activity($uid, 'lecture_deleted', (int)$l['course_id'], "Deleted “{$l['title']}”");
        }
        json_ok(['ok' => true]);
    default:
        json_error('Unknown action.', 404);
}

function upload(array $user): void
{
    // A body over post_max_size arrives with empty $_POST and $_FILES
    if (empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        json_invalid(['file' => 'The file is larger than ' . app_setting('max_upload_mb') . ' MB.'], 'The file is larger than ' . app_setting('max_upload_mb') . ' MB.', 413);
    }
    $c = own_course($user, $_GET['courseId'] ?? '');
    $title = str_in($_POST, 'title');
    $description = str_in($_POST, 'description');
    $numRaw = str_in($_POST, 'lecture_number');
    $errors = [];

    if ($title === '') $errors['title'] = 'Enter a lecture title.';
    elseif (mb_len($title) > 150) $errors['title'] = 'Use 150 characters or fewer.';
    $num = null;
    if ($numRaw !== '') {
        $num = filter_var($numRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999]]);
        if ($num === false) $errors['lectureNumber'] = 'Use a whole number from 1 to 999.';
        elseif (q("SELECT 1 FROM lectures WHERE course_id = ? AND lecture_number = ? AND status <> 'failed'", [$c['course_id'], $num])->fetchColumn()) {
            $errors['lectureNumber'] = "Lecture $num already exists in {$c['code']}.";
        }
    }
    if (mb_len($description) > 500) $errors['description'] = 'Use 500 characters or fewer.';

    // ---- The file: checked here, never trusted from the browser ----
    $f = $_FILES['lecture_file'] ?? null;
    $origName = $f ? basename((string)$f['name']) : '';
    if (!$f || !is_array($f['error']) && $f['error'] === UPLOAD_ERR_NO_FILE) {
        $errors['file'] = 'Choose a PDF to upload.';
    } elseif (is_array($f['error'])) {
        $errors['file'] = 'Upload one PDF at a time.';
    } elseif (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $f['size'] > upload_limit_bytes()) {
        $mb = app_setting('max_upload_mb');
        json_invalid(['file' => "The file is larger than $mb MB."], "The file is larger than $mb MB.", 413);
    } elseif ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        $errors['file'] = 'The upload didn’t finish. Please try again.';
    } elseif (!in_array(strtolower(pathinfo($origName, PATHINFO_EXTENSION)), public_app_settings()['allowedFileTypes'], true)) {
        $errors['file'] = 'Only ' . strtoupper(implode(', ', public_app_settings()['allowedFileTypes'])) . ' files can be uploaded.';
    } elseif ($f['size'] <= 0) {
        $errors['file'] = 'This file is empty.';
    } else {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
        $magic = (string)file_get_contents($f['tmp_name'], false, null, 0, 5);
        if ($mime !== 'application/pdf' || $magic !== '%PDF-') $errors['file'] = 'That file isn’t a valid PDF.';
    }
    if ($errors) {
        $dup = isset($errors['lectureNumber']) && strpos($errors['lectureNumber'], 'already exists') !== false;
        json_invalid($errors, 'Check the highlighted fields.', $dup ? 409 : 422);
    }

    // uploads/{userId}/{random}.pdf — a random name, never the user's file name
    $dir = UPLOAD_DIR . '/' . (int)$user['user_id'];
    if (!is_dir($dir) && !mkdir($dir, 0750, true)) throw new RuntimeException('Cannot create upload folder');
    $stored = bin2hex(random_bytes(16)) . '.pdf';
    if (!move_uploaded_file($f['tmp_name'], "$dir/$stored")) throw new RuntimeException('move_uploaded_file failed');
    $storagePath = 'uploads/' . (int)$user['user_id'] . '/' . $stored;

    q("INSERT INTO lectures (course_id, title, lecture_number, topic, description, file_name, file_size_kb, storage_path, status, created_by)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'extracting', ?)",
      [$c['course_id'], $title, $num, $title, $description, mb_substr($origName, 0, 255), max(1, (int)round($f['size'] / 1024)), $storagePath, (int)$user['user_id']]);
    $id = (int)db()->lastInsertId();
    q('UPDATE courses SET last_accessed_at = ? WHERE course_id = ?', [now_db(), $c['course_id']]);
    json_ok(lecture_out(q('SELECT * FROM lectures WHERE lecture_id = ?', [$id])->fetch()), 201);
}

/** Save the text PDF.js extracted in the browser, one row per page; status → processing. */
function save_pages(array $user): void
{
    $l = own_lecture($user, $_GET['id'] ?? '');
    if (!in_array($l['status'], LECTURE_PIPELINE, true)) json_error('This lecture has already been processed.', 409);
    $pages = read_json_body()['pages'] ?? null;
    if (!is_array($pages) || !$pages) json_invalid(['pages' => 'No text was found in this PDF.']);
    if (count($pages) > MAX_PAGES) json_invalid(['pages' => 'This PDF has too many pages.'], 'This PDF has too many pages.', 413);

    $pdo = db();
    $pdo->beginTransaction();
    q('DELETE FROM lecture_pages WHERE lecture_id = ?', [$l['lecture_id']]);
    $stmt = $pdo->prepare('INSERT INTO lecture_pages (lecture_id, page_number, heading, body, created_by) VALUES (?, ?, ?, ?, ?)');
    $n = 0;
    foreach (array_values($pages) as $i => $p) {
        if (!is_array($p)) continue;
        $text = mb_substr(trim((string)($p['text'] ?? '')), 0, MAX_PAGE_CHARS);
        $heading = mb_substr(trim((string)($p['heading'] ?? '')), 0, 200);
        $stmt->execute([$l['lecture_id'], $i + 1, $heading, $text, (int)$user['user_id']]);
        $n++;
    }
    q("UPDATE lectures SET page_count = ?, status = 'processing' WHERE lecture_id = ?", [$n, $l['lecture_id']]);
    $pdo->commit();
    json_ok(lecture_out(q('SELECT * FROM lectures WHERE lecture_id = ?', [$l['lecture_id']])->fetch()));
}

function set_status(array $user): void
{
    $l = own_lecture($user, $_GET['id'] ?? '');
    $in = read_json_body();
    $status = (string)($in['status'] ?? '');
    if (!in_array($status, ['extracting', 'processing', 'ready', 'failed'], true)) json_invalid(['status' => 'Unknown status.']);
    if (!in_array($l['status'], LECTURE_PIPELINE, true) && $status !== $l['status']) json_error('This lecture has already been processed.', 409);

    $reason = null;
    if ($status === 'ready') {
        // Ready only when page text was saved and has some words in it
        $chars = (int)q('SELECT COALESCE(SUM(CHAR_LENGTH(body)), 0) FROM lecture_pages WHERE lecture_id = ?', [$l['lecture_id']])->fetchColumn();
        if ($chars < 20) {
            $status = 'failed';
            $reason = 'No selectable text was found (is it a scanned PDF?).';
        }
    } elseif ($status === 'failed') {
        $reason = mb_substr(str_in($in, 'reason') ?: 'The file could not be processed.', 0, 255);
    }
    q('UPDATE lectures SET status = ?, failure_reason = ? WHERE lecture_id = ?', [$status, $reason, $l['lecture_id']]);

    $uid = (int)$user['user_id'];
    if ($status !== $l['status']) {
        if ($status === 'ready') {
            log_activity($uid, 'lecture_uploaded', (int)$l['course_id'], "Uploaded “{$l['title']}”", pub_id('lec', $l['lecture_id']));
            notify_user($uid, 'lecture', 'Lecture ready', "“{$l['title']}” is ready for the AI Tutor.",
                        'pages/student/lecture.html?id=' . pub_id('lec', $l['lecture_id']), $uid);
        }
        if ($status === 'failed') log_activity($uid, 'lecture_failed', (int)$l['course_id'], "Processing failed: “{$l['title']}”", pub_id('lec', $l['lecture_id']));
    }
    json_ok(lecture_out(q('SELECT * FROM lectures WHERE lecture_id = ?', [$l['lecture_id']])->fetch()));
}

/** The admin's max_upload_mb, never above PHP's own upload limits. */
function upload_limit_bytes(): int
{
    $mb = max(1, (int)app_setting('max_upload_mb'));
    return min($mb * 1024 * 1024, MAX_UPLOAD_BYTES * 2);
}
