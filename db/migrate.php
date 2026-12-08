<?php
/**
 * TutorAI — bring an existing database up to date (safe to re-run)
 *   php db/migrate.php
 * A fresh import of db/tutorai_schema.sql already includes everything here.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit('Run migrations from this computer only.');
}
require_once dirname(__DIR__) . '/api/db.php';

$columns = [
    ['attempts', 'question_order',    "JSON NULL AFTER flagged"],
    ['attempts', 'shuffle_options',   "TINYINT(1) NOT NULL DEFAULT 0 AFTER question_order"],
    ['attempts', 'results_viewed_at', "DATETIME(3) NULL AFTER submitted_at"],
    ['quizzes', 'status', "ENUM('draft','ready') NOT NULL DEFAULT 'ready' AFTER time_limit_min"],
    ['lecture_summaries', 'model', "VARCHAR(60) NULL AFTER sources"],
    ['lecture_notes', 'model', "VARCHAR(60) NULL AFTER sources"],
];
foreach ($columns as [$table, $column, $definition]) {
    $exists = q('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $column])->fetchColumn();
    if ($exists) { echo "ok       $table.$column\n"; continue; }
    // Table/column names come from the fixed list above
    db()->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
    echo "added    $table.$column\n";
}
