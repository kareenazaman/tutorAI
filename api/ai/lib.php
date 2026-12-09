<?php
/**
 * TutorAI — shared AI helpers (chat, quiz generation, summaries, study notes)
 *   openai_chat()        Chat Completions via curl; the key comes from .env and never leaves PHP
 *   ai_configured()      false when OPENAI_API_KEY is empty → endpoints answer AI_NOT_CONFIGURED
 *                        and the browser falls back to the demo (mock) generator
 *   lecture page helpers retrieval that never leaves the given course
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/quiz_lib.php';

const AI_UNAVAILABLE = 'The AI couldn’t do that just now. Please try again.';

function ai_configured(): bool { return OPENAI_API_KEY !== ''; }

/** The admin can switch AI features off (admin_settings.ai_enabled = 0): a friendly 503, no demo fallback. */
function require_ai_enabled(): void
{
    if (app_setting('ai_enabled') === '1') return;
    http_response_code(503);
    echo json_encode(['success' => false, 'code' => 'AI_DISABLED', 'message' => 'AI features are turned off by the administrator right now.']);
    exit;
}

/** 503 with code AI_NOT_CONFIGURED: the browser may use its demo generator instead. */
function require_ai_configured(): void
{
    require_ai_enabled();
    if (ai_configured()) return;
    http_response_code(503);
    echo json_encode(['success' => false, 'code' => 'AI_NOT_CONFIGURED', 'message' => 'AI generation isn’t configured on this server.']);
    exit;
}

/**
 * Chat Completions. Returns the reply text, or null on ANY failure (logged, never shown).
 * $json = true asks for a JSON object (response_format json_object).
 */
function openai_chat(array $messages, int $maxTokens = 700, int $timeout = 30, bool $json = false, float $temperature = 0.2): ?string
{
    if (!ai_configured()) {
        error_log('[TutorAI] OPENAI_API_KEY is not set');
        return null;
    }
    $body = ['model' => OPENAI_MODEL, 'messages' => $messages, 'temperature' => $temperature, 'max_tokens' => $maxTokens];
    if ($json) $body['response_format'] = ['type' => 'json_object'];
    $ch = curl_init(OPENAI_BASE_URL . '/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . OPENAI_API_KEY],
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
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

/** "Lecture 3" or "Lecture “Title”" — the label pages are cited with. */
function lecture_label(array $p): string
{
    return $p['lecture_number'] !== null ? "Lecture {$p['lecture_number']}" : "Lecture “{$p['title']}”";
}

/**
 * Pages of READY lectures in ONE course, optionally limited to some lectures.
 * Rows: lecture_id, page_number, heading, body, title, lecture_number, topic
 */
function course_pages(int $courseId, array $lectureIds = []): array
{
    $sql = "SELECT p.lecture_id, p.page_number, p.heading, p.body, l.title, l.lecture_number, l.topic
            FROM lecture_pages p JOIN lectures l ON l.lecture_id = p.lecture_id
            WHERE l.course_id = ? AND l.status = 'ready'";
    $params = [$courseId];
    if ($lectureIds) {
        $sql .= ' AND l.lecture_id IN (' . implode(',', array_fill(0, count($lectureIds), '?')) . ')';
        array_push($params, ...$lectureIds);
    }
    return q($sql . ' ORDER BY l.lecture_number IS NULL, l.lecture_number, l.lecture_id, p.page_number', $params)->fetchAll();
}

/** FULLTEXT ranking of a course's pages for some text (course-only, like the chat). */
function matching_pages(int $courseId, string $text, array $lectureIds = [], int $limit = 6): array
{
    if (trim($text) === '') return [];
    $sql = "SELECT p.lecture_id, p.page_number, MATCH(p.heading, p.body) AGAINST (? IN NATURAL LANGUAGE MODE) AS score
            FROM lecture_pages p JOIN lectures l ON l.lecture_id = p.lecture_id
            WHERE l.course_id = ? AND l.status = 'ready' AND MATCH(p.heading, p.body) AGAINST (? IN NATURAL LANGUAGE MODE)";
    $params = [$text, $courseId, $text];
    if ($lectureIds) {
        $sql .= ' AND l.lecture_id IN (' . implode(',', array_fill(0, count($lectureIds), '?')) . ')';
        array_push($params, ...$lectureIds);
    }
    return q($sql . ' ORDER BY score DESC LIMIT ' . max(1, min(20, $limit)), $params)->fetchAll();
}

/** A JSON object from a model reply (tolerates ```json fences). */
function decode_json_reply(?string $reply): ?array
{
    if ($reply === null) return null;
    $t = trim($reply);
    $t = preg_replace('/^```(?:json)?\s*|\s*```$/', '', $t);
    $data = json_decode($t, true);
    return is_array($data) ? $data : null;
}
