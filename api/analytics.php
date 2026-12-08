<?php
/**
 * TutorAI — learning analytics for the signed-in student (submitted attempts only)
 *   GET analytics.php?action=summary&courseId=&from=&to=     { averageScore, quizzesCompleted, coursesStudied, topicsToRevise, inProgress }
 *   GET analytics.php?action=performance&…                    per course: [{ date, percent, attemptId, quizTitle }]
 *   GET analytics.php?action=courses&…                        progress / mastery / attempts per course
 *   GET analytics.php?action=topics&…                         per (course, topic), lowest average first
 *   GET analytics.php?action=activity&…&tz=                   one entry per local day (tz = JS getTimezoneOffset())
 *   GET analytics.php?action=learner[&courseId=]              the AI Tutor's learner context (one course, or all)
 * from / to are ISO dates; courseId must be the student's own course.
 */
declare(strict_types=1);
require_once __DIR__ . '/quiz_lib.php';

$user = require_login();
$uid = (int)$user['user_id'];
require_method('GET');

// Filters (validated): courseId as an owned course, from/to as UTC DATETIME
$f = [];
$course = !empty($_GET['courseId']) ? own_course($user, $_GET['courseId']) : null;
if ($course) $f['courseId'] = (int)$course['course_id'];
if (!empty($_GET['from'])) $f['from'] = db_time((string)$_GET['from']);
if (!empty($_GET['to'])) $f['to'] = db_time((string)$_GET['to']);

/** Submitted attempts in range with their quiz and course. */
function submitted(int $uid, array $f): array
{
    $where = ["a.user_id = ?", "a.status = 'submitted'", 'c.user_id = a.user_id'];
    $params = [$uid];
    if (!empty($f['courseId'])) { $where[] = 'qz.course_id = ?'; $params[] = $f['courseId']; }
    if (!empty($f['from'])) { $where[] = 'a.submitted_at >= ?'; $params[] = $f['from']; }
    if (!empty($f['to'])) { $where[] = 'a.submitted_at <= ?'; $params[] = $f['to']; }
    return q('SELECT a.attempt_id, a.percent, a.submitted_at, qz.quiz_title, c.course_id, c.code, c.title, c.color
              FROM attempts a JOIN quizzes qz ON qz.quiz_id = a.quiz_id JOIN courses c ON c.course_id = qz.course_id
              WHERE ' . implode(' AND ', $where) . ' ORDER BY a.submitted_at, a.attempt_id', $params)->fetchAll();
}

switch (action()) {
    case 'summary':
        $atts = submitted($uid, $f);
        $studied = array_map('intval', array_column($atts, 'course_id'));
        $where = ['a.user_id = ?', 'a.course_id IS NOT NULL'];
        $params = [$uid];
        if (!empty($f['courseId'])) { $where[] = 'a.course_id = ?'; $params[] = $f['courseId']; }
        if (!empty($f['from'])) { $where[] = 'a.created_at >= ?'; $params[] = $f['from']; }
        if (!empty($f['to'])) { $where[] = 'a.created_at <= ?'; $params[] = $f['to']; }
        $studied = array_merge($studied, array_map('intval', q('SELECT DISTINCT a.course_id FROM activity_log a JOIN courses c ON c.course_id = a.course_id AND c.user_id = a.user_id
            WHERE ' . implode(' AND ', $where), $params)->fetchAll(PDO::FETCH_COLUMN)));
        $avg = avg_or_null(array_map('floatval', array_column($atts, 'percent')));
        $open = 'SELECT COUNT(*) FROM attempts a JOIN quizzes qz ON qz.quiz_id = a.quiz_id WHERE a.user_id = ? AND a.status = \'in_progress\'';
        json_ok([
            'averageScore' => $avg === null ? null : js_round($avg),
            'quizzesCompleted' => count($atts),
            'coursesStudied' => count(array_unique($studied)),
            'topicsToRevise' => count(array_filter(topic_summary($uid, $f), fn($t) => $t['band'] === 'revise')),
            'inProgress' => (int)(!empty($f['courseId']) ? q("$open AND qz.course_id = ?", [$uid, $f['courseId']]) : q($open, [$uid]))->fetchColumn(),
        ]);
    case 'performance':
        $series = [];
        foreach (submitted($uid, $f) as $a) {
            $cid = pub_id('crs', $a['course_id']);
            $series[$cid] = $series[$cid] ?? ['courseId' => $cid, 'code' => $a['code'], 'title' => $a['title'], 'color' => $a['color'], 'points' => []];
            $series[$cid]['points'][] = ['date' => iso($a['submitted_at']), 'percent' => (int)round((float)$a['percent']),
                                         'attemptId' => pub_id('att', $a['attempt_id']), 'quizTitle' => $a['quiz_title']];
        }
        json_ok(array_values($series));
    case 'courses':
        // Same definitions as the course cards, from attempts in range
        $best = lecture_best($uid, $f);
        $courses = q("SELECT * FROM courses WHERE user_id = ? AND (status <> 'archived' OR course_id = ?)"
                     . (!empty($f['courseId']) ? ' AND course_id = ?' : '') . ' ORDER BY last_accessed_at DESC',
                     !empty($f['courseId']) ? [$uid, $f['courseId'], $f['courseId']] : [$uid, 0])->fetchAll();
        json_ok(array_map(function ($c) use ($uid, $f, $best) {
            $ready = q("SELECT lecture_id FROM lectures WHERE course_id = ? AND status = 'ready'", [$c['course_id']])->fetchAll(PDO::FETCH_COLUMN);
            $scores = array_values(array_filter(array_map(fn($id) => $best[$id] ?? null, $ready), fn($x) => $x !== null));
            return [
                'courseId' => pub_id('crs', $c['course_id']), 'code' => $c['code'], 'title' => $c['title'], 'color' => $c['color'],
                'progress' => $ready ? js_round(count($scores) / count($ready) * 100) : 0,
                'mastery' => $scores ? js_round(array_sum($scores) / count($scores)) : null,
                'attempts' => count(submitted($uid, ['courseId' => (int)$c['course_id']] + $f)),
            ];
        }, $courses));
    case 'topics':
        $topics = topic_summary($uid, $f);
        usort($topics, fn($a, $b) => $a['average'] <=> $b['average']);
        json_ok($topics);
    case 'activity':
        activity_days($uid, $f);
    case 'learner':
        if ($course) json_ok(learner_context($uid, $course));
        json_ok(array_map(fn($c) => learner_context($uid, $c), q('SELECT * FROM courses WHERE user_id = ?', [$uid])->fetchAll()));
    default:
        json_error('Unknown action.', 404);
}

/** Activity per LOCAL day (the browser sends its timezone offset), default the last 30 days. */
function activity_days(int $uid, array $f): void
{
    $types = ['quiz_submitted', 'lecture_viewed', 'chat_message', 'lecture_uploaded', 'notes_generated'];
    $tz = max(-840, min(840, (int)($_GET['tz'] ?? 0)));            // minutes: UTC - local
    $utc = new DateTimeZone('UTC');
    $to = !empty($f['to']) ? new DateTime($f['to'], $utc) : new DateTime('now', $utc);
    $from = !empty($f['from']) ? new DateTime($f['from'], $utc) : (clone $to)->modify('-29 days');
    $local = fn(DateTime $d) => (clone $d)->modify(-$tz . ' minutes');   // UTC → local wall time
    $days = [];
    $index = [];
    for ($d = new DateTime($local($from)->format('Y-m-d'), $utc), $end = $local($to); $d <= $end; $d->modify('+1 day')) {
        $index[$d->format('Y-m-d')] = count($days);
        $days[] = ['date' => $d->format('Y-m-d'), 'total' => 0, 'byType' => array_fill_keys($types, 0)];
    }
    $in = implode(',', array_fill(0, count($types), '?'));
    $sql = "SELECT type, created_at FROM activity_log WHERE user_id = ? AND type IN ($in) AND created_at >= ? AND created_at <= ?";
    $params = [$uid, ...$types, (clone $from)->modify('-1 day')->format('Y-m-d H:i:s.v'), $to->format('Y-m-d H:i:s.v')];
    if (!empty($f['courseId'])) { $sql .= ' AND course_id = ?'; $params[] = $f['courseId']; }
    foreach (q($sql, $params)->fetchAll() as $r) {
        $key = $local(new DateTime($r['created_at'], $utc))->format('Y-m-d');
        if (!isset($index[$key])) continue;
        $days[$index[$key]]['total']++;
        $days[$index[$key]]['byType'][$r['type']]++;
    }
    json_ok(['days' => $days, 'types' => $types]);
}
