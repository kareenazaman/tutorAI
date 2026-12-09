<?php
/**
 * TutorAI — quiz attempts (owner only). Grading happens HERE, from questions.correct_answer.
 *   POST  attempts.php?action=start&quizId=qz_4001   { fresh }  resumes the open attempt, else starts one
 *   GET   attempts.php?action=get&id=att_1            in progress: questions WITHOUT answers
 *                                                    submitted:   questions WITH answers + explanations, results
 *   PATCH attempts.php?action=save&id=att_1           { answers, currentIndex, flagged }  (rejected after the time limit)
 *   POST  attempts.php?action=submit&id=att_1         grades and stores per-answer results
 *   POST  attempts.php?action=viewed&id=att_1         first time the results page opened → { firstView }
 *   GET   attempts.php?action=list[&status=&courseId=&limit=]
 *   GET   attempts.php?action=by-quiz&quizId=qz_4001
 */
declare(strict_types=1);
require_once __DIR__ . '/quiz_lib.php';

$user = require_login();
$uid = (int)$user['user_id'];

switch (action()) {
    case 'start':   require_method('POST');  start_attempt($user); break;
    case 'get':     require_method('GET');   get_attempt($user); break;
    case 'save':    require_method('PATCH'); save_attempt($user); break;
    case 'submit':  require_method('POST');  submit_attempt($user); break;
    case 'viewed':
        require_method('POST');
        $a = own_attempt($user, $_GET['id'] ?? '');
        if ($a['status'] !== 'submitted') json_error('This attempt hasn’t been submitted yet.', 409);
        // Atomic: only the first call sets it
        $first = q('UPDATE attempts SET results_viewed_at = ? WHERE attempt_id = ? AND results_viewed_at IS NULL', [now_db(), $a['attempt_id']])->rowCount() === 1;
        json_ok(['firstView' => $first, 'resultsViewedAt' => iso(q('SELECT results_viewed_at FROM attempts WHERE attempt_id = ?', [$a['attempt_id']])->fetchColumn())]);
    case 'list':
        require_method('GET');
        $where = ['a.user_id = ?', 'c.user_id = ?'];
        $params = [$uid, $uid];
        if (in_array($_GET['status'] ?? '', ['in_progress', 'submitted'], true)) { $where[] = 'a.status = ?'; $params[] = $_GET['status']; }
        if (!empty($_GET['courseId'])) { $where[] = 'qz.course_id = ?'; $params[] = own_course($user, $_GET['courseId'])['course_id']; }
        $limit = max(1, min(200, (int)($_GET['limit'] ?? 50)));
        $rows = q('SELECT a.* FROM attempts a JOIN quizzes qz ON qz.quiz_id = a.quiz_id JOIN courses c ON c.course_id = qz.course_id
                   WHERE ' . implode(' AND ', $where) . " ORDER BY COALESCE(a.submitted_at, a.started_at) DESC, a.attempt_id DESC LIMIT $limit", $params)->fetchAll();
        json_ok(array_map('attempt_summary', $rows));
    case 'by-quiz':
        require_method('GET');
        $qz = own_quiz($user, $_GET['quizId'] ?? '');
        $rows = q('SELECT * FROM attempts WHERE quiz_id = ? AND user_id = ? ORDER BY started_at DESC, attempt_id DESC', [$qz['quiz_id'], $uid])->fetchAll();
        json_ok(array_map('attempt_summary', $rows));
    default:
        json_error('Unknown action.', 404);
}

function quiz_limit(int $quizId): ?int
{
    $v = q('SELECT time_limit_min FROM quizzes WHERE quiz_id = ?', [$quizId])->fetchColumn();
    return $v === null || $v === false ? null : (int)$v;
}

/** True once the time limit (plus a little network grace) has run out. */
function past_deadline(array $a, int $graceSec = TIME_GRACE_SEC): bool
{
    $deadline = attempt_deadline($a, quiz_limit((int)$a['quiz_id']));
    if (!$deadline) return false;
    return (new DateTime($deadline, new DateTimeZone('UTC')))->modify("+$graceSec seconds") < new DateTime('now', new DateTimeZone('UTC'));
}

function attempt_summary(array $a): array
{
    $qz = q('SELECT quiz_title, course_id FROM quizzes WHERE quiz_id = ?', [$a['quiz_id']])->fetch();
    $types = q('SELECT question_id, question_type FROM questions WHERE quiz_id = ?', [$a['quiz_id']])->fetchAll(PDO::FETCH_KEY_PAIR);
    $answered = 0;
    foreach (q('SELECT question_id, selected_answer FROM attempt_answers WHERE attempt_id = ?', [$a['attempt_id']])->fetchAll() as $r) {
        if ($r['selected_answer'] !== null && isset($types[$r['question_id']])
            && is_answered(['type' => $types[$r['question_id']]], json_decode($r['selected_answer'], true))) $answered++;
    }
    $flagged = $a['flagged'] ? (json_decode($a['flagged'], true) ?: []) : [];
    return [
        'id' => pub_id('att', $a['attempt_id']), 'quizId' => pub_id('qz', $a['quiz_id']), 'quizTitle' => $qz ? $qz['quiz_title'] : 'Quiz',
        'course' => $qz ? course_ref((int)$qz['course_id']) : null, 'status' => $a['status'],
        'startedAt' => iso($a['started_at']), 'submittedAt' => iso($a['submitted_at']),
        'deadlineAt' => iso(attempt_deadline($a, quiz_limit((int)$a['quiz_id']))),
        'score' => $a['score'] === null ? null : (float)$a['score'] + 0, 'total' => $a['total'] === null ? null : (int)$a['total'],
        'percent' => $a['percent'] === null ? null : (int)round((float)$a['percent']), 'currentIndex' => (int)$a['current_index'],
        'answeredCount' => $answered, 'flaggedCount' => count($flagged),
        'timeTakenSec' => $a['submitted_at'] ? (new DateTime($a['submitted_at']))->getTimestamp() - (new DateTime($a['started_at']))->getTimestamp() : null,
    ];
}

function start_attempt(array $user): void
{
    $uid = (int)$user['user_id'];
    $qz = own_quiz($user, $_GET['quizId'] ?? '');
    $qid = (int)$qz['quiz_id'];
    $questionIds = array_map(fn($id) => pub_id('q', $id), q('SELECT question_id FROM questions WHERE quiz_id = ? ORDER BY position', [$qid])->fetchAll(PDO::FETCH_COLUMN));
    if (!$questionIds) json_invalid([], 'This quiz has no questions.');
    $fresh = !empty(read_json_body()['fresh']);
    publish_quiz($uid, $qz);   // starting a preview saves it

    $open = q("SELECT * FROM attempts WHERE quiz_id = ? AND user_id = ? AND status = 'in_progress' ORDER BY attempt_id DESC LIMIT 1", [$qid, $uid])->fetch();
    if ($open) {
        json_ok(['attempt' => attempt_out($open, quiz_limit($qid)), 'quiz' => public_quiz($qz, $uid, $open), 'resumed' => true]);
    }
    // First attempt keeps the quiz's order; retries shuffle questions and options
    $previous = (int)q('SELECT COUNT(*) FROM attempts WHERE quiz_id = ? AND user_id = ?', [$qid, $uid])->fetchColumn();
    q('INSERT INTO attempts (quiz_id, user_id, status, current_index, flagged, shuffle_options, total, started_at, created_by) VALUES (?, ?, \'in_progress\', 0, \'[]\', ?, ?, ?, ?)',
      [$qid, $uid, $previous > 0 ? 1 : 0, count($questionIds), now_db(), $uid]);
    $aid = (int)db()->lastInsertId();
    $order = $previous > 0 ? seeded_shuffle($questionIds, pub_id('att', $aid), fn($id) => $id) : $questionIds;
    q('UPDATE attempts SET question_order = ? WHERE attempt_id = ?', [json_encode($order), $aid]);
    $a = q('SELECT * FROM attempts WHERE attempt_id = ?', [$aid])->fetch();
    json_ok(['attempt' => attempt_out($a, quiz_limit($qid)), 'quiz' => public_quiz($qz, $uid, $a), 'resumed' => false, 'fresh' => $fresh]);
}

function get_attempt(array $user): void
{
    $uid = (int)$user['user_id'];
    $a = own_attempt($user, $_GET['id'] ?? '');
    $qz = q('SELECT * FROM quizzes WHERE quiz_id = ?', [$a['quiz_id']])->fetch();
    $limit = quiz_limit((int)$qz['quiz_id']);
    if ($a['status'] !== 'submitted') {
        // Still in progress: never any answers or explanations
        json_ok(['attempt' => attempt_out($a, $limit), 'quiz' => public_quiz($qz, $uid, $a), 'expired' => past_deadline($a, 0)]);
    }

    $attempt = attempt_out($a, $limit);
    $questions = array_column(quiz_questions((int)$qz['quiz_id']), null, 'id');
    $group = function (callable $keyOf, callable $label) use ($attempt, $questions) {
        $m = [];
        foreach ($attempt['perQuestion'] as $r) {
            $q = $questions[$r['questionId']] ?? null;
            if (!$q) continue;
            $k = (string)$keyOf($q);
            $m[$k] = $m[$k] ?? (['key' => $keyOf($q), 'points' => 0, 'total' => 0] + $label($q));
            $m[$k]['points'] += $r['points'];
            $m[$k]['total'] += 1;
        }
        $out = array_map(fn($g) => $g + ['percent' => js_round($g['points'] / $g['total'] * 100)], array_values($m));
        usort($out, fn($x, $y) => $x['percent'] <=> $y['percent']);
        return $out;
    };
    $lecture = function ($q) {
        $l = $q['lectureId'] ? q('SELECT title, lecture_number FROM lectures WHERE lecture_id = ?', [parse_id('lec', $q['lectureId'])])->fetch() : null;
        return ['lectureId' => $q['lectureId'], 'title' => $l ? $l['title'] : 'Removed lecture',
                'lectureNumber' => $l && $l['lecture_number'] !== null ? (int)$l['lecture_number'] : null];
    };
    $prev = q("SELECT attempt_id, percent, score, total, submitted_at FROM attempts
               WHERE quiz_id = ? AND user_id = ? AND status = 'submitted' AND submitted_at < ? ORDER BY submitted_at DESC LIMIT 1",
              [$a['quiz_id'], $uid, $a['submitted_at']])->fetch();
    json_ok([
        'attempt' => $attempt,
        // Submitted: now the correct answers and explanations may be shown
        'quiz' => quiz_row($qz, $uid) + ['questions' => array_values(array_filter(array_map(fn($id) => $questions[$id] ?? null, $attempt['order'])))],
        'previous' => $prev ? ['id' => pub_id('att', $prev['attempt_id']), 'percent' => (int)round((float)$prev['percent']),
                               'score' => (float)$prev['score'] + 0, 'total' => (int)$prev['total'], 'submittedAt' => iso($prev['submitted_at'])] : null,
        'byLecture' => $group(fn($q) => $q['lectureId'], $lecture),
        'byTopic' => $group(fn($q) => $q['topic'], fn($q) => ['topic' => $q['topic']]),
    ]);
}

function save_attempt(array $user): void
{
    $a = own_attempt($user, $_GET['id'] ?? '');
    if ($a['status'] !== 'in_progress') json_error('This attempt was already submitted.', 409);
    if (past_deadline($a)) json_error('Time is up for this attempt — submit it to see your results.', 409);
    $in = read_json_body();
    $questions = array_column(quiz_questions((int)$a['quiz_id']), null, 'id');
    $aid = (int)$a['attempt_id'];

    $pdo = db();
    $pdo->beginTransaction();
    if (isset($in['answers']) && is_array($in['answers'])) {
        q('DELETE FROM attempt_answers WHERE attempt_id = ?', [$aid]);
        $ins = $pdo->prepare('INSERT INTO attempt_answers (attempt_id, question_id, selected_answer, created_by) VALUES (?, ?, ?, ?)');
        foreach ($in['answers'] as $qid => $v) {
            $q = $questions[$qid] ?? null;
            if (!$q) continue;
            $clean = clean_answer($q, $v);
            if (!is_answered($q, $clean)) continue;
            $ins->execute([$aid, parse_id('q', $qid), json_encode($clean, JSON_UNESCAPED_UNICODE), (int)$user['user_id']]);
        }
    }
    if (isset($in['currentIndex']) && is_int($in['currentIndex'])) {
        q('UPDATE attempts SET current_index = ? WHERE attempt_id = ?', [max(0, min(count($questions) - 1, $in['currentIndex'])), $aid]);
    }
    if (isset($in['flagged']) && is_array($in['flagged'])) {
        $flagged = array_values(array_unique(array_filter($in['flagged'], fn($id) => is_string($id) && isset($questions[$id]))));
        q('UPDATE attempts SET flagged = ? WHERE attempt_id = ?', [json_encode($flagged), $aid]);
    }
    $pdo->commit();
    json_ok(['ok' => true, 'savedAt' => iso(now_db())]);
}

function submit_attempt(array $user): void
{
    $uid = (int)$user['user_id'];
    $own = own_attempt($user, $_GET['id'] ?? '');
    $pdo = db();
    $pdo->beginTransaction();
    // Lock the row so a double click can't grade twice
    $a = q('SELECT * FROM attempts WHERE attempt_id = ? FOR UPDATE', [$own['attempt_id']])->fetch();
    if ($a['status'] === 'submitted') {
        $pdo->commit();
        json_ok(['id' => pub_id('att', $a['attempt_id']), 'percent' => (int)round((float)$a['percent']), 'score' => (float)$a['score'] + 0,
                 'total' => (int)$a['total'], 'alreadySubmitted' => true]);
    }
    $aid = (int)$a['attempt_id'];
    $questions = quiz_questions((int)$a['quiz_id']);
    // Graded from the answers stored on the server (nothing saved after the time limit counts)
    $g = grade_attempt($questions, attempt_answers($aid));
    $up = $pdo->prepare('INSERT INTO attempt_answers (attempt_id, question_id, selected_answer, is_correct, points_awarded, feedback, created_by)
                         VALUES (?, ?, NULL, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE is_correct = VALUES(is_correct), points_awarded = VALUES(points_awarded), feedback = VALUES(feedback)');
    foreach ($g['perQuestion'] as $r) {
        $up->execute([$aid, parse_id('q', $r['questionId']), $r['correct'] ? 1 : 0, $r['points'],
                      isset($r['feedback']) ? json_encode($r['feedback'], JSON_UNESCAPED_UNICODE) : null, $uid]);
    }
    q("UPDATE attempts SET status = 'submitted', submitted_at = ?, score = ?, total = ?, percent = ?, timed_out = ? WHERE attempt_id = ?",
      [now_db(), $g['score'], $g['total'], $g['percent'], past_deadline($a, 0) ? 1 : 0, $aid]);
    $qz = q('SELECT quiz_title, course_id FROM quizzes WHERE quiz_id = ?', [$a['quiz_id']])->fetch();
    log_activity($uid, 'quiz_submitted', (int)$qz['course_id'], "Scored {$g['percent']}% on “{$qz['quiz_title']}”", pub_id('att', $aid));
    notify_user($uid, 'quiz', 'Quiz submitted', "You scored {$g['percent']}% on “{$qz['quiz_title']}”.",
                'pages/student/quiz-results.html?attempt=' . pub_id('att', $aid), $uid);
    $pdo->commit();
    json_ok(['id' => pub_id('att', $aid), 'percent' => $g['percent'], 'score' => $g['score'], 'total' => $g['total']]);
}
