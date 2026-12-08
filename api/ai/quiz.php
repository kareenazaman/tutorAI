<?php
/**
 * TutorAI — quiz generation with OpenAI (saved straight to MySQL as a preview draft)
 *   POST ai/quiz.php?action=generate     { courseId, lectureIds[], count (5|10|15|20), difficulty, types[], explanations,
 *                                          timeLimitMin, source, focusTerms[], topics[], fromAttemptId, title }
 *   POST ai/quiz.php?action=regenerate&id=qz_…                     new questions, same settings (previews only)
 *   POST ai/quiz.php?action=swap&id=qz_…&questionId=q_…            one new question (previews only)
 * → the quiz with questions WITHOUT answers (answers never reach the browser before submit)
 *
 * Only pages of the quiz's own course are sent. The model returns JSON; every question is
 * validated (same rules as saved quizzes) and tagged with the lecture, page and topic of the
 * page it cites. An invalid reply is retried once.
 * No API key → 503 AI_NOT_CONFIGURED (the browser then uses its demo generator).
 */
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

const QUIZ_COUNTS = [5, 10, 15, 20];
const MAX_QUIZ_PAGES = 10;
const QUIZ_PAGE_CHARS = 1800;

require_method('POST');
$user = require_login();
$uid = (int)$user['user_id'];
require_ai_configured();
set_time_limit(120);

switch (action()) {
    case 'generate':   generate($user); break;
    case 'regenerate': regenerate($user, false); break;
    case 'swap':       regenerate($user, true); break;
    default:           json_error('Unknown action.', 404);
}

function generate(array $user): void
{
    $uid = (int)$user['user_id'];
    $in = read_json_body();
    if (empty($in['courseId'])) json_invalid(['courseId' => 'Choose a course.'], 'Choose a course.');
    $course = own_course($user, $in['courseId']);
    $cid = (int)$course['course_id'];
    $courseLectures = course_lecture_ids($cid);
    [$meta, $errors] = quiz_meta($in, $course, $courseLectures);
    $ready = array_map('intval', q("SELECT lecture_id FROM lectures WHERE course_id = ? AND status = 'ready'", [$cid])->fetchAll(PDO::FETCH_COLUMN));
    if (!$ready) json_invalid(['lectureIds' => 'Upload a lecture first — quizzes are made from lecture pages.'], "{$course['code']} has no ready lectures yet.");

    $count = (int)($in['count'] ?? 10);
    if (!in_array($count, QUIZ_COUNTS, true)) $errors['count'] = 'Choose 5, 10, 15 or 20 questions.';
    if (!in_array($in['difficulty'] ?? '', QUIZ_LEVELS, true)) $errors['difficulty'] = 'Choose easy, medium, hard or mixed.';
    $types = array_values(array_intersect(QUIZ_TYPES, (array)($in['types'] ?? [])));
    if (!$types) $errors['types'] = 'Choose at least one question type.';
    if ($errors) json_invalid($errors);

    $focus = array_slice(array_filter(array_map(fn($t) => mb_substr(trim((string)$t), 0, 60), (array)($in['focusTerms'] ?? [])), 'strlen'), 0, 12);
    $lectureIds = array_values(array_intersect($meta['lectureIds'], $ready));
    $priority = [];
    $titleHint = null;

    if ($meta['source'] === 'retry' && !empty($in['fromAttemptId'])) {
        // Pages behind the questions missed in that attempt (the student's own, same course)
        $a = own_attempt($user, $in['fromAttemptId']);
        $src = q('SELECT * FROM quizzes WHERE quiz_id = ?', [$a['quiz_id']])->fetch();
        if ($a['status'] !== 'submitted' || (int)$src['course_id'] !== $cid) json_error('Attempt not found', 404);
        $priority = q('SELECT DISTINCT q.lecture_id, q.page_number FROM attempt_answers aa JOIN questions q ON q.question_id = aa.question_id
                       WHERE aa.attempt_id = ? AND aa.is_correct = 0 AND q.lecture_id IS NOT NULL', [$a['attempt_id']])->fetchAll();
        if (!$priority) json_invalid(['fromAttemptId' => 'Nothing was missed — try a new quiz instead.'], 'You didn’t miss anything in that attempt.');
        $lectureIds = array_values(array_intersect(array_unique(array_map('intval', array_column($priority, 'lecture_id'))), $ready));
        $titleHint = "Practise what I missed: {$src['quiz_title']}";
    } elseif ($meta['source'] === 'weak-topics') {
        $all = topic_summary($uid, ['courseId' => $cid]);
        $wanted = array_filter((array)($in['topics'] ?? []), 'is_string');
        $topics = array_values(array_filter($all, fn($t) => $wanted ? in_array($t['topic'], $wanted, true) : $t['band'] === 'revise'));
        if (!$topics) json_invalid(['topics' => 'Every topic is at 65% or more — try a regular quiz.'], 'No topics need revision in this course.');
        foreach ($topics as $t) {
            foreach ($t['missedPages'] as $p) $priority[] = ['lecture_id' => parse_id('lec', $p['lectureId']), 'page_number' => $p['page']];
            if ($t['lectureId']) $lectureIds[] = parse_id('lec', $t['lectureId']);
        }
        $names = array_column($topics, 'topic');
        $byTopic = q("SELECT lecture_id, topic FROM lectures WHERE course_id = ? AND status = 'ready'", [$cid])->fetchAll();
        foreach ($byTopic as $l) if (in_array($l['topic'], $names, true)) $lectureIds[] = (int)$l['lecture_id'];
        $lectureIds = array_values(array_intersect(array_unique(array_merge($lectureIds, array_map('intval', array_column($priority, 'lecture_id')))), $ready));
        $titleHint = 'Practise: ' . implode(' & ', array_slice($names, 0, 2));
    }
    if (!$lectureIds) json_invalid(['lectureIds' => 'Choose at least one ready lecture.'], 'Choose at least one ready lecture.');

    [$clean, $err] = write_questions($course, $lectureIds, $priority, $focus, $count, $in['difficulty'], $types, $meta['explanations'], []);
    if ($err) ai_failed($err);

    if ($meta['title'] === '') {
        $titles = q('SELECT title FROM lectures WHERE lecture_id IN (' . implode(',', array_fill(0, count($lectureIds), '?')) . ')', $lectureIds)->fetchAll(PDO::FETCH_COLUMN);
        $meta['title'] = $titleHint ?? ($focus ? "{$course['code']}: " . implode(', ', array_slice($focus, 0, 3))
            : "{$course['code']}: " . (count($titles) === 1 ? $titles[0] : count($titles) . ' lectures'));
    }
    $meta['difficulty'] = $in['difficulty'];
    $meta['lectureIds'] = $lectureIds;
    purge_stale_drafts($uid);
    $qid = create_quiz_record($uid, $cid, $meta, $clean, true);
    $out = public_quiz(q('SELECT * FROM quizzes WHERE quiz_id = ?', [$qid])->fetch(), $uid);
    $out['notice'] = count($clean) < $count ? 'Only ' . count($clean) . " of $count questions could be written from this material." : null;
    json_ok($out, 201);
}

/** "Regenerate all" or "Swap" one question of a preview, with the same settings. */
function regenerate(array $user, bool $single): void
{
    $uid = (int)$user['user_id'];
    $qz = own_quiz($user, $_GET['id'] ?? '');
    if ($qz['status'] !== 'draft') json_error('Only a quiz preview can be changed.', 409);
    $course = q('SELECT * FROM courses WHERE course_id = ?', [$qz['course_id']])->fetch();
    $existing = q('SELECT question_id, position, question_type, question_text, difficulty FROM questions WHERE quiz_id = ? ORDER BY position', [$qz['quiz_id']])->fetchAll();
    $lectureIds = array_map('intval', q('SELECT lecture_id FROM quiz_lectures WHERE quiz_id = ?', [$qz['quiz_id']])->fetchAll(PDO::FETCH_COLUMN));
    $types = array_values(array_unique(array_column($existing, 'question_type'))) ?: ['mcq'];
    $exclude = array_column($existing, 'question_text');

    if ($single) {
        $old = null;
        foreach ($existing as $e) if ((int)$e['question_id'] === parse_id('q', $_GET['questionId'] ?? '')) $old = $e;
        if (!$old) json_error('Question not found', 404);
        $level = $qz['difficulty'] === 'mixed' ? $old['difficulty'] : $qz['difficulty'];
        [$clean, $err] = write_questions($course, $lectureIds, [], [], 1, $level, [$old['question_type']], (bool)$qz['include_explanations'], $exclude);
        if ($err) ai_failed($err);
        $pdo = db();
        $pdo->beginTransaction();
        q('DELETE FROM questions WHERE question_id = ?', [$old['question_id']]);
        $newId = insert_questions((int)$qz['quiz_id'], [$clean[0]], (int)$old['position'])[0];
        $pdo->commit();
        json_ok(question_public(question_full(q('SELECT * FROM questions WHERE question_id = ?', [$newId])->fetch())));
    }
    [$clean, $err] = write_questions($course, $lectureIds, [], [], count($existing), $qz['difficulty'], $types, (bool)$qz['include_explanations'], $exclude);
    if ($err) ai_failed($err);
    $pdo = db();
    $pdo->beginTransaction();
    q('DELETE FROM questions WHERE quiz_id = ?', [$qz['quiz_id']]);
    insert_questions((int)$qz['quiz_id'], $clean);
    $pdo->commit();
    json_ok(public_quiz($qz, $uid));
}

/** 503 with a friendly message; details go to the PHP log only. */
function ai_failed(string $why): void
{
    error_log("[TutorAI] quiz generation failed: $why");
    json_error('The AI couldn’t write this quiz just now. Please try again.', 503);
}

/**
 * Choose up to MAX_QUIZ_PAGES pages of the course (priority pages first, then pages matching the
 * focus terms, then spread across the chosen lectures), ask OpenAI for JSON questions, validate.
 * → [clean questions, null] or [null, reason]
 */
function write_questions(array $course, array $lectureIds, array $priority, array $focus, int $count, string $difficulty,
                         array $types, bool $explanations, array $exclude): array
{
    $cid = (int)$course['course_id'];
    $pages = course_pages($cid, $lectureIds);                         // course-only, ready lectures only
    $pages = array_values(array_filter($pages, fn($p) => mb_strlen(trim($p['body'])) >= 40));
    if (!$pages) return [null, 'no page text'];
    $key = fn($lid, $pg) => "$lid|$pg";
    $byKey = [];
    foreach ($pages as $p) $byKey[$key($p['lecture_id'], $p['page_number'])] = $p;

    $chosen = [];
    $add = function ($k) use (&$chosen, $byKey) { if (isset($byKey[$k]) && !isset($chosen[$k]) && count($chosen) < MAX_QUIZ_PAGES) $chosen[$k] = $byKey[$k]; };
    foreach ($priority as $p) $add($key((int)$p['lecture_id'], (int)$p['page_number']));
    if ($focus) foreach (matching_pages($cid, implode(' ', $focus), $lectureIds, MAX_QUIZ_PAGES) as $m) $add($key((int)$m['lecture_id'], (int)$m['page_number']));
    $step = max(1, (int)floor(count($pages) / MAX_QUIZ_PAGES));
    for ($i = 0; $i < count($pages); $i += $step) $add($key($pages[$i]['lecture_id'], $pages[$i]['page_number']));
    foreach ($pages as $p) $add($key($p['lecture_id'], $p['page_number']));
    $chosen = array_values($chosen);

    $refs = [];
    $material = '';
    foreach ($chosen as $i => $p) {
        $ref = 'P' . ($i + 1);
        $refs[$ref] = $p;
        $material .= "\n--- [$ref] " . lecture_label($p) . ", p. {$p['page_number']}" . ($p['heading'] !== '' ? " — {$p['heading']}" : '') . " ---\n"
            . mb_substr($p['body'], 0, QUIZ_PAGE_CHARS) . "\n";
    }
    $levels = $difficulty === 'mixed' ? 'a mix of easy, medium and hard' : $difficulty;
    $shapes = [
        'mcq' => '"mcq": 4 options with ids "a","b","c","d"; "correct": ["<one id>"]',
        'multi' => '"multi": 4 options with ids "a","b","c","d"; "correct": 2 or 3 ids',
        'true_false' => '"true_false": options exactly [{"id":"t","text":"True"},{"id":"f","text":"False"}]; "correct": ["t"] or ["f"]',
        'short' => '"short": "options": []; "correct": {"model": "<1–2 sentence model answer>", "keywords": ["<2–5 key words from the page>"]}',
    ];
    $system = "You write practice quiz questions for university students in {$course['code']} — {$course['title']}.\n"
        . "Use ONLY the lecture pages below; every question must be answerable from one of them. Do not use outside knowledge.\n"
        . "Return a JSON object: {\"questions\": [ … exactly $count questions … ]}. Each question:\n"
        . "{\"type\", \"prompt\", \"options\": [{\"id\",\"text\"}], \"correct\", \"explanation\", \"page\": \"P<n>\", \"difficulty\": \"easy|medium|hard\"}\n"
        . "Allowed types and their shape:\n- " . implode("\n- ", array_map(fn($t) => $shapes[$t], $types)) . "\n"
        . "Rules: use a variety of the allowed types; difficulty: $levels; \"page\" is the [P<n>] label of the page the question comes from; "
        . ($explanations ? 'the explanation says why the answer is right in 1–2 sentences; ' : 'explanation may be empty; ')
        . "wrong options must be plausible; no \"all of the above\"; prompts can use Markdown.\n"
        . ($focus ? 'Focus on: ' . implode(', ', $focus) . ".\n" : '')
        . ($priority ? "The first pages are ones the student got wrong before — favour them.\n" : '')
        . ($exclude ? "Do not repeat these questions:\n- " . implode("\n- ", array_map(fn($e) => mb_substr($e, 0, 160), array_slice($exclude, 0, 25))) . "\n" : '')
        . "\nLecture pages:\n$material";

    $courseLectures = course_lecture_ids($cid);
    $best = [];
    for ($try = 1; $try <= 2; $try++) {
        $messages = [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => "Write the $count questions now as JSON."]];
        if ($try === 2) $messages[] = ['role' => 'user', 'content' => 'Your previous reply was not valid. Reply with ONLY the JSON object in exactly the shape described.'];
        $data = decode_json_reply(openai_chat($messages, min(4000, 350 + $count * 220), 60, true, 0.4));
        $valid = [];
        foreach ((array)($data['questions'] ?? []) as $raw) {
            if (!is_array($raw) || !in_array($raw['type'] ?? '', $types, true)) continue;
            $p = $refs[strtoupper(trim((string)($raw['page'] ?? '')))] ?? null;
            if (!$p) continue;                                           // must cite one of the pages sent
            $raw['lectureId'] = pub_id('lec', $p['lecture_id']);         // tagged from the page, not trusted from the model
            $raw['page'] = (int)$p['page_number'];
            $raw['topic'] = $p['topic'] ?: $p['title'];
            if ($difficulty !== 'mixed') $raw['difficulty'] = $difficulty;
            [$c, $err] = clean_question($raw, $courseLectures);
            if ($c && !in_array($c['prompt'], $exclude, true)) $valid[] = $c;
        }
        if (count($valid) > count($best)) $best = $valid;
        if (count($best) >= $count) break;                            // valid: no retry needed
        error_log("[TutorAI] quiz reply attempt $try: " . count($valid) . " of $count valid questions");
    }
    if (!$best) return [null, 'no valid questions'];
    return [array_slice($best, 0, $count), null];
}
