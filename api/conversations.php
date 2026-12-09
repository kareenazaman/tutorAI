<?php
/**
 * TutorAI — AI Tutor conversations and messages (owner only)
 *   GET    conversations.php?action=list[&courseId=crs_2001]
 *   GET    conversations.php?action=get&id=conv_6001
 *   POST   conversations.php?action=create            { courseId, lectureId?, title? }
 *   PATCH  conversations.php?action=rename&id=…       { title }
 *   DELETE conversations.php?action=delete&id=…       (messages cascade)
 *   GET    conversations.php?action=messages&id=…     oldest first
 *   PATCH  conversations.php?action=stop-message&id=msg_… { content }  keeps what was shown before Stop
 *   DELETE conversations.php?action=delete-all         every conversation of this user
 * Replies are created by api/ai/chat.php.
 */
declare(strict_types=1);
require_once __DIR__ . '/tutor_lib.php';

$user = require_login();
$uid = (int)$user['user_id'];

switch (action()) {
    case 'list':
        require_method('GET');
        $where = 'v.user_id = ? AND c.user_id = ?';
        $params = [$uid, $uid];
        if (!empty($_GET['courseId'])) {
            $where .= ' AND v.course_id = ?';
            $params[] = own_course($user, $_GET['courseId'])['course_id'];
        }
        $rows = q("SELECT v.* FROM conversations v JOIN courses c ON c.course_id = v.course_id WHERE $where
                   ORDER BY v.updated_at DESC, v.conversation_id DESC", $params)->fetchAll();
        json_ok(array_map('conversation_out', $rows));
    case 'get':
        require_method('GET');
        json_ok(conversation_out(own_conversation($user, $_GET['id'] ?? '')));
    case 'create':
        require_method('POST');
        $in = read_json_body();
        if (empty($in['courseId'])) json_invalid(['courseId' => 'Choose a course.'], 'Choose a course.');
        $course = own_course($user, $in['courseId']);
        $lectureId = null;
        if (!empty($in['lectureId'])) {
            $lectureId = parse_id('lec', $in['lectureId']);
            if (!q('SELECT 1 FROM lectures WHERE lecture_id = ? AND course_id = ?', [$lectureId, $course['course_id']])->fetchColumn()) {
                json_invalid(['lectureId' => 'That lecture isn’t in this course.'], 'That lecture isn’t in this course.');
            }
        }
        $title = mb_substr(str_in($in, 'title'), 0, 80) ?: 'New conversation';
        q('INSERT INTO conversations (user_id, course_id, lecture_id, title, created_by) VALUES (?, ?, ?, ?, ?)', [$uid, $course['course_id'], $lectureId, $title, $uid]);
        json_ok(conversation_out(q('SELECT * FROM conversations WHERE conversation_id = ?', [db()->lastInsertId()])->fetch()), 201);
    case 'rename':
        require_method('PATCH');
        $v = own_conversation($user, $_GET['id'] ?? '');
        $t = str_in(read_json_body(), 'title');
        if ($t === '') json_invalid(['title' => 'Enter a name for this conversation.'], 'Enter a name.');
        if (mb_len($t) > 80) json_invalid(['title' => 'Use 80 characters or fewer.'], 'Too long.');
        q('UPDATE conversations SET title = ?, updated_at = updated_at WHERE conversation_id = ?', [$t, $v['conversation_id']]);
        json_ok(conversation_out(q('SELECT * FROM conversations WHERE conversation_id = ?', [$v['conversation_id']])->fetch()));
    case 'delete':
        require_method('DELETE');
        $v = own_conversation($user, $_GET['id'] ?? '');
        q('DELETE FROM conversations WHERE conversation_id = ?', [$v['conversation_id']]);
        json_ok(['ok' => true]);
    case 'messages':
        require_method('GET');
        $v = own_conversation($user, $_GET['id'] ?? '');
        $rows = q('SELECT * FROM messages WHERE conversation_id = ? ORDER BY created_at, message_id', [$v['conversation_id']])->fetchAll();
        json_ok(array_map('message_out', $rows));
    case 'stop-message':
        require_method('PATCH');
        $mid = parse_id('msg', $_GET['id'] ?? '');
        $m = $mid ? q("SELECT m.* FROM messages m JOIN conversations v ON v.conversation_id = m.conversation_id
                       WHERE m.message_id = ? AND v.user_id = ? AND m.sender_type = 'assistant'", [$mid, $uid])->fetch() : null;
        if (!$m) json_error('Message not found', 404);
        $content = (string)(read_json_body()['content'] ?? $m['message_content']);
        q("UPDATE messages SET message_content = ?, status = 'stopped' WHERE message_id = ?", [mb_substr($content, 0, 20000), $mid]);
        json_ok(message_by_id($mid));
    case 'delete-all':
        require_method('DELETE');
        $n = q('DELETE FROM conversations WHERE user_id = ?', [$uid])->rowCount();
        json_ok(['deleted' => $n]);
    default:
        json_error('Unknown action.', 404);
}
