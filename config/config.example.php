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

    // Optional: Google Drive backup broker (SamityX Pro "Backup to Google Drive"). Leave the client id empty to keep it off.
    // Google Cloud Console → APIs & Services: enable the Google Drive API, OAuth consent screen with the scope
    // .../auth/drive.file, then Credentials → OAuth client ID → "Web application" with this exact redirect URI.
    // The secret stays on this server only; the apps never see it.
    'google_client_id' => '',
    'google_client_secret' => '',
    'google_redirect_uri' => '',           // empty = app_url + base_path + /portal/gdrive/callback, e.g. https://license.geckox.net/portal/gdrive/callback
    // 64 hex characters (php -r "echo bin2hex(random_bytes(32));") used to encrypt the stored Google refresh tokens
    // (AES-256-GCM). Empty = derived from the pepper. Changing it later means every customer connects Google Drive again.
    'gdrive_token_encryption_key' => '',
];
