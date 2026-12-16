<?php
/**
 * Dev-only router for tests/store_check.php (not reachable from the web; the folder is web-denied).
 * POST /hook stores the webhook it receives in GX_TEST_DIR/hooks.log (the fake geckox.net); everything else goes
 * through the real front controller public/index.php.
 */
declare(strict_types=1);

$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
if ($path === '/hook') {
    $dir = (string) getenv('GX_TEST_DIR');
    file_put_contents("$dir/hooks.log", json_encode(['headers' => ['event' => $_SERVER['HTTP_X_GX_EVENT'] ?? '', 'ts' => $_SERVER['HTTP_X_GX_TIMESTAMP'] ?? '',
        'sig' => $_SERVER['HTTP_X_GX_SIGNATURE'] ?? ''], 'body' => file_get_contents('php://input')]) . "\n", FILE_APPEND | LOCK_EX);
    http_response_code(204);
    return true;
}
if (str_starts_with($path, '/assets/')) {
    return false;
}
require dirname(__DIR__) . '/public/index.php';
