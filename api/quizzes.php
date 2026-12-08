<?php
/**
 * TutorAI — quizzes (owner only)
 *   GET    quizzes.php?action=list[&courseId=&status=&source=]   saved quizzes with attempt stats (no drafts, no questions)
 *   GET    quizzes.php?action=get&id=qz_4001                     questions WITHOUT answers or explanations (drafts too: the preview)
 *   POST   quizzes.php?action=create                             a quiz from the DEMO generator (no API key); { …, draft: true } for a preview
 *   PATCH  quizzes.php?action=save&id=qz_4001                    { title? } a draft becomes a saved quiz
 *   PUT    quizzes.php?action=replace-questions&id=…             demo generator: new questions for a draft ("Regenerate all")
 *   PUT    quizzes.php?action=replace-question&id=…&questionId=… demo generator: one new question for a draft ("Swap")
 *   DELETE quizzes.php?action=delete&id=qz_4001                  also deletes its attempts
 * With an OpenAI key, quizzes are written by api/ai/quiz.php instead; either way the
 * correct answers stay here until an attempt is submitted (see attempts.php).
 */
declare(strict_types=1);
require_once __DIR__ . '/quiz_lib.php';

$user = require_login();
$uid = (int)$user['user_id'];

switch (action()) {
    case 'list':
        require_method('GET');
        $where = "qz.user_id = ? AND c.user_id = ? AND qz.status = 'ready'";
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
    case 'save':
        require_method('PATCH');
        $qz = own_quiz($user, $_GET['id'] ?? '');
        $title = mb_substr(str_in(read_json_body(), 'title'), 0, 120);
        if ($title !== '') q('UPDATE quizzes SET quiz_title = ? WHERE quiz_id = ?', [$title, $qz['quiz_id']]);
        publish_quiz($uid, q('SELECT * FROM quizzes WHERE quiz_id = ?', [$qz['quiz_id']])->fetch());
        json_ok(quiz_row(q('SELECT * FROM quizzes WHERE quiz_id = ?', [$qz['quiz_id']])->fetch(), $uid));
    case 'replace-questions':
    case 'replace-question':
        require_method('PUT');
        replace_questions($user, action() === 'replace-question');
    case 'delete':
        require_method('DELETE');
        $qz = own_quiz($user, $_GET['id'] ?? '');
        $removed = (int)q('SELECT COUNT(*) FROM attempts WHERE quiz_id = ?', [$qz['quiz_id']])->fetchColumn();
        q('DELETE FROM quizzes WHERE quiz_id = ?', [$qz['quiz_id']]);   // questions, attempts, answers cascade
        json_ok(['ok' => true, 'removedAttempts' => $removed]);
    default:
        json_error('Unknown action.', 404);
}

/** Clean a list of questions or stop with a 422 naming the first bad one. */
function clean_all($questions, array $courseLectureIds): array
{
    if (!is_array($questions) || !$questions) json_invalid(['questions' => 'This quiz has no questions.']);
    if (count($questions) > 50) json_invalid(['questions' => 'A quiz can have at most 50 questions.']);
    $clean = [];
    foreach (array_values($questions) as $i => $qq) {
        [$c, $err] = clean_question($qq, $courseLectureIds);
        if ($err) json_invalid(['questions' => 'Question ' . ($i + 1) . " $err."]);
        $clean[] = $c;
    }
    return $clean;
}

function create_quiz(array $user): void
{
    $uid = (int)$user['user_id'];
    $in = read_json_body();
    if (empty($in['courseId'])) json_invalid(['courseId' => 'Choose a course.'], 'Choose a course.');
    $course = own_course($user, $in['courseId']);
    $cid = (int)$course['course_id'];
    // Course isolation: every lecture (quiz and question level) must be a lecture of THIS course
    $lectures = course_lecture_ids($cid);
    [$meta, $errors] = quiz_meta($in, $course, $lectures);
    if ($errors) json_invalid($errors);
    $clean = clean_all($in['questions'] ?? null, $lectures);
    $meta['title'] = $meta['title'] ?: "{$course['code']} quiz";
    $draft = !empty($in['draft']);
    if ($draft) purge_stale_drafts($uid);
    $qid = create_quiz_record($uid, $cid, $meta, $clean, $draft);
    $qz = q('SELECT * FROM quizzes WHERE quiz_id = ?', [$qid])->fetch();
    // A draft goes straight to the preview: questions, never answers
    json_ok($draft ? public_quiz($qz, $uid) : quiz_row($qz, $uid), 201);
}

function replace_questions(array $user, bool $single): void
{
    $uid = (int)$user['user_id'];
    $qz = own_quiz($user, $_GET['id'] ?? '');
    if ($qz['status'] !== 'draft') json_error('Only a quiz preview can be changed.', 409);
    $lectures = course_lecture_ids((int)$qz['course_id']);
    $in = read_json_body();
    $pdo = db();
    if ($single) {
        $old = q('SELECT question_id, position FROM questions WHERE quiz_id = ? AND question_id = ?',
                 [$qz['quiz_id'], parse_id('q', $_GET['questionId'] ?? '')])->fetch();
        if (!$old) json_error('Question not found', 404);
        $clean = clean_all([$in['question'] ?? null], $lectures);
        $pdo->beginTransaction();
        q('DELETE FROM questions WHERE question_id = ?', [$old['question_id']]);
        $newId = insert_questions((int)$qz['quiz_id'], $clean, (int)$old['position'])[0];
        $pdo->commit();
        json_ok(question_public(question_full(q('SELECT * FROM questions WHERE question_id = ?', [$newId])->fetch())));
    }
    $clean = clean_all($in['questions'] ?? null, $lectures);
    $pdo->beginTransaction();
    q('DELETE FROM questions WHERE quiz_id = ?', [$qz['quiz_id']]);
    insert_questions((int)$qz['quiz_id'], $clean);
    $pdo->commit();
    json_ok(public_quiz($qz, $uid));
}
