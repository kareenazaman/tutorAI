<?php
/**
 * TutorAI — public app settings (no sign-in needed; nothing secret)
 *   GET app.php?action=settings → { maxUploadMb, allowedFileTypes, defaultQuizQuestions, aiEnabled,
 *                                   registrationOpen, maintenanceMessage }
 * The values come from admin_settings (edited in the admin console). PHP enforces them;
 * the pages use them for defaults and early checks.
 */
declare(strict_types=1);
require_once __DIR__ . '/helpers.php';

require_method('GET');
if (action() !== 'settings') json_error('Unknown action.', 404);
json_ok(public_app_settings());
