<?php
/**
 * TutorAI — AI Tutor storage helpers (conversations.php, ai/chat.php)
 * A conversation belongs to ONE user and ONE course, forever.
 */
declare(strict_types=1);
require_once __DIR__ . '/helpers.php';

const MAX_MESSAGE = 2000;

/** The conversation if it belongs to this user (and its course still does), else 404. */
function own_conversation(array $user, $convId): array
{
    $id = parse_id('conv', $convId);
    $c = $id ? q('SELECT v.* FROM conversations v JOIN courses c ON c.course_id = v.course_id
                  WHERE v.conversation_id = ? AND v.user_id = ? AND c.user_id = ?', [$id, $user['user_id'], $user['user_id']])->fetch() : null;
    if (!$c) json_error('Conversation not found', 404);
    return $c;
}

/** First line of real prose in a Markdown answer (for the conversation list). */
function preview_of(string $md): string
{
    foreach (preg_split('/\R/', $md) as $line) {
        $line = trim($line);
        if ($line === '' || preg_match('/^(#{1,6}\s|<|~~~|```|\$\$|\*\*From your)/', $line)) continue;
        $line = preg_replace('/\[([^\]]+)\]\([^)]+\)/', '$1', $line);
        $line = trim(preg_replace(['/^(\d+\.|-)\s+/', '/\*\*|[*`>#]/', '/\(\s*\)/', '/\s+/'], ['', '', '', ' '], $line));
        return mb_len($line) > 110 ? preg_replace('/\s+\S*$/u', '', mb_substr($line, 0, 109)) . '…' : $line;
    }
    return '';
}

function conversation_out(array $v): array
{
    $course = q('SELECT course_id, code, title, color FROM courses WHERE course_id = ?', [$v['course_id']])->fetch();
    $lecture = $v['lecture_id'] ? q('SELECT title FROM lectures WHERE lecture_id = ?', [$v['lecture_id']])->fetch() : null;
    $count = (int)q('SELECT COUNT(*) FROM messages WHERE conversation_id = ?', [$v['conversation_id']])->fetchColumn();
    $last = q('SELECT message_content FROM messages WHERE conversation_id = ? ORDER BY created_at DESC, message_id DESC LIMIT 1',
              [$v['conversation_id']])->fetchColumn();
    return [
        'id' => pub_id('conv', $v['conversation_id']), 'userId' => pub_id('usr', $v['user_id']),
        'courseId' => pub_id('crs', $v['course_id']), 'lectureId' => pub_id('lec', $v['lecture_id']),
        'title' => $v['title'], 'createdAt' => iso($v['created_at']), 'updatedAt' => iso($v['updated_at']),
        'course' => $course ? ['id' => pub_id('crs', $course['course_id']), 'code' => $course['code'], 'title' => $course['title'], 'color' => $course['color']] : null,
        'lectureTitle' => $lecture ? $lecture['title'] : null,
        'messageCount' => $count,
        'preview' => $last !== false ? preview_of((string)$last) : '',
    ];
}

/** messages row → { id, conversationId, role, content, sources (with lecture titles), context, status, stopped, createdAt } */
function message_out(array $m): array
{
    $sources = $m['sources'] ? (json_decode($m['sources'], true) ?: []) : [];
    $titles = [];
    foreach ($sources as &$s) {
        $lid = parse_id('lec', $s['lectureId'] ?? '');
        if (!array_key_exists($lid, $titles)) {
            $titles[$lid] = $lid ? q('SELECT title, lecture_number FROM lectures WHERE lecture_id = ?', [$lid])->fetch() : false;
        }
        $l = $titles[$lid];
        $s['lectureTitle'] = $l ? $l['title'] : null;
        $s['lectureNumber'] = $l && $l['lecture_number'] !== null ? (int)$l['lecture_number'] : null;
        $s['missing'] = !$l;
    }
    unset($s);
    return [
        'id' => pub_id('msg', $m['message_id']), 'conversationId' => pub_id('conv', $m['conversation_id']),
        'role' => $m['sender_type'], 'content' => $m['message_content'], 'sources' => $sources,
        'context' => $m['context'] ? (json_decode($m['context'], true) ?: []) : [],
        'status' => $m['status'] === 'error' ? 'error' : 'complete', 'stopped' => $m['status'] === 'stopped',
        'createdAt' => iso($m['created_at']),
    ];
}

function message_by_id(int $id): array
{
    return message_out(q('SELECT * FROM messages WHERE message_id = ?', [$id])->fetch());
}

/** Insert a message and bump the conversation's updated_at. Returns the new message id. */
function add_message(int $convId, string $role, string $content, ?array $sources = null, ?array $context = null, string $status = 'complete'): int
{
    q('INSERT INTO messages (conversation_id, sender_type, message_content, sources, context, status, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)', [
        $convId, $role, $content,
        $sources === null ? null : json_encode($sources, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        $context === null ? null : json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        $status, actor_id(),   // the student who asked (also for the AI's reply, which their request created)
    ]);
    $id = (int)db()->lastInsertId();
    q('UPDATE conversations SET updated_at = ? WHERE conversation_id = ?', [now_db(), $convId]);
    return $id;
}

/** A conversation title from the first question. */
function clip_title(string $text): string
{
    $t = trim(preg_replace('/\s+/u', ' ', $text));
    return mb_len($t) > 60 ? preg_replace('/\s+\S*$/u', '', mb_substr($t, 0, 59)) . '…' : $t;
}
