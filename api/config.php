<?php
/**
 * TutorAI — configuration
 * Reads KEY=VALUE pairs from the project's .env file (never committed;
 * copy .env.example to .env). Real environment variables win over .env.
 */
declare(strict_types=1);

(function () {
    $file = dirname(__DIR__) . '/.env';
    if (!is_readable($file)) return;
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
        [$key, $value] = array_map('trim', explode('=', $line, 2));
        // Strip optional surrounding quotes
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && substr($value, -1) === $value[0]) {
            $value = substr($value, 1, -1);
        }
        if (getenv($key) === false) $_ENV[$key] = $value;
    }
})();

/** A config value: real environment first, then .env, then the default. */
function env(string $key, ?string $default = null): ?string
{
    $v = getenv($key);
    if ($v !== false) return $v;
    return $_ENV[$key] ?? $default;
}

define('DB_HOST', env('DB_HOST', '127.0.0.1'));
define('DB_PORT', env('DB_PORT', '3306'));
define('DB_NAME', env('DB_NAME', 'tutorai'));
define('DB_USER', env('DB_USER', 'root'));
define('DB_PASS', env('DB_PASS', ''));

/** Show password-reset links on the page (no email server). Turn off in production. */
define('DEMO_RESET_LINKS', env('DEMO_RESET_LINKS', 'true') === 'true');

/** Uploads live outside public URLs' reach: uploads/{userId}/… (blocked by uploads/.htaccess). */
define('UPLOAD_DIR', dirname(__DIR__) . '/uploads');
define('MAX_UPLOAD_BYTES', 20 * 1024 * 1024);

define('OPENAI_API_KEY', env('OPENAI_API_KEY', ''));
define('OPENAI_MODEL', env('OPENAI_MODEL', 'gpt-4o-mini'));
/** Only change for testing against a local stand-in; the key is never sent anywhere else. */
define('OPENAI_BASE_URL', rtrim(env('OPENAI_BASE_URL', 'https://api.openai.com/v1'), '/'));
