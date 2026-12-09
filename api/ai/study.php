<?php
/**
 * TutorAI — lecture summaries and study notes (OpenAI, cached in MySQL)
 *   POST ai/study.php?action=summary&lectureId=lec_3001     (re)generate and save the summary
 *   POST ai/study.php?action=notes&lectureId=lec_3001       (re)generate and save the study notes
 *   POST ai/study.php?action=save-demo&lectureId=…          { kind: summary|notes, content, sources }
 *        only when the server has no API key: stores what the browser's demo generator wrote
 * The saved versions come back with the lecture (lectures.php?action=get) — nothing is regenerated
 * until the student asks. Only this lecture's pages are sent; citations to pages that don't exist
 * are dropped. No API key → 503 AI_NOT_CONFIGURED; any other failure → friendly 503 (Try again).
 */
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

const STUDY_PAGE_CHARS = 3000;
const STUDY_TOTAL_CHARS = 24000;

require_method('POST');
$user = require_login();
$uid = (int)$user['user_id'];
$lecture = own_lecture($user, $_GET['lectureId'] ?? '');
if ($lecture['status'] !== 'ready') json_error('This lecture isn’t ready yet. Try again when processing has finished.', 409);

switch (action()) {
    case 'summary':
    case 'notes':
        require_ai_configured();
        set_time_limit(90);
        generate_study($uid, $lecture, action());
        break;
    case 'save-demo':
        if (ai_configured()) json_error('This server writes summaries and notes with its AI service.', 409);
        $in = read_json_body();
        $kind = $in['kind'] ?? '';
        if (!in_array($kind, ['summary', 'notes'], true)) json_invalid(['kind' => 'Unknown kind.']);
        $content = trim((string)($in['content'] ?? ''));
        if ($content === '' || mb_strlen($content) > 60000) json_invalid(['content' => 'Nothing to save.']);
        $pages = array_map('intval', q('SELECT page_number FROM lecture_pages WHERE lecture_id = ?', [$lecture['lecture_id']])->fetchAll(PDO::FETCH_COLUMN));
        $sources = [];
        foreach ((array)($in['sources'] ?? []) as $s) {
            if (is_array($s) && parse_id('lec', $s['lectureId'] ?? '') === (int)$lecture['lecture_id'] && in_array((int)($s['page'] ?? 0), $pages, true)) {
                $sources[] = ['lectureId' => pub_id('lec', $lecture['lecture_id']), 'page' => (int)$s['page'], 'snippet' => mb_substr((string)($s['snippet'] ?? ''), 0, 200)];
            }
        }
        json_ok(save_study($uid, $lecture, $kind, $content, $sources, 'demo'));
    default:
        json_error('Unknown action.', 404);
}

function generate_study(int $uid, array $lecture, string $kind): void
{
    $pages = q('SELECT page_number, heading, body FROM lecture_pages WHERE lecture_id = ? ORDER BY page_number', [$lecture['lecture_id']])->fetchAll();
    $pages = array_values(array_filter($pages, fn($p) => trim($p['body']) !== ''));
    if (!$pages) json_error('No text was extracted from this lecture.', 422);
    $course = q('SELECT code, title FROM courses WHERE course_id = ?', [$lecture['course_id']])->fetch();

    $material = '';
    foreach ($pages as $p) {
        $chunk = "\n--- [p. {$p['page_number']}]" . ($p['heading'] !== '' ? " {$p['heading']}" : '') . " ---\n" . mb_substr($p['body'], 0, STUDY_PAGE_CHARS) . "\n";
        if (mb_strlen($material) + mb_strlen($chunk) > STUDY_TOTAL_CHARS) break;
        $material .= $chunk;
    }
    $task = $kind === 'summary'
        ? "Write a concise summary in Markdown: one short overview sentence, then \"## Key points\" with 5–8 bullet points. "
          . "End every bullet with the page it comes from, like (p. 3)."
        : "Write study notes in Markdown for revising this lecture: a \"## \" heading per main section, bullet points with the key "
          . "ideas and **bold** key terms, code or formulas where the pages have them, and finish with \"## Key terms\" "
          . "(term — short definition). Cite the page after each point, like (p. 3).";
    $system = "You are TutorAI, helping a student in {$course['code']} — {$course['title']} study the lecture "
        . "“{$lecture['title']}”. Use ONLY the lecture pages below; do not add outside facts. $task "
        . "Only cite page numbers that appear below.\n\nLecture pages:\n$material";
    $reply = openai_chat([['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $kind === 'summary' ? 'Summarize the lecture.' : 'Write the study notes.']],
                         $kind === 'summary' ? 700 : 1600, 60);
    if ($reply === null) json_error('The AI couldn’t write this just now. Please try again.', 503);

    // Citations: only pages that exist; each becomes a link to that page; sources = cited pages
    $byPage = array_column($pages, null, 'page_number');
    $lid = pub_id('lec', $lecture['lecture_id']);
    $sources = [];
    $content = preg_replace_callback('/\((?:p\.|page)\s*(\d+)\)/i', function ($m) use ($byPage, $lid, &$sources) {
        $n = (int)$m[1];
        if (!isset($byPage[$n])) return '';                    // a page that doesn't exist: drop the citation
        $sources[$n] = $sources[$n] ?? ['lectureId' => $lid, 'page' => $n, 'snippet' => trim(preg_replace('/\s+/u', ' ', mb_substr($byPage[$n]['body'], 0, 160)))];
        return "([p. $n](lecture.html?id=" . rawurlencode($lid) . "&page=$n))";
    }, $reply);
    ksort($sources);
    json_ok(save_study($uid, $lecture, $kind, trim(preg_replace('/[ \t]+$/m', '', $content)), array_values($sources), OPENAI_MODEL));
}

/** Replace the lecture's saved summary / notes. → the record as the lecture page uses it */
function save_study(int $uid, array $lecture, string $kind, string $content, array $sources, string $model): array
{
    $table = $kind === 'summary' ? 'lecture_summaries' : 'lecture_notes';
    $json = json_encode($sources, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    // Table name comes from the fixed choice above
    q("INSERT INTO $table (lecture_id, content, sources, model, created_at, created_by) VALUES (?, ?, ?, ?, ?, ?)
       ON DUPLICATE KEY UPDATE content = VALUES(content), sources = VALUES(sources), model = VALUES(model),
                               created_at = VALUES(created_at), created_by = VALUES(created_by)",
      [$lecture['lecture_id'], $content, $json, $model, now_db(), $uid]);
    if ($kind === 'notes') log_activity($uid, 'notes_generated', (int)$lecture['course_id'], "Created study notes for “{$lecture['title']}”", pub_id('lec', $lecture['lecture_id']));
    return study_record((int)$lecture['lecture_id'], $kind);
}
