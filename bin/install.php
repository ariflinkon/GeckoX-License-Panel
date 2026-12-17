<?php
/**
 * Command-line installer (SSH). Example:
 *   php bin/install.php --db-dsn="mysql:host=localhost;dbname=u1_geckox;charset=utf8mb4" --db-user=u1_geckox --db-pass=... \
 *       --app-url=https://license.example.com --admin-email=you@example.com --admin-name="Your Name" --admin-password=...
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
define('GECKOX_APP_ROOT', dirname(__DIR__));
foreach (['Core', 'LicenseService', 'Api', 'Auth', 'View', 'Admin', 'Installer', 'Migrator', 'Subscriptions', 'LicenseV2', 'Portal', 'AdminV2', 'Catalog', 'Backup', 'Store', 'TwoFactor', 'AdminTools', 'Reports', 'GDriveBroker'] as $f) {
    require GECKOX_APP_ROOT . '/app/' . $f . '.php';
}
$o = getopt('', ['db-dsn:', 'db-user::', 'db-pass::', 'app-url:', 'base-path::', 'admin-email:', 'admin-name:', 'admin-password:', 'mail-from::',
    'support-phone::', 'support-email::', 'no-https']);
try {
    $pub = GeckoX\Installer::install([
        'db_dsn' => $o['db-dsn'] ?? '', 'db_user' => $o['db-user'] ?? '', 'db_pass' => $o['db-pass'] ?? '', 'app_url' => $o['app-url'] ?? '',
        'base_path' => $o['base-path'] ?? '', 'admin_email' => $o['admin-email'] ?? '', 'admin_name' => $o['admin-name'] ?? '',
        'admin_password' => $o['admin-password'] ?? '', 'mail_from' => $o['mail-from'] ?? '', 'support_phone' => $o['support-phone'] ?? '',
        'support_email' => $o['support-email'] ?? '', 'require_https' => !isset($o['no-https']),
    ]);
    echo "Installed.\nPublic key for the Excel build:\n" . $pub['kid'] . ':' . $pub['xy_b64u'] . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Installation failed: ' . $e->getMessage() . "\n");
    exit(1);
}
