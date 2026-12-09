<?php
/**
 * TutorAI — the signed-in user's notifications (the bell in the top bar)
 *   GET   notifications.php?action=list                 newest first (latest 50)
 *   PATCH notifications.php?action=mark-read&id=ntf_…   one as read
 *   PATCH notifications.php?action=read-all             all as read
 * Created on real events: lecture ready (lectures.php), quiz submitted (attempts.php),
 * account deactivated / reactivated (admin.php).
 */
declare(strict_types=1);
require_once __DIR__ . '/quiz_lib.php';

$user = require_login();
$uid = (int)$user['user_id'];

switch (action()) {
    case 'list':
        require_method('GET');
        json_ok(array_map('notification_out', q('SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC, notification_id DESC LIMIT 50', [$uid])->fetchAll()));
    case 'mark-read':
        require_method('PATCH');
        $id = parse_id('ntf', $_GET['id'] ?? '');
        $n = $id ? q('SELECT * FROM notifications WHERE notification_id = ? AND user_id = ?', [$id, $uid])->fetch() : null;
        if (!$n) json_error('Notification not found', 404);
        q('UPDATE notifications SET is_read = 1 WHERE notification_id = ?', [$id]);
        json_ok(notification_out(q('SELECT * FROM notifications WHERE notification_id = ?', [$id])->fetch()));
    case 'read-all':
        require_method('PATCH');
        q('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0', [$uid]);
        json_ok(['ok' => true]);
    default:
        json_error('Unknown action.', 404);
}
