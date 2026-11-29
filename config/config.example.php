<?php
/**
 * Copy to config.php (the installer does this for you) and fill in. NEVER upload config.php to a public folder
 * and never share it: it contains the database password and the server pepper.
 */
return [
    // Hostinger: hPanel → Databases → MySQL Databases. Host is usually "localhost".
    'db_dsn' => 'mysql:host=localhost;dbname=u123456789_geckox;charset=utf8mb4',
    'db_user' => 'u123456789_geckox',
    'db_pass' => 'CHANGE-ME',

    // Public address of the license server (no trailing slash) and the sub-path if it is not at the domain root.
    'app_url' => 'https://license.yourdomain.com',
    'base_path' => '',

    // 64 hex characters of server-side secret used to hash license keys and one-time codes (installer generates it).
    // Changing it later invalidates every issued key - keep a copy in your password manager.
    'pepper' => '',

    // Token signing key (private key file lives in storage/keys/signing-<kid>.pem, created by the installer).
    'key_dir' => __DIR__ . '/../storage/keys',
    'signing_kid' => 'k1',

    'require_https' => true,
    'trust_proxy_https' => false,          // set true only if your host terminates HTTPS in front of PHP and sets X-Forwarded-Proto
    'display_timezone' => 'Asia/Dhaka',
    'mail_from' => 'no-reply@yourdomain.com',
];
