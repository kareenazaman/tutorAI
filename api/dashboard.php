<?php
/**
 * TutorAI — student dashboard in one call
 *   GET dashboard.php?action=summary&weekStart=<ISO of local Monday 00:00>&tz=<getTimezoneOffset()>
 * → { user, weeklyGoal: { studiedDays, weekStart }, stats, continueCourse, recentCourses,
 *     recentActivity, weakTopics, nextQuiz }   (archived courses are left out)
 * The weekly goal's target (goalDays) comes from user_settings.
 */
declare(strict_types=1);
require_once __DIR__ . '/quiz_lib.php';

$user = require_login();
$uid = (int)$user['user_id'];
require_method('GET');
if (action() !== 'summary') json_error('Unknown action.', 404);

$all = courses_with_stats(course_rows('c.user_id = ?', [$uid]), $uid);
$courses = array_values(array_filter($all, fn($c) => $c['status'] !== 'archived'));
usort($courses, fn($a, $b) => strcmp((string)$b['lastAccessedAt'], (string)$a['lastAccessedAt']));
$ids = array_map(fn($c) => parse_id('crs', $c['id']), $courses);
$in = $ids ? implode(',', array_fill(0, count($ids), '?')) : 'NULL';

// Lectures and quizzes of active courses
$lec = $ids ? q("SELECT COUNT(*) AS n, COALESCE(SUM(status = 'ready'), 0) AS ready FROM lectures WHERE course_id IN ($in)", $ids)->fetch() : ['n' => 0, 'ready' => 0];
$quizRows = $ids ? array_map(fn($qz) => quiz_row($qz, $uid),
    q("SELECT * FROM quizzes WHERE user_id = ? AND status = 'ready' AND course_id IN ($in) ORDER BY created_at, quiz_id", [$uid, ...$ids])->fetchAll()) : [];
$waiting = array_values(array_filter($quizRows, fn($r) => $r['status'] !== 'completed'));
$first = $courses[0]['id'] ?? null;
$next = null;
foreach ($waiting as $r) if ($r['courseId'] === $first) { $next = $r; break; }
$next = $next ?? ($waiting[0] ?? null);
$done = $ids ? q("SELECT COUNT(*) AS n, AVG(a.percent) AS avg_pct FROM attempts a JOIN quizzes qz ON qz.quiz_id = a.quiz_id
                  WHERE a.user_id = ? AND a.status = 'submitted' AND qz.course_id IN ($in)", [$uid, ...$ids])->fetch() : ['n' => 0, 'avg_pct' => null];

// Study days this week, counted in the student's local time
$tz = max(-840, min(840, (int)($_GET['tz'] ?? 0)));
$weekStart = db_time((string)($_GET['weekStart'] ?? '')) ?? now_db('monday this week');
$days = q('SELECT DISTINCT DATE(created_at - INTERVAL ? MINUTE) FROM activity_log WHERE user_id = ? AND created_at >= ?', [$tz, $uid, $weekStart])->fetchAll(PDO::FETCH_COLUMN);

$weak = array_values(array_filter(topic_summary($uid), fn($t) => $t['band'] === 'revise' && in_array(parse_id('crs', $t['courseId']), $ids, true)));
usort($weak, fn($a, $b) => $a['average'] <=> $b['average']);

json_ok([
    'user' => user_out($user),
    'weeklyGoal' => ['goalDays' => user_settings($uid)['weeklyGoalDays'], 'studiedDays' => count($days), 'weekStart' => iso($weekStart)],
    'stats' => [
        'courses' => count($courses),
        'archivedCourses' => count($all) - count($courses),
        'lectures' => (int)$lec['n'],
        'readyLectures' => (int)$lec['ready'],
        'quizzesCompleted' => (int)$done['n'],
        'quizzesWaiting' => count($waiting),
        'averageScore' => $done['avg_pct'] === null ? null : js_round((float)$done['avg_pct']),
    ],
    'continueCourse' => $courses[0] ?? null,
    'recentCourses' => array_slice($courses, 0, 3),
    'recentActivity' => recent_activity($uid, 5),
    'weakTopics' => array_map(fn($t) => ['courseId' => $t['courseId'], 'topic' => $t['topic'], 'lectureId' => $t['lectureId'],
        'averageScore' => $t['average'], 'attempts' => $t['attempts'], 'course' => course_ref(parse_id('crs', $t['courseId']))], array_slice($weak, 0, 3)),
    'nextQuiz' => $next,
]);
