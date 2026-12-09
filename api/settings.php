<?php
/**
 * TutorAI — the signed-in user's settings (table user_settings: one row per setting)
 *   GET   settings.php?action=get
 *   PATCH settings.php?action=update   any of { notifications: { lectureReady, quizReady, weeklySummary,
 *                                       studyReminders }, weeklyGoalDays (1–7), reducedMotion ('system'|'reduce') }
 * → { notifications, weeklyGoalDays, reducedMotion, updatedAt } (defaults until saved)
 */
declare(strict_types=1);
require_once __DIR__ . '/quiz_lib.php';

$user = require_login();
$uid = (int)$user['user_id'];

switch (action()) {
    case 'get':
        require_method('GET');
        json_ok(user_settings($uid));
    case 'update':
        require_method('PATCH');
        $in = read_json_body();
        $errors = [];
        $save = [];
        if (array_key_exists('weeklyGoalDays', $in)) {
            if (!is_int($in['weeklyGoalDays']) || $in['weeklyGoalDays'] < 1 || $in['weeklyGoalDays'] > 7) $errors['weeklyGoalDays'] = 'Choose between 1 and 7 days.';
            else $save['weekly_goal_days'] = (string)$in['weeklyGoalDays'];
        }
        if (array_key_exists('reducedMotion', $in)) {
            if (!in_array($in['reducedMotion'], ['system', 'reduce'], true)) $errors['reducedMotion'] = 'Choose a motion setting.';
            else $save['reduced_motion'] = $in['reducedMotion'];
        }
        if (array_key_exists('notifications', $in)) {
            if (!is_array($in['notifications'])) $errors['notifications'] = 'Choose your notifications.';
            else {
                $current = user_settings($uid)['notifications'];
                foreach (array_keys(DEFAULT_NOTIFICATIONS) as $k) {
                    if (isset($in['notifications'][$k]) && is_bool($in['notifications'][$k])) $current[$k] = $in['notifications'][$k];
                }
                $save['notifications'] = json_encode($current);
            }
        }
        if ($errors) json_invalid($errors, 'Check the highlighted settings.');
        $stmt = db()->prepare('INSERT INTO user_settings (user_id, setting_name, setting_value, created_by) VALUES (?, ?, ?, ?)
                               ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        foreach ($save as $name => $value) $stmt->execute([$uid, $name, $value, $uid]);
        json_ok(user_settings($uid));
    default:
        json_error('Unknown action.', 404);
}
