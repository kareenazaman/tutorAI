<?php
/**
 * TutorAI — demo seed
 *   php db/seed.php                         (XAMPP: /Applications/XAMPP/bin/php db/seed.php)
 *   or open http://localhost/tutorai/db/seed.php  (only from this computer)
 *
 * Loads db/seed-data.json (exported from assets/js/data/mock-data.js and
 * lecture-content.js) into MySQL with the SAME ids the frontend uses:
 *   • demo student  maya.chen@university.ca  (usr_1001)
 *   • admin         owner@tutorai.app — Kareena Zaman (usr_9001)
 *   • the other sample students (so the admin console has data)
 *   • their courses, lectures, lecture_pages and activity
 *   • the demo student's quizzes and graded attempts (made by the mock store)
 * Every account's password is password_hash('Practise2026!').
 * Safe to re-run: the seeded rows are deleted and inserted again.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if (!in_array($ip, ['127.0.0.1', '::1'], true)) { http_response_code(403); exit('Run the seed from this computer only.'); }
    header('Content-Type: text/plain; charset=utf-8');
}

require_once dirname(__DIR__) . '/api/quiz_lib.php';   // the PHP grader (also loads db.php)
$gradeMismatches = [];
date_default_timezone_set('UTC');

const DEMO_PASSWORD = 'Practise2026!';

$data = json_decode(file_get_contents(__DIR__ . '/seed-data.json'), true, 512, JSON_THROW_ON_ERROR);
$num = fn(string $id): int => (int)substr($id, strpos($id, '_') + 1);
$dt = function (?string $iso): ?string {
    if (!$iso) return null;
    return (new DateTime($iso))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
};

$pdo = db();
$pdo->beginTransaction();
try {
    // Remove earlier seeded rows (courses, lectures, pages, activity… cascade with the users)
    $ids = array_map(fn($u) => $num($u['id']), $data['users']);
    $emails = array_map(fn($u) => strtolower($u['email']), $data['users']);
    $in = fn(array $a) => implode(',', array_fill(0, count($a), '?'));
    q('DELETE FROM users WHERE user_id IN (' . $in($ids) . ') OR email IN (' . $in($emails) . ')', [...$ids, ...$emails]);

    $hash = password_hash(DEMO_PASSWORD, PASSWORD_DEFAULT);
    // Seed data is created by the admin account (created_by on every seeded row)
    $adminId = $num(current(array_filter($data['users'], fn($u) => $u['role'] === 'admin'))['id']);
    $userStmt = $pdo->prepare('INSERT INTO users (user_id, role, first_name, last_name, email, password_hash, institution, program,
        year_of_study, bio, title, avatar_color, status, status_changed_at, created_at, last_login_at, created_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)');   // created_by set below, once the admin row exists
    foreach ($data['users'] as $u) {
        $userStmt->execute([
            $num($u['id']), $u['role'], $u['firstName'], $u['lastName'] ?? '', strtolower($u['email']), $hash,
            $u['institution'] ?? '', $u['program'] ?? '', $u['yearOfStudy'] ?? null, $u['bio'] ?? '', $u['title'] ?? null,
            $u['avatarColor'] ?? 'lavender', $u['status'] ?? 'active', $dt($u['statusChangedAt'] ?? null),
            $dt($u['createdAt']), $dt($u['lastLoginAt'] ?? null),
        ]);
    }
    q('UPDATE users SET created_by = ? WHERE user_id IN (' . $in($ids) . ')', [$adminId, ...$ids]);

    $courseStmt = $pdo->prepare('INSERT INTO courses (course_id, user_id, code, title, instructor, term, color, description, status, created_at, last_accessed_at, created_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($data['courses'] as $c) {
        $courseStmt->execute([
            $num($c['id']), $num($c['userId']), $c['code'], $c['title'], $c['instructor'] ?? '', $c['term'] ?? '',
            $c['color'] ?? 'lavender', mb_substr($c['description'] ?? '', 0, 500), $c['status'] ?? 'active',
            $dt($c['createdAt']), $dt($c['lastAccessedAt'] ?? null), $adminId,
        ]);
    }

    $lecStmt = $pdo->prepare('INSERT INTO lectures (lecture_id, course_id, title, lecture_number, topic, description, file_name,
        file_size_kb, storage_path, page_count, status, failure_reason, uploaded_at, created_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $pageStmt = $pdo->prepare('INSERT INTO lecture_pages (lecture_id, page_number, heading, body, created_at, created_by) VALUES (?, ?, ?, ?, ?, ?)');
    $pageTotal = 0;
    foreach ($data['lectures'] as $l) {
        $pages = $data['lecturePages'][$l['id']] ?? [];
        $topic = $data['lectureTopics'][$l['id']] ?? ($l['status'] === 'ready' ? $l['title'] : '');
        $lecStmt->execute([
            $num($l['id']), $num($l['courseId']), $l['title'], $l['lectureNumber'] ?? null, $topic, $l['description'] ?? '',
            $l['fileName'], (int)$l['fileSizeKb'], 'seed/' . $l['fileName'],   // demo rows: no PDF on disk
            $pages ? count($pages) : ($l['pageCount'] ?? null), $l['status'],
            $l['status'] === 'failed' ? ($l['failureReason'] ?? 'The file could not be read.') : null, $dt($l['uploadedAt']),
            $dt($l['uploadedAt']), $adminId,
        ]);
        foreach ($pages as $i => $p) {
            $pageStmt->execute([$num($l['id']), $i + 1, mb_substr($p['heading'], 0, 200), $p['body'], $dt($l['uploadedAt']), $adminId]);
            $pageTotal++;
        }
    }

    $actStmt = $pdo->prepare('INSERT INTO activity_log (activity_id, user_id, type, course_id, ref_id, title, created_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $acts = 0;
    foreach ($data['activity'] ?? [] as $a) {
        $actStmt->execute([$num($a['id']), $num($a['userId']), $a['type'], $a['courseId'] ? $num($a['courseId']) : null, $a['refId'] ?? null, $a['title'], $dt($a['createdAt']), $adminId]);
        $acts++;
    }

    // Quizzes (the demo student's, generated by the mock AI from the lecture text) with their questions
    $quizStmt = $pdo->prepare('INSERT INTO quizzes (quiz_id, user_id, course_id, quiz_title, source, difficulty, include_explanations, time_limit_min, created_at, created_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $qlStmt = $pdo->prepare('INSERT INTO quiz_lectures (quiz_id, lecture_id, created_at, created_by) VALUES (?, ?, ?, ?)');
    $qStmt = $pdo->prepare('INSERT INTO questions (quiz_id, position, question_type, question_text, options_json, correct_answer, explanation,
        lecture_id, page_number, topic, difficulty, created_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $json = fn($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $questionIds = [];   // mock question id ("q_12") => questions.question_id
    $owner = [];         // course id => user id
    foreach ($data['courses'] as $c) $owner[$c['id']] = $num($c['userId']);
    foreach ($data['quizzes'] ?? [] as $qz) {
        $qid = $num($qz['id']);
        $quizStmt->execute([$qid, $owner[$qz['courseId']], $num($qz['courseId']), $qz['title'], $qz['source'], $qz['difficulty'],
            ($qz['settings']['explanations'] ?? true) ? 1 : 0, $qz['settings']['timeLimitMin'] ?? null, $dt($qz['createdAt']), $adminId]);
        foreach ($qz['lectureIds'] as $l) $qlStmt->execute([$qid, $num($l), $dt($qz['createdAt']), $adminId]);
        foreach ($qz['questions'] as $i => $q) {
            $qStmt->execute([$qid, $i + 1, $q['type'], $q['prompt'], $q['options'] ? $json($q['options']) : null, $json($q['correct']),
                $q['explanation'] ?? '', $q['lectureId'] ? $num($q['lectureId']) : null, $q['page'] ?? null, $q['topic'] ?? '', $q['difficulty'] ?? 'medium', $dt($qz['createdAt']), $adminId]);
            $questionIds[$q['id']] = (int)$pdo->lastInsertId();
        }
    }

    // Attempts: answers as the mock store recorded them, GRADED HERE by the PHP grader
    $attStmt = $pdo->prepare('INSERT INTO attempts (attempt_id, quiz_id, user_id, status, current_index, flagged, question_order, shuffle_options,
        score, total, percent, started_at, submitted_at, results_viewed_at, created_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $ansStmt = $pdo->prepare('INSERT INTO attempt_answers (attempt_id, question_id, selected_answer, is_correct, points_awarded, feedback, created_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $mapQ = fn(string $mockId): string => 'q_' . $questionIds[$mockId];
    foreach ($data['attempts'] ?? [] as $at) {
        $aid = $num($at['id']);
        $answers = [];
        foreach ($at['answers'] as $mockQ => $v) if (isset($questionIds[$mockQ])) $answers[$mapQ($mockQ)] = $v;
        $questions = quiz_questions($num($at['quizId']));
        $g = $at['status'] === 'submitted' ? grade_attempt($questions, $answers) : null;
        if ($g && $g['percent'] !== (int)$at['percent']) $gradeMismatches[] = "{$at['id']}: JS {$at['percent']}% vs PHP {$g['percent']}%";
        $attStmt->execute([$aid, $num($at['quizId']), $num($at['userId']), $at['status'], $at['currentIndex'] ?? 0,
            json_encode(array_map($mapQ, $at['flagged'] ?? [])), json_encode(array_map($mapQ, $at['order'])), !empty($at['shuffleOptions']) ? 1 : 0,
            $g['score'] ?? null, count($questions), $g['percent'] ?? null, $dt($at['startedAt']), $dt($at['submittedAt'] ?? null), $dt($at['resultsViewedAt'] ?? null), $dt($at['startedAt']), $adminId]);
        $graded = $g ? array_column($g['perQuestion'], null, 'questionId') : [];
        foreach ($questions as $q) {
            $v = $answers[$q['id']] ?? null;
            $r = $graded[$q['id']] ?? null;
            if (!$r && !is_answered($q, $v)) continue;
            $ansStmt->execute([$aid, parse_id('q', $q['id']), is_answered($q, $v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : null,
                $r ? ($r['correct'] ? 1 : 0) : null, $r['points'] ?? 0, isset($r['feedback']) ? json_encode($r['feedback'], JSON_UNESCAPED_UNICODE) : null,
                $dt($at['startedAt']), $adminId]);
        }
    }

    // Admin settings rows are created by the admin
    q('UPDATE admin_settings SET created_by = ? WHERE created_by IS NULL', [$adminId]);

    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    echo 'Seed failed: ' . $e->getMessage() . PHP_EOL;
    exit(1);
}

printf("Seeded %d users, %d courses, %d lectures, %d lecture pages, %d activity rows, %d quizzes (%d questions).\n",
    count($data['users']), count($data['courses']), count($data['lectures']), $pageTotal, $acts, count($data['quizzes'] ?? []), count($questionIds));
printf("Seeded %d attempts — PHP grading matched the mock store's scores%s\n", count($data['attempts'] ?? []),
    $gradeMismatches ? ' EXCEPT: ' . implode('; ', $gradeMismatches) : ' for every submitted attempt.');
echo "Demo student: maya.chen@university.ca / " . DEMO_PASSWORD . "\n";
echo "Admin:        owner@tutorai.app / " . DEMO_PASSWORD . "\n";
