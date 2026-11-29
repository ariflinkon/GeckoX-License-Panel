<?php
/**
 * First-time installation: writes config.php, creates the database tables, the ES256 signing key,
 * the Pharmacy Stock & Expiry Manager Pro product, default settings and the first Super Admin.
 */
declare(strict_types=1);

namespace GeckoX;

final class Installer
{
    /** Hosting checks shown before anything is written. */
    public static function requirementProblems(): array
    {
        $p = [];
        if (PHP_VERSION_ID < 80200) {
            $p[] = 'PHP 8.2 or newer is required (this server runs ' . PHP_VERSION . '). In hPanel: Advanced -> PHP Configuration.';
        }
        foreach (['pdo', 'openssl', 'mbstring', 'json'] as $ext) {
            if (!extension_loaded($ext)) {
                $p[] = "PHP extension '$ext' is not enabled (hPanel: Advanced -> PHP Configuration -> PHP extensions).";
            }
        }
        if (!extension_loaded('pdo_mysql') && !extension_loaded('pdo_sqlite')) {
            $p[] = "PHP extension 'pdo_mysql' is not enabled.";
        }
        if (!defined('PASSWORD_ARGON2ID')) {
            $p[] = 'This PHP build has no Argon2id password hashing. Choose another PHP 8.2/8.3 build in hPanel or ask Hostinger support to enable it.';
        }
        if (!is_writable(GECKOX_APP_ROOT . '/config') || !is_writable(GECKOX_APP_ROOT . '/storage')) {
            $p[] = 'The config/ and storage/ folders must be writable by PHP (File Manager -> Permissions 755).';
        }
        return $p;
    }

    public static function install(array $in): array
    {
        $root = GECKOX_APP_ROOT;
        foreach (self::requirementProblems() as $problem) {
            throw new \RuntimeException($problem);
        }
        $cfgFile = $root . '/config/config.php';
        if (is_file($cfgFile)) {
            throw new \RuntimeException('Already installed (config/config.php exists).');
        }
        foreach (['admin_email', 'admin_name', 'admin_password', 'app_url', 'db_dsn'] as $k) {
            if (trim((string) ($in[$k] ?? '')) === '') {
                throw new \RuntimeException("Missing value: $k");
            }
        }
        if (!filter_var($in['admin_email'], FILTER_VALIDATE_EMAIL)) {
            throw new \RuntimeException('Admin e-mail is not valid.');
        }
        if ($p = Auth::passwordProblem((string) $in['admin_password'])) {
            throw new \RuntimeException($p);
        }
        $cfg = [
            'db_dsn' => (string) $in['db_dsn'], 'db_user' => (string) ($in['db_user'] ?? ''), 'db_pass' => (string) ($in['db_pass'] ?? ''),
            'app_url' => rtrim((string) $in['app_url'], '/'), 'base_path' => rtrim((string) ($in['base_path'] ?? ''), '/'),
            'pepper' => bin2hex(random_bytes(32)), 'key_dir' => $root . '/storage/keys', 'signing_kid' => 'k' . gmdate('Ymd'),
            'require_https' => (bool) ($in['require_https'] ?? true), 'trust_proxy_https' => false, 'display_timezone' => 'Asia/Dhaka',
            'mail_from' => (string) ($in['mail_from'] ?? ''),
        ];
        foreach ($cfg as $k => $v) {
            Config::set($k, $v);
        }
        Db::pdo();                                                          // fails early on wrong DB credentials
        Db::installSchema($root . '/database/schema.sql');
        Migrator::run();
        if (!is_dir($cfg['key_dir'])) {
            mkdir($cfg['key_dir'], 0700, true);
        }
        $existingKeys = glob($cfg['key_dir'] . '/signing-*.pem') ?: [];
        if ($existingKeys) {                                                // re-run after a failed attempt: keep the key already created
            $cfg['signing_kid'] = substr(basename($existingKeys[0], '.pem'), 8);
            Config::set('signing_kid', $cfg['signing_kid']);
            $pub = Crypto::publicKeyInfo($cfg['signing_kid']);
        } else {
            $pub = Crypto::generateSigningKey($cfg['signing_kid']);
        }
        $now = Util::now();
        if (!Db::one("SELECT id FROM products WHERE code = 'PSEM'")) Db::insert('products', ['code' => 'PSEM', 'key_prefix' => 'PHM', 'name' => 'Pharmacy Stock & Expiry Manager Pro',
            'description' => 'Excel-based pharmacy stock, batch, expiry and accounts manager for Bangladesh.', 'version' => '1.0.0', 'status' => 'active',
            'default_max_devices' => 3, 'default_offline_days' => 30, 'trial_options' => '1440,4320,10080', 'trial_default_minutes' => 1440,
            'trial_max_devices' => 1, 'update_entitlement_months' => 12, 'policy_version' => 1, 'created_at' => $now, 'updated_at' => $now]);
        foreach (['support_phone' => (string) ($in['support_phone'] ?? ''), 'support_email' => (string) ($in['support_email'] ?? ''), 'support_website' => '',
                     'trial_verify_minutes' => '240', 'trial_retry_minutes' => '120', 'paid_verify_days' => '7', 'rl_activate_per_hour' => '20'] as $k => $v) {
            Util::saveSetting($k, $v);
        }
        if (!Db::one('SELECT id FROM admins WHERE email = ?', [strtolower((string) $in['admin_email'])])) Db::insert('admins', ['email' => strtolower((string) $in['admin_email']), 'name' => (string) $in['admin_name'], 'role' => 'super_admin', 'status' => 'active',
            'password_hash' => Auth::hash((string) $in['admin_password']), 'created_at' => $now, 'updated_at' => $now]);
        $php = "<?php\n// Generated by the GeckoX installer on " . gmdate('Y-m-d H:i') . " UTC. Keep this file private.\nreturn " . var_export($cfg, true) . ";\n";
        file_put_contents($cfgFile, $php);
        @chmod($cfgFile, 0600);
        @unlink($root . '/config/setup-code.txt');
        Util::security('info', 'platform.installed', ['admin' => $in['admin_email']]);
        return $pub;
    }
}
