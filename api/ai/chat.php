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

const CONTEXT_PAGES = 3;
const HISTORY_MESSAGES = 6;
const PAGE_CHARS = 3500;      // per page sent to the model

require_method('POST');
$user = require_login();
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
        q('INSERT INTO conversations (user_id, course_id, lecture_id, title) VALUES (?, ?, ?, ?)', [$uid, $courseId, $lectureId, clip_title($text)]);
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

$label = fn(array $p): string => $p['lecture_number'] !== null ? "Lecture {$p['lecture_number']}" : "Lecture “{$p['title']}”";

if (!$pages) {
    // No ready lecture text in this course: answer without calling the model
    $reply = "There are no ready lectures to read in {$course['code']} yet. Upload a lecture and I'll answer from it.";
    $mid = add_message($convId, 'assistant', $reply, [], []);
    respond($convId, $userMessageId, $mid);
}

/* ---- The prompt ---- */
$system = "You are TutorAI, a study tutor for the course {$course['code']} — {$course['title']}.\n"
    . "Answer ONLY from the lecture pages provided below. Do not use outside knowledge.\n"
    . "Cite every fact as (Lecture N, p. X) using the labels given with each page.\n"
    . "If the pages don't cover the question, say so plainly and suggest what the student could look for instead.\n"
    . "Use Markdown: short paragraphs, bullet lists and **bold** key terms. Keep answers focused.\n\n"
    . "Lecture pages:\n";
foreach ($pages as $p) {
    $system .= "\n--- [" . $label($p) . ", p. {$p['page_number']}]" . ($p['heading'] !== '' ? " {$p['heading']}" : '') . " ---\n"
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

/* ---- Sources: only cited pages that were actually provided (course isolation re-check) ---- */
$byKey = [];
foreach ($pages as $p) $byKey[$label($p) . '|' . $p['page_number']] = $p;
$sources = [];
$answer = preg_replace_callback('/\((Lecture\s+(?:\d+|“[^”]+”)),?\s*p(?:age|\.)?\s*(\d+)\)/u', function ($m) use ($byKey, &$sources) {
    $p = $byKey[$m[1] . '|' . (int)$m[2]] ?? null;
    if (!$p) return $m[0];
    $lid = pub_id('lec', $p['lecture_id']);
    $key = $lid . '|' . $p['page_number'];
    if (!isset($sources[$key])) {
        $snippet = trim(preg_replace('/\s+/u', ' ', mb_substr($p['body'], 0, 160)));
        $sources[$key] = ['lectureId' => $lid, 'page' => (int)$p['page_number'], 'snippet' => $snippet, 'label' => $m[1]];
    }
    // Same link format as the rest of the app: opens the lecture at that page
    return "([{$m[1]}, p. {$p['page_number']}](lecture.html?id=" . rawurlencode($lid) . "&page={$p['page_number']}))";
}, $answer);
// "Used:" chips — the cited pages, linking to the lecture reader
$context = [];
foreach ($sources as $k => $s) {
    $context[] = ['type' => 'lecture', 'label' => "{$s['label']} p.{$s['page']}", 'ref' => ['lectureId' => $s['lectureId']],
                  'link' => 'pages/student/lecture.html?id=' . rawurlencode($s['lectureId']) . "&page={$s['page']}"];
    unset($sources[$k]['label']);
}
$sources = array_values($sources);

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

/** Chat Completions via curl, 30 s timeout. Returns the reply text, or null on any failure (logged, never shown). */
function openai_chat(array $messages): ?string
{
    if (OPENAI_API_KEY === '') {
        error_log('[TutorAI] OPENAI_API_KEY is not set');
        return null;
    }
    $ch = curl_init(OPENAI_BASE_URL . '/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . OPENAI_API_KEY],
        CURLOPT_POSTFIELDS => json_encode(['model' => OPENAI_MODEL, 'messages' => $messages, 'temperature' => 0.2, 'max_tokens' => 700],
                                          JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false || $status !== 200) {
        error_log("[TutorAI] OpenAI call failed (HTTP $status) " . ($err ?: mb_substr((string)$raw, 0, 300)));
        return null;
    }
    $data = json_decode((string)$raw, true);
    $text = $data['choices'][0]['message']['content'] ?? null;
    return is_string($text) && trim($text) !== '' ? trim($text) : null;
}
