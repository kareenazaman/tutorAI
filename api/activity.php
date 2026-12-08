<?php
/**
 * TutorAI — the student's recent activity (newest first, with course and link)
 *   GET activity.php?action=list&limit=20
 */
declare(strict_types=1);
require_once __DIR__ . '/quiz_lib.php';

$user = require_login();
require_method('GET');
if (action() !== 'list') json_error('Unknown action.', 404);
json_ok(recent_activity((int)$user['user_id'], (int)($_GET['limit'] ?? 20)));
