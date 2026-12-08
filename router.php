<?php
/**
 * Router for PHP's built-in server (development without Apache):
 *   php -S localhost:8080 router.php
 * Mirrors .htaccess: blocks dotfiles, uploads/ and the seed export.
 */
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/');
if (preg_match('#(^|/)\.|^/uploads/|^/db/seed-data\.json$#', $path)) {
    http_response_code(404);
    exit('Not found');
}
return false;   // let the built-in server handle everything else
