<?php
/**
 * TutorAI — saved quizzes (owner only)
 *   GET    quizzes.php?action=list[&courseId=&status=&source=]   rows with attempt stats, never questions
 *   GET    quizzes.php?action=get&id=qz_4001                     questions WITHOUT answers or explanations
 *   POST   quizzes.php?action=create                             a generated quiz, WITH answers (from the quiz generator)
 *          { courseId, title, source, difficulty, explanations, timeLimitMin, lectureIds[],
 *            questions: [{ type, prompt, options[{id,text}], correct, explanation, lectureId, page, topic, difficulty }] }
 *   DELETE quizzes.php?action=delete&id=qz_4001                  also deletes its attempts
 * Questions are generated in the browser (mock AI) and only stored here; correct answers
 * never leave the server again until an attempt is submitted (see attempts.php).
 */
declare(strict_types=1);
require_once __DIR__ . '/quiz_lib.php';

$user = require_login();
$uid = (int)$user['user_id'];

switch (action()) {
    case 'list':
        require_method('GET');
        $where = 'qz.user_id = ? AND c.user_id = ?';
        $params = [$uid, $uid];
        if (!empty($_GET['courseId'])) { $where .= ' AND qz.course_id = ?'; $params[] = own_course($user, $_GET['courseId'])['course_id']; }
        if (!empty($_GET['source'])) { $where .= ' AND qz.source = ?'; $params[] = (string)$_GET['source']; }
        $rows = array_map(fn($qz) => quiz_row($qz, $uid),
            q("SELECT qz.* FROM quizzes qz JOIN courses c ON c.course_id = qz.course_id WHERE $where", $params)->fetchAll());
        if (!empty($_GET['status'])) $rows = array_values(array_filter($rows, fn($r) => $r['status'] === $_GET['status']));
        // In progress first, then most recently taken / created
        usort($rows, fn($a, $b) => (($b['status'] === 'in_progress') <=> ($a['status'] === 'in_progress'))
            ?: strcmp((string)($b['lastTakenAt'] ?? $b['createdAt']), (string)($a['lastTakenAt'] ?? $a['createdAt'])));
        json_ok($rows);
    case 'get':
        require_method('GET');
        json_ok(public_quiz(own_quiz($user, $_GET['id'] ?? ''), $uid));
    case 'create':
        require_method('POST');
        create_quiz($user);
    case 'delete':
        require_method('DELETE');
        $qz = own_quiz($user, $_GET['id'] ?? '');
        $removed = (int)q('SELECT COUNT(*) FROM attempts WHERE quiz_id = ?', [$qz['quiz_id']])->fetchColumn();
        q('DELETE FROM quizzes WHERE quiz_id = ?', [$qz['quiz_id']]);   // questions, attempts, answers cascade
        json_ok(['ok' => true, 'removedAttempts' => $removed]);
    default:
        json_error('Unknown action.', 404);
}

function create_quiz(array $user): void
{
    $uid = (int)$user['user_id'];
    $in = read_json_body();
    if (empty($in['courseId'])) json_invalid(['courseId' => 'Choose a course.'], 'Choose a course.');
    $course = own_course($user, $in['courseId']);
    $cid = (int)$course['course_id'];
    // Course isolation: every lecture (quiz and question level) must be a lecture of THIS course
    $courseLectures = array_map('intval', q('SELECT lecture_id FROM lectures WHERE course_id = ?', [$cid])->fetchAll(PDO::FETCH_COLUMN));
    $inCourse = fn($lec) => in_array(parse_id('lec', $lec), $courseLectures, true);

    $errors = [];
    $title = mb_substr(str_in($in, 'title'), 0, 255) ?: "{$course['code']} quiz";
    $source = in_array($in['source'] ?? '', QUIZ_SOURCES, true) ? $in['source'] : 'ai';
    $difficulty = in_array($in['difficulty'] ?? '', QUIZ_LEVELS, true) ? $in['difficulty'] : 'medium';
    $limit = $in['timeLimitMin'] ?? null;
    if ($limit === '' || $limit === null) $limit = null;
    elseif (filter_var($limit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 120]]) === false) $errors['timeLimitMin'] = 'Use 1–120 minutes, or no limit.';
    $lectureIds = array_values(array_unique(array_filter((array)($in['lectureIds'] ?? []), 'is_string')));
    foreach ($lectureIds as $l) if (!$inCourse($l)) $errors['lectureIds'] = 'Every lecture must belong to this course.';

    $questions = $in['questions'] ?? null;
    if (!is_array($questions) || !$questions) $errors['questions'] = 'This quiz has no questions.';
    elseif (count($questions) > 50) $errors['questions'] = 'A quiz can have at most 50 questions.';
    $clean = [];
    foreach (is_array($questions) ? array_values($questions) : [] as $i => $qq) {
        $n = $i + 1;
        $type = $qq['type'] ?? '';
        $prompt = trim((string)($qq['prompt'] ?? ''));
        $options = [];
        foreach ((array)($qq['options'] ?? []) as $o) {
            if (is_array($o) && isset($o['id'], $o['text'])) $options[] = ['id' => mb_substr((string)$o['id'], 0, 20), 'text' => mb_substr((string)$o['text'], 0, 1000)];
        }
        $ids = array_column($options, 'id');
        $correct = $qq['correct'] ?? null;
        if (!in_array($type, QUIZ_TYPES, true) || $prompt === '') { $errors['questions'] = "Question $n is incomplete."; break; }
        if ($type === 'short') {
            $kws = array_values(array_filter(array_map(fn($k) => mb_substr(trim((string)$k), 0, 80), (array)($correct['keywords'] ?? [])), 'strlen'));
            if (!$kws) { $errors['questions'] = "Question $n needs keywords."; break; }
            $correct = ['model' => mb_substr((string)($correct['model'] ?? $correct['modelAnswer'] ?? ''), 0, 2000), 'keywords' => $kws];
            $options = [];
        } else {
            $correct = array_values(array_unique(array_map('strval', (array)$correct)));
            if (count($options) < 2 || !$correct || array_diff($correct, $ids) || ($type !== 'multi' && count($correct) !== 1)) {
                $errors['questions'] = "Question $n has an invalid answer."; break;
            }
        }
        $lec = $qq['lectureId'] ?? null;
        if ($lec !== null && !$inCourse($lec)) { $errors['questions'] = "Question $n comes from another course."; break; }
        $page = $qq['page'] ?? null;
        $clean[] = [
            'type' => $type, 'prompt' => mb_substr($prompt, 0, 5000), 'options' => $options, 'correct' => $correct,
            'explanation' => mb_substr((string)($qq['explanation'] ?? ''), 0, 5000),
            'lectureId' => $lec ? parse_id('lec', $lec) : null,
            'page' => filter_var($page, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 9999]]) ?: null,
            'topic' => mb_substr(trim((string)($qq['topic'] ?? '')), 0, 120),
            'difficulty' => in_array($qq['difficulty'] ?? '', ['easy', 'medium', 'hard'], true) ? $qq['difficulty'] : 'medium',
        ];
    }
    if ($errors) json_invalid($errors);
    // Quiz lectures default to the lectures its questions come from
    if (!$lectureIds) $lectureIds = array_values(array_unique(array_filter(array_map(fn($q) => $q['lectureId'] ? pub_id('lec', $q['lectureId']) : null, $clean))));

    $json = fn($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $pdo = db();
    $pdo->beginTransaction();
    q('INSERT INTO quizzes (user_id, course_id, quiz_title, source, difficulty, include_explanations, time_limit_min) VALUES (?, ?, ?, ?, ?, ?, ?)',
      [$uid, $cid, $title, $source, $difficulty, ($in['explanations'] ?? true) === false ? 0 : 1, $limit === null ? null : (int)$limit]);
    $qid = (int)$pdo->lastInsertId();
    $ql = $pdo->prepare('INSERT INTO quiz_lectures (quiz_id, lecture_id) VALUES (?, ?)');
    foreach ($lectureIds as $l) $ql->execute([$qid, parse_id('lec', $l)]);
    $qs = $pdo->prepare('INSERT INTO questions (quiz_id, position, question_type, question_text, options_json, correct_answer, explanation,
                         lecture_id, page_number, topic, difficulty) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($clean as $i => $c) {
        $qs->execute([$qid, $i + 1, $c['type'], $c['prompt'], $c['options'] ? $json($c['options']) : null, $json($c['correct']),
                      $c['explanation'], $c['lectureId'], $c['page'], $c['topic'], $c['difficulty']]);
    }
    log_activity($uid, 'quiz_created', $cid, "Created “{$title}” (" . count($clean) . ' questions)', pub_id('qz', $qid));
    $pdo->commit();
    json_ok(quiz_row(q('SELECT * FROM quizzes WHERE quiz_id = ?', [$qid])->fetch(), $uid), 201);
}
