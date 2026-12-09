<?php
/**
 * TutorAI — bring an existing database up to date (safe to re-run)
 *   php db/migrate.php
 * A fresh import of db/tutorai_schema.sql already includes everything here.
 *
 * Every table ends up with: a single-column primary key, created_at, and created_by
 * (INT UNSIGNED NULL → users.user_id ON DELETE SET NULL). Tables that had a composite
 * primary key get a new AUTO_INCREMENT id; the old pair stays as a UNIQUE key.
 * created_by / created_at are backfilled from the owning user and existing time columns.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit('Run migrations from this computer only.');
}
require_once dirname(__DIR__) . '/api/db.php';

$has = fn(string $table, string $column): bool => (bool)q('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $column])->fetchColumn();
$tableExists = fn(string $table): bool => (bool)q('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table])->fetchColumn();
$pkCols = fn(string $table): array => q("SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = 'PRIMARY' ORDER BY ORDINAL_POSITION", [$table])->fetchAll(PDO::FETCH_COLUMN);
$say = function (string $status, string $what) { printf("%-8s %s\n", $status, $what); };

/* ---- 1. Earlier additions ---------------------------------------------------- */
$columns = [
    ['attempts', 'question_order',    "JSON NULL AFTER flagged"],
    ['attempts', 'shuffle_options',   "TINYINT(1) NOT NULL DEFAULT 0 AFTER question_order"],
    ['attempts', 'results_viewed_at', "DATETIME(3) NULL AFTER submitted_at"],
    ['quizzes', 'status', "ENUM('draft','ready') NOT NULL DEFAULT 'ready' AFTER time_limit_min"],
    ['lecture_summaries', 'model', "VARCHAR(60) NULL AFTER sources"],
    ['lecture_notes', 'model', "VARCHAR(60) NULL AFTER sources"],
];
foreach ($columns as [$table, $column, $definition]) {
    if ($has($table, $column)) { $say('ok', "$table.$column"); continue; }
    // Table/column names come from the fixed lists in this file
    db()->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
    $say('added', "$table.$column");
}

/* ---- 2. Single-column primary keys (composite → id + UNIQUE pair) ------------- */
foreach (['user_settings', 'lecture_pages', 'quiz_lectures', 'attempt_answers'] as $table) {
    $pk = $pkCols($table);
    if ($pk === ['id']) { $say('ok', "$table.id primary key"); continue; }
    $pair = implode(', ', array_map(fn($c) => "`$c`", $pk));
    // The UNIQUE pair is added first, so foreign keys on its first column keep an index
    db()->exec("ALTER TABLE `$table` ADD UNIQUE KEY `uq_{$table}_pair` ($pair), DROP PRIMARY KEY,
                ADD COLUMN `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY FIRST");
    $say('changed', "$table: PRIMARY KEY (" . implode(', ', $pk) . ") → id, UNIQUE (" . implode(', ', $pk) . ')');
}

/* ---- 3. created_at where it is missing (backfilled from the row's own time) ---- */
$createdAtFrom = [
    'user_settings'   => 'UPDATE user_settings SET created_at = updated_at',
    'lectures'        => 'UPDATE lectures SET created_at = uploaded_at',
    'lecture_pages'   => 'UPDATE lecture_pages p JOIN lectures l ON l.lecture_id = p.lecture_id SET p.created_at = l.uploaded_at',
    'quiz_lectures'   => 'UPDATE quiz_lectures x JOIN quizzes z ON z.quiz_id = x.quiz_id SET x.created_at = z.created_at',
    'questions'       => 'UPDATE questions q JOIN quizzes z ON z.quiz_id = q.quiz_id SET q.created_at = z.created_at',
    'attempts'        => 'UPDATE attempts SET created_at = started_at',
    'attempt_answers' => 'UPDATE attempt_answers SET created_at = answered_at',
];
foreach ($createdAtFrom as $table => $backfill) {
    if ($has($table, 'created_at')) { $say('ok', "$table.created_at"); continue; }
    db()->exec("ALTER TABLE `$table` ADD COLUMN `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)");
    db()->exec($backfill);
    $say('added', "$table.created_at (backfilled)");
}

/* ---- 4. created_by everywhere (FK users, ON DELETE SET NULL), backfilled from the owner ---- */
$createdByFrom = [
    'users'             => 'UPDATE users SET created_by = user_id',
    'password_resets'   => 'UPDATE password_resets SET created_by = user_id',
    'user_settings'     => 'UPDATE user_settings SET created_by = user_id',
    'admin_actions'     => 'UPDATE admin_actions SET created_by = admin_id',
    'notifications'     => 'UPDATE notifications SET created_by = user_id',
    'courses'           => 'UPDATE courses SET created_by = user_id',
    'lectures'          => 'UPDATE lectures l JOIN courses c ON c.course_id = l.course_id SET l.created_by = c.user_id',
    'lecture_pages'     => 'UPDATE lecture_pages p JOIN lectures l ON l.lecture_id = p.lecture_id JOIN courses c ON c.course_id = l.course_id SET p.created_by = c.user_id',
    'lecture_summaries' => 'UPDATE lecture_summaries s JOIN lectures l ON l.lecture_id = s.lecture_id JOIN courses c ON c.course_id = l.course_id SET s.created_by = c.user_id',
    'lecture_notes'     => 'UPDATE lecture_notes s JOIN lectures l ON l.lecture_id = s.lecture_id JOIN courses c ON c.course_id = l.course_id SET s.created_by = c.user_id',
    'conversations'     => 'UPDATE conversations SET created_by = user_id',
    'messages'          => 'UPDATE messages m JOIN conversations v ON v.conversation_id = m.conversation_id SET m.created_by = v.user_id',
    'quizzes'           => 'UPDATE quizzes SET created_by = user_id',
    'quiz_lectures'     => 'UPDATE quiz_lectures x JOIN quizzes z ON z.quiz_id = x.quiz_id SET x.created_by = z.user_id',
    'questions'         => 'UPDATE questions q JOIN quizzes z ON z.quiz_id = q.quiz_id SET q.created_by = z.user_id',
    'attempts'          => 'UPDATE attempts SET created_by = user_id',
    'attempt_answers'   => 'UPDATE attempt_answers a JOIN attempts t ON t.attempt_id = a.attempt_id SET a.created_by = t.user_id',
    'activity_log'      => 'UPDATE activity_log SET created_by = user_id',
];
foreach ($createdByFrom as $table => $backfill) {
    if ($has($table, 'created_by')) { $say('ok', "$table.created_by"); continue; }
    db()->exec("ALTER TABLE `$table` ADD COLUMN `created_by` INT UNSIGNED NULL,
                ADD KEY `idx_{$table}_created_by` (`created_by`),
                ADD CONSTRAINT `fk_{$table}_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL");
    db()->exec($backfill);
    $say('added', "$table.created_by (backfilled)");
}

/* ---- 5. New tables (same rules) -------------------------------------------------- */
foreach (glob(__DIR__ . '/migrations/*.sql') ?: [] as $file) {
    $table = basename($file, '.sql');
    if ($tableExists($table)) { $say('ok', "table $table"); continue; }
    // One statement at a time (CREATE TABLE, then its seed INSERT)
    foreach (array_filter(array_map('trim', preg_split('/;\s*\n/', preg_replace('/^--.*$/m', '', file_get_contents($file))))) as $sql) db()->exec($sql);
    $say('created', "table $table");
}
