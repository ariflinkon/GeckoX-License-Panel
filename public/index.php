<?php
/**
 * GeckoX Technology License Platform - single entry point (API + admin dashboard).
 * Upload the contents of this "public" folder to the web root of your license subdomain.
 * The application folder stays OUTSIDE the web root; set its location below if you changed it.
 */
declare(strict_types=1);

$appRoot = getenv('GECKOX_APP_ROOT') ?: dirname(__DIR__);          // e.g. /home/u123456789/geckox-license
if (is_file(__DIR__ . '/app-root.php')) {
    $appRoot = require __DIR__ . '/app-root.php';                    // created by the installer when the folders are split
}

require $appRoot . '/app/bootstrap.php';
GeckoX\Migrate::ensure();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
$base = rtrim((string) GeckoX\Config::get('base_path', ''), '/');
if ($base !== '' && str_starts_with($path, $base)) {
    $path = substr($path, strlen($base)) ?: '/';
}

if (rtrim($path, '/') === GeckoX\Shop::PATH) {
    GeckoX\Shop::handle($method);
} elseif (str_starts_with($path, GeckoX\Store::PREFIX . '/')) {
    GeckoX\Store::handle($method, $path);
} elseif (str_starts_with($path, '/api/v2/')) {
    GeckoX\LicenseV2::handle($method, $path);
} elseif (str_starts_with($path, '/api/')) {
    GeckoX\Api::handle($method, $path);
} elseif (str_starts_with($path, '/portal/')) {
    GeckoX\Portal::handle($method, $path);
} elseif ($path === '/' || str_starts_with($path, '/admin')) {
    if ($path === '/') {
        header('Location: ' . $base . '/admin', true, 302);
        exit;
    }
    GeckoX\Admin::handle($method, $path);
} else {
    http_response_code(404);
    header('Content-Type: text/plain');
    echo 'Not found';
}
