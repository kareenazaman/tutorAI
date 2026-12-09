<?php
/**
 * TutorAI — quizzes, grading and learning stats (PHP port of assets/js/services/quiz-engine.js)
 *
 * Answer values:   mcq / true_false 'optionId' · multi ['optionId', …] (all-or-nothing)
 *                  short 'free text' (keyword grading, partial credit)
 * Short answers:   required = min(3, keywords) · 1 point if matched ≥ required,
 *                  0.5 if matched ≥ required / 2, else 0
 * Bands:           strong ≥ 80 · okay 65–79 · revise < 65
 * Progress:        ready lectures with ≥ 1 question in a submitted attempt ÷ ready lectures
 * Mastery:         mean, over those lectures, of the lecture's best per-attempt percentage
 *                  (each question credits its OWN lecture_id)
 */
declare(strict_types=1);
require_once __DIR__ . '/helpers.php';

const QUIZ_TYPES = ['mcq', 'multi', 'true_false', 'short'];
const QUIZ_LEVELS = ['easy', 'medium', 'hard', 'mixed'];
const QUIZ_SOURCES = ['ai', 'lecture', 'weak-topics', 'retry'];
const SHORT_MAX = 600;
const TIME_GRACE_SEC = 30;       // network slack after a time limit runs out

function band(?float $pct): ?string
{
    if ($pct === null) return null;
    return $pct >= 80 ? 'strong' : ($pct >= 65 ? 'okay' : 'revise');
}

/** JS Math.round for positive numbers (0.5 rounds up). */
function js_round(float $x): int { return (int)floor($x + 0.5); }

function avg_or_null(array $nums): ?float { return $nums ? array_sum($nums) / count($nums) : null; }

/* ---- Questions ------------------------------------------------------------ */

/** questions row → full question (WITH answer). Only ever sent after submission. */
function question_full(array $r): array
{
    return [
        'id' => pub_id('q', $r['question_id']), 'type' => $r['question_type'], 'prompt' => $r['question_text'],
        'options' => $r['options_json'] ? (json_decode($r['options_json'], true) ?: []) : [],
        'correct' => json_decode($r['correct_answer'], true),
        'explanation' => $r['explanation'] ?? '',
        'lectureId' => pub_id('lec', $r['lecture_id']), 'page' => $r['page_number'] === null ? null : (int)$r['page_number'],
        'topic' => $r['topic'], 'difficulty' => $r['difficulty'],
    ];
}

/** Deterministic order for a seed (same seed → same order, across reloads). */
function seeded_shuffle(array $items, string $seed, callable $keyOf): array
{
    usort($items, fn($a, $b) => strcmp(md5($seed . ':' . $keyOf($a)), md5($seed . ':' . $keyOf($b))));
    return $items;
}

/** The only question shape sent before submission: no correct answer, explanation, model answer or keywords. */
function question_public(array $q, ?string $optionSeed = null): array
{
    $options = array_map(fn($o) => ['id' => $o['id'], 'text' => $o['text']], $q['options'] ?? []);
    if ($optionSeed !== null && in_array($q['type'], ['mcq', 'multi'], true)) {
        $options = seeded_shuffle($options, $optionSeed . ':' . $q['id'], fn($o) => $o['id']);
    }
    $out = [
        'id' => $q['id'], 'type' => $q['type'], 'prompt' => $q['prompt'], 'options' => $options,
        'lectureId' => $q['lectureId'], 'page' => $q['page'], 'topic' => $q['topic'], 'difficulty' => $q['difficulty'],
    ];
    if ($q['type'] === 'short') $out['maxLength'] = SHORT_MAX;
    return $out;
}

/** All questions of a quiz, in position order (full, with answers — server-side use). */
function quiz_questions(int $quizId): array
{
    return array_map('question_full', q('SELECT * FROM questions WHERE quiz_id = ? ORDER BY position', [$quizId])->fetchAll());
}

/* ---- Grading ---------------------------------------------------------------- */

function is_answered(array $q, $value): bool
{
    if ($q['type'] === 'multi') return is_array($value) && count($value) > 0;
    if ($q['type'] === 'short') return is_string($value) && trim($value) !== '';
    return is_string($value) && $value !== '';
}

function grade_words(string $s): array
{
    return preg_split('/\s+/', preg_replace('/[^a-z0-9\s-]/', ' ', mb_strtolower($s, 'UTF-8')), -1, PREG_SPLIT_NO_EMPTY);
}

function grade_stem(string $w): string
{
    return preg_replace('/(ing|ed|es|s)$/', '', preg_replace('/(ies)$/', 'y', $w));
}

/** → [questionId, answered, correct, points (0 | 0.5 | 1), feedback?] — same rules as gradeQuestion() in quiz-engine.js */
function grade_question(array $q, $value): array
{
    $answered = is_answered($q, $value);
    $base = ['questionId' => $q['id'], 'answered' => $answered];
    if ($q['type'] === 'short') {
        $kws = array_values($q['correct']['keywords'] ?? []);
        if (!$answered) {
            return $base + ['correct' => false, 'points' => 0, 'feedback' => ['matched' => [], 'missing' => $kws, 'required' => min(3, count($kws))]];
        }
        $answerWords = grade_words($value);
        $stems = array_flip(array_map('grade_stem', $answerWords));
        $answerText = ' ' . implode(' ', $answerWords) . ' ';
        $matched = array_values(array_filter($kws, function ($k) use ($stems, $answerText) {
            $kw = grade_words((string)$k);
            if (count($kw) > 1) {
                if (strpos($answerText, ' ' . implode(' ', $kw) . ' ') !== false) return true;
                foreach ($kw as $w) if (!isset($stems[grade_stem($w)])) return false;
                return true;
            }
            return isset($stems[grade_stem($kw[0] ?? '')]);
        }));
        $required = max(1, min(3, count($kws)));
        $n = count($matched);
        $points = $n >= $required ? 1 : ($n >= $required / 2 ? 0.5 : 0);
        return $base + ['correct' => $points === 1, 'points' => $points,
                        'feedback' => ['matched' => $matched, 'missing' => array_values(array_diff($kws, $matched)), 'required' => $required]];
    }
    if (!$answered) return $base + ['correct' => false, 'points' => 0];
    $correct = (array)$q['correct'];
    if ($q['type'] === 'multi') {
        $want = $correct; sort($want);
        $got = array_values(array_unique(array_map('strval', $value))); sort($got);
        $ok = $want === $got;
    } else {
        $ok = in_array($value, $correct, true);
    }
    return $base + ['correct' => $ok, 'points' => $ok ? 1 : 0];
}

/** → [perQuestion, score, total, percent] */
function grade_attempt(array $questions, array $answers): array
{
    $per = array_map(fn($q) => grade_question($q, $answers[$q['id']] ?? null), $questions);
    $score = array_sum(array_column($per, 'points'));
    $total = count($questions);
    return ['perQuestion' => $per, 'score' => $score, 'total' => $total, 'percent' => $total ? js_round($score / $total * 100) : 0];
}

/** Clean an answer for a question (unknown option ids dropped, short answers capped). */
function clean_answer(array $q, $v)
{
    $ids = array_column($q['options'] ?? [], 'id');
    if ($q['type'] === 'multi') return is_array($v) ? array_values(array_unique(array_filter(array_map('strval', $v), fn($o) => in_array($o, $ids, true)))) : [];
    if ($q['type'] === 'short') return mb_substr(is_scalar($v) ? (string)$v : '', 0, SHORT_MAX);
    return is_string($v) && in_array($v, $ids, true) ? $v : '';
}

/* ---- Ownership -------------------------------------------------------------- */

/** The quiz if its course belongs to this user, else 404. */
function own_quiz(array $user, $quizId): array
{
    $id = parse_id('qz', $quizId);
    $qz = $id ? q('SELECT qz.* FROM quizzes qz JOIN courses c ON c.course_id = qz.course_id
                   WHERE qz.quiz_id = ? AND qz.user_id = ? AND c.user_id = ?', [$id, $user['user_id'], $user['user_id']])->fetch() : null;
    if (!$qz) json_error('Quiz not found', 404);
    return $qz;
}

/** The attempt if it is this user's (and the quiz still is), else 404. */
function own_attempt(array $user, $attemptId): array
{
    $id = parse_id('att', $attemptId);
    $a = $id ? q('SELECT a.* FROM attempts a JOIN quizzes qz ON qz.quiz_id = a.quiz_id JOIN courses c ON c.course_id = qz.course_id
                  WHERE a.attempt_id = ? AND a.user_id = ? AND c.user_id = ?', [$id, $user['user_id'], $user['user_id']])->fetch() : null;
    if (!$a) json_error('Attempt not found', 404);
    return $a;
}

/* ---- Rows sent to the browser ------------------------------------------------- */

function course_ref(int $courseId): ?array
{
    $c = q('SELECT course_id, code, title, color FROM courses WHERE course_id = ?', [$courseId])->fetch();
    return $c ? ['id' => pub_id('crs', $c['course_id']), 'code' => $c['code'], 'title' => $c['title'], 'color' => $c['color']] : null;
}

/** Quiz metadata + derived attempt stats for this user (never questions). Mirrors quizRow() in api.js. */
function quiz_row(array $qz, int $uid): array
{
    $qid = (int)$qz['quiz_id'];
    $lectures = q('SELECT l.lecture_id, l.title, l.lecture_number, l.status, l.topic FROM quiz_lectures ql
                   JOIN lectures l ON l.lecture_id = ql.lecture_id WHERE ql.quiz_id = ? ORDER BY l.lecture_number IS NULL, l.lecture_number, l.lecture_id', [$qid])->fetchAll();
    $lecOut = array_map(fn($l) => ['id' => pub_id('lec', $l['lecture_id']), 'title' => $l['title'],
        'lectureNumber' => $l['lecture_number'] === null ? null : (int)$l['lecture_number'], 'status' => $l['status']], $lectures);
    $types = q('SELECT DISTINCT question_type FROM questions WHERE quiz_id = ?', [$qid])->fetchAll(PDO::FETCH_COLUMN);
    $count = (int)q('SELECT COUNT(*) FROM questions WHERE quiz_id = ?', [$qid])->fetchColumn();
    $done = q("SELECT attempt_id, percent, submitted_at FROM attempts WHERE quiz_id = ? AND user_id = ? AND status = 'submitted'
               ORDER BY submitted_at, attempt_id", [$qid, $uid])->fetchAll();
    $open = q("SELECT attempt_id FROM attempts WHERE quiz_id = ? AND user_id = ? AND status = 'in_progress' LIMIT 1", [$qid, $uid])->fetchColumn();
    $best = $done ? max(array_map(fn($a) => (int)round((float)$a['percent']), $done)) : null;
    $last = $done ? end($done) : null;
    return [
        'id' => pub_id('qz', $qid), 'courseId' => pub_id('crs', $qz['course_id']), 'title' => $qz['quiz_title'],
        'source' => $qz['source'], 'lectureIds' => array_column($lecOut, 'id'), 'difficulty' => $qz['difficulty'],
        'settings' => ['count' => $count, 'types' => $types, 'explanations' => (bool)$qz['include_explanations'],
                       'timeLimitMin' => $qz['time_limit_min'] === null ? null : (int)$qz['time_limit_min']],
        'createdAt' => iso($qz['created_at']),
        'course' => course_ref((int)$qz['course_id']),
        'lectures' => $lecOut,
        'topic' => $lectures ? ($lectures[0]['topic'] ?: $lectures[0]['title']) : null,
        'questionCount' => $count,
        'status' => $open ? 'in_progress' : ($done ? 'completed' : 'not_started'),
        'attemptCount' => count($done),
        'bestScore' => $best,
        'lastScore' => $last ? (int)round((float)$last['percent']) : null,
        'lastTakenAt' => $last ? iso($last['submitted_at']) : null,
        'latestAttemptId' => $last ? pub_id('att', $last['attempt_id']) : null,
        'inProgressAttemptId' => $open ? pub_id('att', $open) : null,
        // older views read these aliases
        'score' => $best, 'completedAt' => $last ? iso($last['submitted_at']) : null, 'lecture' => $lecOut[0] ?? null,
    ];
}

/** Stored answers of an attempt: questionId => value */
function attempt_answers(int $attemptId): array
{
    $out = [];
    foreach (q('SELECT question_id, selected_answer FROM attempt_answers WHERE attempt_id = ?', [$attemptId])->fetchAll() as $r) {
        if ($r['selected_answer'] !== null) $out[pub_id('q', $r['question_id'])] = json_decode($r['selected_answer'], true);
    }
    return $out;
}

function attempt_deadline(array $a, ?int $limitMin): ?string
{
    if (!$limitMin) return null;
    return (new DateTime($a['started_at'], new DateTimeZone('UTC')))->modify("+$limitMin minutes")->format('Y-m-d H:i:s.v');
}

/** Attempt object as api.js uses it. perQuestion only once submitted. */
function attempt_out(array $a, ?int $limitMin): array
{
    $id = (int)$a['attempt_id'];
    $out = [
        'id' => pub_id('att', $id), 'quizId' => pub_id('qz', $a['quiz_id']), 'userId' => pub_id('usr', $a['user_id']),
        'status' => $a['status'], 'answers' => (object)attempt_answers($id), 'currentIndex' => (int)$a['current_index'],
        'flagged' => $a['flagged'] ? (json_decode($a['flagged'], true) ?: []) : [],
        'order' => $a['question_order'] ? (json_decode($a['question_order'], true) ?: []) : [],
        'shuffleOptions' => (bool)$a['shuffle_options'],
        'startedAt' => iso($a['started_at']), 'deadlineAt' => iso(attempt_deadline($a, $limitMin)),
        'submittedAt' => iso($a['submitted_at']), 'resultsViewedAt' => iso($a['results_viewed_at']),
        'score' => $a['score'] === null ? null : (float)$a['score'] + 0, 'total' => $a['total'] === null ? null : (int)$a['total'],
        'percent' => $a['percent'] === null ? null : (int)round((float)$a['percent']), 'timedOut' => (bool)$a['timed_out'],
        'perQuestion' => [],
    ];
    if ($a['status'] === 'submitted') {
        $rows = q('SELECT question_id, selected_answer, is_correct, points_awarded, feedback FROM attempt_answers WHERE attempt_id = ?', [$id])->fetchAll();
        $by = [];
        foreach ($rows as $r) $by[pub_id('q', $r['question_id'])] = $r;
        foreach ($out['order'] as $qid) {
            $r = $by[$qid] ?? null;
            if (!$r) continue;
            $pq = ['questionId' => $qid, 'answered' => $r['selected_answer'] !== null, 'correct' => (bool)$r['is_correct'], 'points' => (float)$r['points_awarded'] + 0];
            if ($r['feedback'] !== null) $pq['feedback'] = json_decode($r['feedback'], true);
            $out['perQuestion'][] = $pq;
        }
    }
    return $out;
}

/** Quiz with questions WITHOUT answers, in the attempt's order. */
function public_quiz(array $qz, int $uid, ?array $attempt = null): array
{
    $questions = quiz_questions((int)$qz['quiz_id']);
    $byId = array_column($questions, null, 'id');
    $order = $attempt && $attempt['question_order'] ? array_values(array_filter(json_decode($attempt['question_order'], true), fn($id) => isset($byId[$id]))) : array_keys($byId);
    $seed = $attempt && $attempt['shuffle_options'] ? pub_id('att', $attempt['attempt_id']) : null;
    return quiz_row($qz, $uid) + ['questions' => array_map(fn($id) => question_public($byId[$id], $seed), $order)];
}

/* ---- Results by lecture / topic (submitted attempts) -------------------------- */

/**
 * key => [[attemptId, quizId, courseId, percent, points, total, submittedAt], …] oldest first.
 * $by = 'lecture' (questions.lecture_id) or 'topic' ("courseId|topic").
 * $f = [courseId (int), from, to] (DATETIME strings)
 */
function group_results(int $uid, string $by, array $f = []): array
{
    $key = $by === 'lecture' ? 'q.lecture_id' : "CONCAT(qz.course_id, '|', q.topic)";
    $where = ["a.user_id = ?", "a.status = 'submitted'", $by === 'lecture' ? 'q.lecture_id IS NOT NULL' : "q.topic <> ''"];
    $params = [$uid];
    if (!empty($f['courseId'])) { $where[] = 'qz.course_id = ?'; $params[] = $f['courseId']; }
    if (!empty($f['from'])) { $where[] = 'a.submitted_at >= ?'; $params[] = $f['from']; }
    if (!empty($f['to'])) { $where[] = 'a.submitted_at <= ?'; $params[] = $f['to']; }
    $rows = q("SELECT a.attempt_id, a.quiz_id, qz.course_id, a.submitted_at, $key AS k,
                      SUM(aa.points_awarded) AS pts, COUNT(*) AS n
               FROM attempts a
               JOIN quizzes qz ON qz.quiz_id = a.quiz_id
               JOIN courses c ON c.course_id = qz.course_id AND c.user_id = a.user_id
               JOIN attempt_answers aa ON aa.attempt_id = a.attempt_id
               JOIN questions q ON q.question_id = aa.question_id
               WHERE " . implode(' AND ', $where) . "
               GROUP BY a.attempt_id, k ORDER BY a.submitted_at, a.attempt_id", $params)->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $out[$r['k']][] = [
            'attemptId' => (int)$r['attempt_id'], 'quizId' => (int)$r['quiz_id'], 'courseId' => (int)$r['course_id'],
            'percent' => js_round((float)$r['pts'] / (int)$r['n'] * 100), 'points' => (float)$r['pts'], 'total' => (int)$r['n'],
            'submittedAt' => $r['submitted_at'],
        ];
    }
    return $out;
}

/** lectureId (int) => best per-attempt percentage */
function lecture_best(int $uid, array $f = []): array
{
    return array_map(fn($list) => max(array_column($list, 'percent')), group_results($uid, 'lecture', $f));
}

/**
 * Calculated course fields (never stored), keyed by course_id. Same definitions as withStats() in api.js:
 * lectureCount, readyLectureCount, attemptedLectureCount, quizCount, completedQuizCount, averageScore, progress, mastery
 */
function course_stats(int $uid, array $courseIds): array
{
    if (!$courseIds) return [];
    $in = implode(',', array_fill(0, count($courseIds), '?'));
    $best = lecture_best($uid);
    $out = [];
    foreach ($courseIds as $cid) {
        $out[$cid] = ['lectureCount' => 0, 'readyLectureCount' => 0, 'attemptedLectureCount' => 0, 'quizCount' => 0,
                      'completedQuizCount' => 0, 'averageScore' => null, 'progress' => 0, 'mastery' => null, '_best' => []];
    }
    foreach (q("SELECT course_id, lecture_id, status FROM lectures WHERE course_id IN ($in)", $courseIds)->fetchAll() as $l) {
        $s = &$out[(int)$l['course_id']];
        $s['lectureCount']++;
        if ($l['status'] === 'ready') {
            $s['readyLectureCount']++;
            if (isset($best[$l['lecture_id']])) $s['_best'][] = $best[$l['lecture_id']];
        }
        unset($s);
    }
    foreach (q("SELECT qz.course_id, COUNT(*) AS n,
                       SUM(EXISTS(SELECT 1 FROM attempts a WHERE a.quiz_id = qz.quiz_id AND a.user_id = ? AND a.status = 'submitted')) AS done
                FROM quizzes qz WHERE qz.course_id IN ($in) AND qz.status = 'ready' GROUP BY qz.course_id", [$uid, ...$courseIds])->fetchAll() as $r) {
        $out[(int)$r['course_id']]['quizCount'] = (int)$r['n'];
        $out[(int)$r['course_id']]['completedQuizCount'] = (int)$r['done'];
    }
    foreach (q("SELECT qz.course_id, AVG(a.percent) AS avg_pct FROM attempts a JOIN quizzes qz ON qz.quiz_id = a.quiz_id
                WHERE a.user_id = ? AND a.status = 'submitted' AND qz.course_id IN ($in) GROUP BY qz.course_id", [$uid, ...$courseIds])->fetchAll() as $r) {
        $out[(int)$r['course_id']]['averageScore'] = $r['avg_pct'] === null ? null : js_round((float)$r['avg_pct']);
    }
    foreach ($out as $cid => &$s) {
        $s['attemptedLectureCount'] = count($s['_best']);
        $s['progress'] = $s['readyLectureCount'] ? js_round($s['attemptedLectureCount'] / $s['readyLectureCount'] * 100) : 0;
        $s['mastery'] = $s['_best'] ? js_round(array_sum($s['_best']) / count($s['_best'])) : null;
        unset($s['_best']);
    }
    unset($s);
    return $out;
}

/** Courses (rows from course_rows()) → course_out() + stats. */
function courses_with_stats(array $rows, int $uid): array
{
    $stats = course_stats($uid, array_map(fn($r) => (int)$r['course_id'], $rows));
    return array_map(fn($r) => course_out($r) + $stats[(int)$r['course_id']], $rows);
}

/**
 * Per (course, topic) summary — topicSummary() in api.js.
 * → [topic, courseId, code, lectureId, average, best, latest, attempts, scores, quizIds, quizTitles, lastAt, band, missedPages]
 */
function topic_summary(int $uid, array $f = []): array
{
    $out = [];
    foreach (group_results($uid, 'topic', $f) as $key => $list) {
        [$cid, $topic] = explode('|', (string)$key, 2);
        $sample = q('SELECT q.lecture_id FROM questions q JOIN quizzes qz ON qz.quiz_id = q.quiz_id
                     WHERE qz.course_id = ? AND qz.user_id = ? AND qz.status = \'ready\' AND q.topic = ? ORDER BY q.question_id LIMIT 1', [$cid, $uid, $topic])->fetchColumn();
        $missed = q("SELECT DISTINCT q.lecture_id, q.page_number FROM attempt_answers aa
                     JOIN attempts a ON a.attempt_id = aa.attempt_id JOIN questions q ON q.question_id = aa.question_id
                     JOIN quizzes qz ON qz.quiz_id = a.quiz_id
                     WHERE a.user_id = ? AND a.status = 'submitted' AND aa.is_correct = 0 AND qz.course_id = ? AND q.topic = ?
                       AND q.lecture_id IS NOT NULL", [$uid, $cid, $topic])->fetchAll();
        $percents = array_column($list, 'percent');
        $quizIds = array_column($list, 'quizId');
        $titles = [];
        foreach ($quizIds as $qid) $titles[] = q('SELECT quiz_title FROM quizzes WHERE quiz_id = ?', [$qid])->fetchColumn() ?: 'Quiz';
        $average = js_round(array_sum($percents) / count($percents));
        $lastRow = end($list);
        $out[] = [
            'topic' => $topic, 'courseId' => pub_id('crs', $cid),
            'code' => q('SELECT code FROM courses WHERE course_id = ?', [$cid])->fetchColumn() ?: null,
            'lectureId' => $sample ? pub_id('lec', $sample) : null,
            'average' => $average, 'best' => max($percents), 'latest' => $lastRow['percent'], 'attempts' => count($list),
            'scores' => $percents, 'quizIds' => array_map(fn($id) => pub_id('qz', $id), $quizIds), 'quizTitles' => $titles,
            'lastAt' => iso($lastRow['submittedAt']), 'band' => band($average),
            // pages behind missed questions (used to focus "practise weak topics" quizzes)
            'missedPages' => array_map(fn($m) => ['lectureId' => pub_id('lec', $m['lecture_id']), 'page' => $m['page_number'] === null ? null : (int)$m['page_number']], $missed),
        ];
    }
    return $out;
}

/** Learner context for one course — buildLearnerContext() in api.js (the data behind the AI Tutor's suggestions). */
function learner_context(int $uid, array $course): array
{
    $cid = (int)$course['course_id'];
    $stats = course_stats($uid, [$cid])[$cid];
    $results = group_results($uid, 'lecture', ['courseId' => $cid]);
    $lectures = array_map(function ($l) use ($results) {
        $attempts = array_map(fn($x) => [
            'quizId' => pub_id('qz', $x['quizId']),
            'title' => q('SELECT quiz_title FROM quizzes WHERE quiz_id = ?', [$x['quizId']])->fetchColumn() ?: 'Quiz',
            'topic' => $l['topic'] ?: $l['title'], 'score' => $x['percent'], 'completedAt' => iso($x['submittedAt']),
        ], $results[$l['lecture_id']] ?? []);
        return [
            'id' => pub_id('lec', $l['lecture_id']), 'title' => $l['title'],
            'lectureNumber' => $l['lecture_number'] === null ? null : (int)$l['lecture_number'], 'status' => $l['status'],
            'pageCount' => $l['page_count'] === null ? null : (int)$l['page_count'],
            'bestScore' => $attempts ? max(array_column($attempts, 'score')) : null, 'attempts' => $attempts,
        ];
    }, q('SELECT * FROM lectures WHERE course_id = ? ORDER BY COALESCE(lecture_number, 999), lecture_id', [$cid])->fetchAll());

    $weak = array_values(array_filter(topic_summary($uid, ['courseId' => $cid]), fn($t) => $t['band'] === 'revise'));
    usort($weak, fn($a, $b) => $a['average'] <=> $b['average']);
    $unstarted = q("SELECT qz.quiz_id, qz.quiz_title,
                           (SELECT ql.lecture_id FROM quiz_lectures ql WHERE ql.quiz_id = qz.quiz_id ORDER BY ql.lecture_id LIMIT 1) AS lecture_id
                    FROM quizzes qz WHERE qz.course_id = ? AND qz.user_id = ? AND qz.status = 'ready'
                      AND NOT EXISTS (SELECT 1 FROM attempts a WHERE a.quiz_id = qz.quiz_id AND a.status = 'submitted')
                    ORDER BY qz.created_at, qz.quiz_id", [$cid, $uid])->fetchAll();
    return [
        'courseId' => pub_id('crs', $cid), 'code' => $course['code'], 'title' => $course['title'], 'color' => $course['color'],
        'progress' => $stats['progress'], 'mastery' => $stats['mastery'],
        'readyLectureCount' => $stats['readyLectureCount'], 'attemptedLectureCount' => $stats['attemptedLectureCount'],
        'lectures' => $lectures,
        'weakTopics' => array_map(fn($t) => ['topic' => $t['topic'], 'lectureId' => $t['lectureId'], 'averageScore' => $t['average'],
                                             'scores' => $t['scores'], 'quizIds' => $t['quizIds'], 'quizTitles' => $t['quizTitles']], $weak),
        'unquizzedLectures' => array_values(array_map(fn($l) => ['id' => $l['id'], 'title' => $l['title'], 'lectureNumber' => $l['lectureNumber']],
                                 array_filter($lectures, fn($l) => $l['status'] === 'ready' && !$l['attempts']))),
        'unstartedQuizzes' => array_map(function ($r) {
            $topic = $r['lecture_id'] ? q('SELECT COALESCE(NULLIF(topic, \'\'), title) FROM lectures WHERE lecture_id = ?', [$r['lecture_id']])->fetchColumn() : null;
            return ['id' => pub_id('qz', $r['quiz_id']), 'title' => $r['quiz_title'], 'topic' => $topic ?: null, 'lectureId' => pub_id('lec', $r['lecture_id'])];
        }, $unstarted),
    ];
}

/* ---- Activity feed ------------------------------------------------------------- */

/** Too frequent for "Recent activity" lists (still counted in charts and the weekly goal). */
const QUIET_ACTIVITY = ['lecture_viewed', 'chat_message'];

/** Recent activity rows with course and a link — enrichActivity() in api.js. */
function recent_activity(int $uid, int $limit): array
{
    $tab = ['lecture_uploaded' => 'lectures', 'lecture_failed' => 'lectures', 'lecture_deleted' => 'lectures',
            'quiz_created' => 'quizzes', 'quiz_submitted' => 'quizzes', 'notes_generated' => 'lectures'];
    $rows = q("SELECT a.*, c.code, c.title AS course_title, c.color FROM activity_log a
               LEFT JOIN courses c ON c.course_id = a.course_id AND c.user_id = a.user_id
               WHERE a.user_id = ? AND a.type NOT IN ('lecture_viewed', 'chat_message')
               ORDER BY a.created_at DESC, a.activity_id DESC LIMIT " . max(1, min(100, $limit)), [$uid])->fetchAll();
    return array_map(function ($a) use ($uid, $tab) {
        $cid = $a['code'] !== null ? pub_id('crs', $a['course_id']) : null;
        $link = $cid ? "pages/student/course.html?id=$cid&tab=" . ($tab[$a['type']] ?? 'overview') : null;
        $ref = (string)$a['ref_id'];
        if ($a['type'] === 'quiz_submitted' && ($att = parse_id('att', $ref))
            && q('SELECT 1 FROM attempts WHERE attempt_id = ? AND user_id = ?', [$att, $uid])->fetchColumn()) {
            $link = "pages/student/quiz-results.html?attempt=$ref";
        }
        if (in_array($a['type'], ['lecture_viewed', 'notes_generated'], true) && ($lid = parse_id('lec', $ref))
            && q('SELECT 1 FROM lectures WHERE lecture_id = ?', [$lid])->fetchColumn()) {
            $link = "pages/student/lecture.html?id=$ref";
        }
        return [
            'id' => pub_id('act', $a['activity_id']), 'userId' => pub_id('usr', $a['user_id']), 'type' => $a['type'],
            'courseId' => $cid, 'refId' => $a['ref_id'], 'title' => $a['title'], 'createdAt' => iso($a['created_at']),
            'course' => $cid ? ['id' => $cid, 'code' => $a['code'], 'title' => $a['course_title'], 'color' => $a['color']] : null,
            'link' => $link,
        ];
    }, $rows);
}

/* ---- Saving quizzes (from the AI generator, or the demo generator in the browser) ---- */

/**
 * Validate ONE question. Every lecture must be in $courseLectureIds (course isolation).
 * → [clean question | null, error | null]
 */
function clean_question($qq, array $courseLectureIds): array
{
    if (!is_array($qq)) return [null, 'is not an object'];
    $type = $qq['type'] ?? '';
    $prompt = trim((string)($qq['prompt'] ?? ''));
    if (!in_array($type, QUIZ_TYPES, true) || $prompt === '') return [null, 'is incomplete'];
    $options = [];
    foreach ((array)($qq['options'] ?? []) as $o) {
        if (is_array($o) && isset($o['id'], $o['text']) && trim((string)$o['text']) !== '') {
            $options[] = ['id' => mb_substr((string)$o['id'], 0, 20), 'text' => mb_substr(trim((string)$o['text']), 0, 1000)];
        }
    }
    $ids = array_column($options, 'id');
    $correct = $qq['correct'] ?? null;
    if ($type === 'short') {
        $kws = array_values(array_filter(array_map(fn($k) => mb_substr(trim((string)$k), 0, 80), (array)($correct['keywords'] ?? [])), 'strlen'));
        if (!$kws) return [null, 'needs keywords'];
        $correct = ['model' => mb_substr((string)($correct['model'] ?? $correct['modelAnswer'] ?? ''), 0, 2000), 'keywords' => array_slice($kws, 0, 8)];
        $options = [];
    } else {
        $correct = array_values(array_unique(array_map('strval', (array)$correct)));
        if (count($ids) !== count(array_unique($ids))) return [null, 'has duplicate options'];
        if ($type === 'true_false' && $ids != ['t', 'f']) return [null, 'needs True/False options'];
        if (count($options) < 2 || !$correct || array_diff($correct, $ids)) return [null, 'has an invalid answer'];
        if ($type !== 'multi' && count($correct) !== 1) return [null, 'needs exactly one answer'];
        if ($type === 'multi' && count($correct) === count($options)) return [null, 'can’t have every option correct'];
    }
    $lec = $qq['lectureId'] ?? null;
    if ($lec !== null && !in_array(parse_id('lec', $lec), $courseLectureIds, true)) return [null, 'comes from another course'];
    $page = $qq['page'] ?? null;
    return [[
        'type' => $type, 'prompt' => mb_substr($prompt, 0, 5000), 'options' => $options, 'correct' => $correct,
        'explanation' => mb_substr(trim((string)($qq['explanation'] ?? '')), 0, 5000),
        'lectureId' => $lec ? parse_id('lec', $lec) : null,
        'page' => filter_var($page, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 9999]]) ?: null,
        'topic' => mb_substr(trim((string)($qq['topic'] ?? '')), 0, 120),
        'difficulty' => in_array($qq['difficulty'] ?? '', ['easy', 'medium', 'hard'], true) ? $qq['difficulty'] : 'medium',
    ], null];
}

function course_lecture_ids(int $courseId): array
{
    return array_map('intval', q('SELECT lecture_id FROM lectures WHERE course_id = ?', [$courseId])->fetchAll(PDO::FETCH_COLUMN));
}

/** Insert cleaned questions at positions $startPos, $startPos + 1, … */
function insert_questions(int $quizId, array $clean, int $startPos = 1): array
{
    $json = fn($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $stmt = db()->prepare('INSERT INTO questions (quiz_id, position, question_type, question_text, options_json, correct_answer, explanation,
                           lecture_id, page_number, topic, difficulty, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $ids = [];
    foreach (array_values($clean) as $i => $c) {
        $stmt->execute([$quizId, $startPos + $i, $c['type'], $c['prompt'], $c['options'] ? $json($c['options']) : null, $json($c['correct']),
                        $c['explanation'], $c['lectureId'], $c['page'], $c['topic'], $c['difficulty'], actor_id()]);
        $ids[] = (int)db()->lastInsertId();
    }
    return $ids;
}

/**
 * Create a quiz with its lectures and questions. A draft is a generated quiz shown as a
 * preview (answers stay here); it becomes 'ready' when saved or started.
 * $meta: title, source, difficulty, explanations, timeLimitMin, lectureIds (ints)
 */
function create_quiz_record(int $uid, int $courseId, array $meta, array $clean, bool $draft): int
{
    $lectureIds = $meta['lectureIds'] ?: array_values(array_unique(array_filter(array_column($clean, 'lectureId'))));
    $pdo = db();
    $pdo->beginTransaction();
    q('INSERT INTO quizzes (user_id, course_id, quiz_title, source, difficulty, include_explanations, time_limit_min, status, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
      [$uid, $courseId, $meta['title'], $meta['source'], $meta['difficulty'], $meta['explanations'] ? 1 : 0, $meta['timeLimitMin'], $draft ? 'draft' : 'ready', $uid]);
    $qid = (int)$pdo->lastInsertId();
    $ql = $pdo->prepare('INSERT INTO quiz_lectures (quiz_id, lecture_id, created_by) VALUES (?, ?, ?)');
    foreach (array_unique($lectureIds) as $l) $ql->execute([$qid, $l, $uid]);
    insert_questions($qid, $clean);
    if (!$draft) log_activity($uid, 'quiz_created', $courseId, "Created “{$meta['title']}” (" . count($clean) . ' questions)', pub_id('qz', $qid));
    $pdo->commit();
    return $qid;
}

/** A draft becomes a saved quiz (logged once). */
function publish_quiz(int $uid, array $qz): void
{
    if ($qz['status'] !== 'draft') return;
    if (q("UPDATE quizzes SET status = 'ready' WHERE quiz_id = ? AND status = 'draft'", [$qz['quiz_id']])->rowCount() === 1) {
        $n = (int)q('SELECT COUNT(*) FROM questions WHERE quiz_id = ?', [$qz['quiz_id']])->fetchColumn();
        log_activity($uid, 'quiz_created', (int)$qz['course_id'], "Created “{$qz['quiz_title']}” ($n questions)", pub_id('qz', $qz['quiz_id']));
    }
}

/** Previews nobody saved are removed after a day. */
function purge_stale_drafts(int $uid): void
{
    q("DELETE FROM quizzes WHERE user_id = ? AND status = 'draft' AND created_at < ?", [$uid, now_db('-1 day')]);
}

/** Quiz settings from the request (shared by both generators). → [meta, errors] */
function quiz_meta(array $in, array $course, array $courseLectureIds): array
{
    $errors = [];
    $limit = $in['timeLimitMin'] ?? null;
    if ($limit === '' || $limit === null) $limit = null;
    elseif (filter_var($limit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 120]]) === false) $errors['timeLimitMin'] = 'Use 1–120 minutes, or no limit.';
    $lectureIds = [];
    foreach ((array)($in['lectureIds'] ?? []) as $l) {
        $id = parse_id('lec', $l);
        if (!in_array($id, $courseLectureIds, true)) $errors['lectureIds'] = 'Every lecture must belong to this course.';
        else $lectureIds[] = $id;
    }
    return [[
        'title' => mb_substr(str_in($in, 'title'), 0, 120),
        'source' => in_array($in['source'] ?? '', QUIZ_SOURCES, true) ? $in['source'] : 'ai',
        'difficulty' => in_array($in['difficulty'] ?? '', QUIZ_LEVELS, true) ? $in['difficulty'] : 'medium',
        'explanations' => ($in['explanations'] ?? true) !== false,
        'timeLimitMin' => $limit === null ? null : (int)$limit,
        'lectureIds' => array_values(array_unique($lectureIds)),
    ], $errors];
}

/* ---- Saved summaries and study notes ------------------------------------------- */

/** The lecture's saved summary or notes (with source lecture titles), or null. */
function study_record(int $lectureId, string $kind): ?array
{
    $table = $kind === 'summary' ? 'lecture_summaries' : 'lecture_notes';
    $idCol = $kind === 'summary' ? 'summary_id' : 'notes_id';
    $r = q("SELECT s.*, l.course_id, l.title, l.lecture_number FROM $table s JOIN lectures l ON l.lecture_id = s.lecture_id WHERE s.lecture_id = ?", [$lectureId])->fetch();
    if (!$r) return null;
    $sources = array_map(fn($s) => $s + ['lectureTitle' => $r['title'], 'lectureNumber' => $r['lecture_number'] === null ? null : (int)$r['lecture_number'], 'missing' => false],
                         json_decode($r['sources'], true) ?: []);
    return [
        'id' => pub_id($kind === 'summary' ? 'sum' : 'note', $r[$idCol]), 'lectureId' => pub_id('lec', $lectureId),
        'courseId' => pub_id('crs', $r['course_id']), 'content' => $r['content'], 'sources' => $sources,
        'model' => $r['model'], 'createdAt' => iso($r['created_at']),
    ];
}

/* ---- User settings ------------------------------------------------------------------- */

const DEFAULT_NOTIFICATIONS = ['lectureReady' => true, 'quizReady' => true, 'weeklySummary' => true, 'studyReminders' => false];

/** Settings with defaults for anything not saved yet. */
function user_settings(int $uid): array
{
    $rows = q('SELECT setting_name, setting_value, updated_at FROM user_settings WHERE user_id = ?', [$uid])->fetchAll();
    $v = array_column($rows, 'setting_value', 'setting_name');
    $saved = isset($v['notifications']) ? (json_decode($v['notifications'], true) ?: []) : [];
    $goal = isset($v['weekly_goal_days']) ? (int)$v['weekly_goal_days'] : 4;
    $updated = $rows ? max(array_column($rows, 'updated_at')) : null;
    return [
        'notifications' => array_merge(DEFAULT_NOTIFICATIONS, array_intersect_key(array_map('boolval', $saved), DEFAULT_NOTIFICATIONS)),
        'weeklyGoalDays' => $goal >= 1 && $goal <= 7 ? $goal : 4,
        'reducedMotion' => ($v['reduced_motion'] ?? '') === 'reduce' ? 'reduce' : 'system',
        'updatedAt' => iso($updated),
    ];
}

/* ---- Notifications ----------------------------------------------------------------- */

/** Notification type → the switch in Settings that turns it off ('system' can't be turned off). */
const NOTIFY_PREF = ['lecture' => 'lectureReady', 'quiz' => 'quizReady', 'progress' => 'weeklySummary', 'reminder' => 'studyReminders'];

/** Add a notification for a user (unless they switched that type off). created_by: who caused it. */
function notify_user(int $userId, string $type, string $title, string $message, ?string $link = null, ?int $createdBy = null): void
{
    if (isset(NOTIFY_PREF[$type]) && (user_settings($userId)['notifications'][NOTIFY_PREF[$type]] ?? true) === false) return;
    q('INSERT INTO notifications (user_id, type, title, message, link, created_by) VALUES (?, ?, ?, ?, ?, ?)',
      [$userId, $type, mb_substr($title, 0, 120), mb_substr($message, 0, 300), $link, $createdBy ?? actor_id()]);
}

function notification_out(array $n): array
{
    return [
        'id' => pub_id('ntf', $n['notification_id']), 'userId' => pub_id('usr', $n['user_id']), 'type' => $n['type'],
        'title' => $n['title'], 'message' => $n['message'], 'link' => $n['link'], 'isRead' => (bool)$n['is_read'],
        'createdAt' => iso($n['created_at']),
    ];
}
