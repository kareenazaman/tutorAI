<?php
/**
 * TutorAI — AI Tutor reply (OpenAI Chat Completions, called from PHP)
 *   POST ai/chat.php  { conversationId?, courseId, lectureId?, message, replaceMessageId? }
 *   → { conversation, userMessage, message }
 *
 * Course isolation: the conversation belongs to the session user and to ONE
 * course; page text is retrieved ONLY from that course's ready lectures (and
 * only from the scoped lecture when there is one). Cited sources are checked
 * against those pages before they are saved.
 *
 * On a missing key or an API error the reply is stored with status 'error' and
 * a friendly 503 is returned with { conversation, userMessage, failedMessage }
 * so the page shows Retry. The key and raw errors are never sent to the browser.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/tutor_lib.php';
require_once __DIR__ . '/lib.php';   // openai_chat(): key from .env, 30 s timeout, never exposes errors

const CONTEXT_PAGES = 3;
const HISTORY_MESSAGES = 6;
const PAGE_CHARS = 3500;      // per page sent to the model

require_method('POST');
$user = require_login();
require_ai_enabled();   // admin setting ai_enabled
$uid = (int)$user['user_id'];
$in = read_json_body();

/* ---- The conversation (created on the first message) ---- */
$conv = null;
if (!empty($in['conversationId'])) {
    $conv = own_conversation($user, $in['conversationId']);
    if (!empty($in['courseId']) && parse_id('crs', $in['courseId']) !== (int)$conv['course_id']) {
        json_error('A conversation can’t change course. Start a new conversation instead.', 409);
    }
}
$course = $conv ? q('SELECT * FROM courses WHERE course_id = ?', [$conv['course_id']])->fetch() : null;
if (!$course) {
    if (empty($in['courseId'])) json_invalid(['courseId' => 'Choose a course.'], 'Choose a course.');
    $course = own_course($user, $in['courseId']);
}
$courseId = (int)$course['course_id'];

$lectureId = null;
if (!empty($in['lectureId'])) {
    $lectureId = parse_id('lec', $in['lectureId']);
    if (!q("SELECT 1 FROM lectures WHERE lecture_id = ? AND course_id = ? AND status = 'ready'", [$lectureId, $courseId])->fetchColumn()) {
        json_invalid(['lectureId' => 'Choose a ready lecture from this course.'], 'That lecture isn’t a ready lecture in this course.');
    }
}

/* ---- The question (new, or the one before a reply being regenerated) ---- */
$userMessageId = null;
if (!empty($in['replaceMessageId'])) {
    if (!$conv) json_error('Message not found', 404);
    $oldId = parse_id('msg', $in['replaceMessageId']);
    $old = q("SELECT * FROM messages WHERE message_id = ? AND conversation_id = ? AND sender_type = 'assistant'", [$oldId, $conv['conversation_id']])->fetch();
    if (!$old) json_error('Message not found', 404);
    $prompt = q("SELECT message_content FROM messages WHERE conversation_id = ? AND sender_type = 'user' AND message_id < ?
                 ORDER BY message_id DESC LIMIT 1", [$conv['conversation_id'], $oldId])->fetchColumn();
    if ($prompt === false) json_invalid([], 'Nothing to regenerate.');
    $text = (string)$prompt;
    q('DELETE FROM messages WHERE message_id = ?', [$oldId]);
} else {
    $text = trim((string)($in['message'] ?? ''));
    if ($text === '') json_invalid(['message' => 'Type a question first.'], 'Type a question first.');
    if (mb_len($text) > MAX_MESSAGE) json_invalid(['message' => 'Use ' . MAX_MESSAGE . ' characters or fewer.'], 'Keep questions under ' . MAX_MESSAGE . ' characters.');
    if (!$conv) {
        q('INSERT INTO conversations (user_id, course_id, lecture_id, title, created_by) VALUES (?, ?, ?, ?, ?)', [$uid, $courseId, $lectureId, clip_title($text), $uid]);
        $conv = q('SELECT * FROM conversations WHERE conversation_id = ?', [db()->lastInsertId()])->fetch();
    }
    $userMessageId = add_message((int)$conv['conversation_id'], 'user', $text);
    log_activity($uid, 'chat_message', $courseId, 'Asked the AI Tutor: ' . clip_title($text), pub_id('conv', $conv['conversation_id']));
}
$convId = (int)$conv['conversation_id'];
q('UPDATE conversations SET lecture_id = ? WHERE conversation_id = ?', [$lectureId, $convId]);

/* ---- Retrieval: ONLY this course (and lecture, when scoped) ---- */
$scopeSql = 'l.course_id = ? AND l.status = \'ready\'' . ($lectureId ? ' AND l.lecture_id = ?' : '');
$scope = $lectureId ? [$courseId, $lectureId] : [$courseId];
$pages = q("SELECT p.lecture_id, p.page_number, p.heading, p.body, l.title, l.lecture_number,
                   MATCH(p.heading, p.body) AGAINST (? IN NATURAL LANGUAGE MODE) AS score
            FROM lecture_pages p JOIN lectures l ON l.lecture_id = p.lecture_id
            WHERE $scopeSql AND MATCH(p.heading, p.body) AGAINST (? IN NATURAL LANGUAGE MODE)
            ORDER BY score DESC LIMIT " . CONTEXT_PAGES, [$text, ...$scope, $text])->fetchAll();
if (!$pages) {
    // Nothing matched: the first pages of the course's ready lectures
    $pages = q("SELECT p.lecture_id, p.page_number, p.heading, p.body, l.title, l.lecture_number
                FROM lecture_pages p JOIN lectures l ON l.lecture_id = p.lecture_id
                WHERE $scopeSql ORDER BY l.lecture_number IS NULL, l.lecture_number, l.lecture_id, p.page_number
                LIMIT " . CONTEXT_PAGES, $scope)->fetchAll();
}

/** How a source is shown to the model and in chips: the lecture TITLE, plus its number only when it has one. */
$sourceLabel = fn(array $p): string => ($p['lecture_number'] !== null ? "Lecture {$p['lecture_number']}: " : '') . "\"{$p['title']}\"";

if (!$pages) {
    // No ready lecture text in this course: answer without calling the model
    $reply = "There are no ready lectures to read in {$course['code']} yet. Upload a lecture and I'll answer from it.";
    $mid = add_message($convId, 'assistant', $reply, [], []);
    respond($convId, $userMessageId, $mid);
}

/* ---- The prompt ---- */
$system = "You are TutorAI, a study tutor for the course {$course['code']} — {$course['title']}.\n"
    . "Answer ONLY from the numbered sources below (lecture pages). Do not use outside knowledge.\n"
    . "Cite every fact with the NUMBER of its source in square brackets, e.g. [1] or [2][3].\n"
    . "Cite ONLY with those numbers: never write lecture numbers, lecture titles or page numbers as a citation, and never cite a number that isn't listed.\n"
    . "If the pages don't cover the question, say so plainly and suggest what the student could look for instead.\n"
    . "Use Markdown: short paragraphs, bullet lists and **bold** key terms. Keep answers focused.\n\n"
    . "Sources:\n";
foreach (array_values($pages) as $i => $p) {
    $system .= "\n--- [" . ($i + 1) . '] ' . $sourceLabel($p) . ", p. {$p['page_number']}" . ($p['heading'] !== '' ? " — {$p['heading']}" : '') . " ---\n"
        . mb_substr($p['body'], 0, PAGE_CHARS) . "\n";
}

$history = array_reverse(q("SELECT sender_type, message_content FROM messages
    WHERE conversation_id = ? AND status <> 'error' AND message_content <> '' AND message_id <> ?
    ORDER BY message_id DESC LIMIT " . HISTORY_MESSAGES, [$convId, $userMessageId ?? 0])->fetchAll());
$chat = [['role' => 'system', 'content' => $system]];
foreach ($history as $h) $chat[] = ['role' => $h['sender_type'], 'content' => $h['message_content']];
$chat[] = ['role' => 'user', 'content' => $text];

/* ---- OpenAI ---- */
$answer = openai_chat($chat);
if ($answer === null) {
    $failedId = add_message($convId, 'assistant', '', null, null, 'error');
    http_response_code(503);
    echo json_encode([
        'success' => false,
        'message' => 'The AI Tutor couldn’t answer just now. Please try again.',
        'conversation' => conversation_out(q('SELECT * FROM conversations WHERE conversation_id = ?', [$convId])->fetch()),
        'userMessage' => $userMessageId ? message_by_id($userMessageId) : null,
        'failedMessage' => message_by_id($failedId),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/* ---- Citations: keep only [n] that match a source we sent (course isolation re-check) ----
 * Sources are renumbered in the order the answer first cites them, so [1] in the text is
 * sources[0] in messages.sources (the "Sources for the latest answer" panel numbers them the same way).
 * Each [n] becomes a link to that lecture page; numbers we didn't send are dropped. */
$sent = array_values($pages);
$display = [];        // model's source number => number shown to the student
$sources = [];
$context = [];
$answer = preg_replace_callback('/\[(\d{1,2}(?:\s*,\s*\d{1,2})*)\](?!\()/', function ($m) use ($sent, &$display, &$sources, &$context, $sourceLabel) {
    $out = '';
    foreach (preg_split('/\s*,\s*/', $m[1]) as $n) {
        $p = $sent[(int)$n - 1] ?? null;
        if (!$p) continue;                                        // not a source we sent: drop it
        $lid = pub_id('lec', $p['lecture_id']);
        $page = (int)$p['page_number'];
        if (!isset($display[(int)$n])) {
            $display[(int)$n] = count($display) + 1;
            $sources[] = ['lectureId' => $lid, 'page' => $page, 'snippet' => trim(preg_replace('/\s+/u', ' ', mb_substr($p['body'], 0, 160)))];
            // "Used:" chips under the answer
            $context[] = ['type' => 'lecture', 'label' => ($p['lecture_number'] !== null ? "Lecture {$p['lecture_number']}" : mb_strimwidth($p['title'], 0, 32, '…')) . " p.$page",
                          'ref' => ['lectureId' => $lid], 'link' => 'pages/student/lecture.html?id=' . rawurlencode($lid) . "&page=$page"];
        }
        $out .= '[\\[' . $display[(int)$n] . '\\]](lecture.html?id=' . rawurlencode($lid) . "&page=$page)";
    }
    return $out;
}, $answer);
// Old-style citations the model may still invent, e.g. "(Lecture 9, p. 8)", match nothing we sent: remove them
$answer = preg_replace('/\s*\((?:Lecture|Lec\.)\s[^()]*?p(?:age|\.)\s*\d+\)/u', '', $answer);
$answer = trim(preg_replace(['/(?<=\S)[ \t]{2,}(?=\S)/u', '/[ \t]+([.,;:])/u'], [' ', '$1'], $answer));

$mid = add_message($convId, 'assistant', $answer, $sources, $context);
respond($convId, $userMessageId, $mid);

/* ======================================================================== */

function respond(int $convId, ?int $userMessageId, int $assistantId): void
{
    json_ok([
        'conversation' => conversation_out(q('SELECT * FROM conversations WHERE conversation_id = ?', [$convId])->fetch()),
        'userMessage' => $userMessageId ? message_by_id($userMessageId) : null,
        'message' => message_by_id($assistantId),
    ]);
}
