<?php
/**
 * 2.1.0: Google Drive backup broker (SamityX Pro and other Excel products).
 *
 *   device_gdrive_links     one row per product + device: the customer's Google account (e-mail), the Google
 *                           refresh token (AES-256-GCM, never stored in plain text), the Drive folder the app
 *                           uses, and when it was connected / last used / revoked
 *   gdrive_connect_states   short-lived (10 minute) one-time connect attempts: only hashes of the browser
 *                           state and the app's poll code are stored, plus the PKCE verifier (encrypted)
 *
 * The backup file itself never touches this server: the app uploads it straight to the customer's own Drive
 * with a short-lived access token from POST /api/v1/backup/gdrive/token.
 *
 * Additive only (two new tables and their indexes). Safe to re-run.
 */
declare(strict_types=1);

use GeckoX\Db;

return static function (): void {
    $sqlite = Db::isSqlite();
    $run = static function (string $sql): void {
        try {
            Db::pdo()->exec($sql);
        } catch (\PDOException $e) {
            if (!preg_match('/Duplicate column|duplicate column|already exists|Duplicate key name/i', $e->getMessage())) {
                throw $e;
            }
        }
    };
    $table = static fn (string $sql): string => $sqlite
        ? str_replace('AUTO_INCREMENT', 'AUTOINCREMENT', $sql)
        : str_replace('INTEGER PRIMARY KEY AUTO_INCREMENT', 'INT PRIMARY KEY AUTO_INCREMENT', $sql) . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    $run($table('CREATE TABLE IF NOT EXISTS device_gdrive_links (
  id INTEGER PRIMARY KEY AUTO_INCREMENT,
  license_id INT NOT NULL,
  device_id VARCHAR(40) NOT NULL,
  product_code VARCHAR(16) NOT NULL,
  google_email VARCHAR(190) NULL,
  refresh_token_enc TEXT NULL,
  scope VARCHAR(255) NULL,
  drive_folder_id VARCHAR(128) NULL,
  connected_at BIGINT NOT NULL DEFAULT 0,
  last_token_at BIGINT NOT NULL DEFAULT 0,
  revoked_at BIGINT NOT NULL DEFAULT 0,
  revoked_reason VARCHAR(40) NULL,
  updated_at BIGINT NOT NULL DEFAULT 0
)'));
    $run('CREATE UNIQUE INDEX uq_gdrive_links_device ON device_gdrive_links (product_code, device_id)');
    $run('CREATE INDEX idx_gdrive_links_license ON device_gdrive_links (license_id)');

    $run($table('CREATE TABLE IF NOT EXISTS gdrive_connect_states (
  id INTEGER PRIMARY KEY AUTO_INCREMENT,
  state_hash CHAR(64) NOT NULL UNIQUE,
  poll_hash CHAR(64) NOT NULL,
  license_id INT NOT NULL,
  device_id VARCHAR(40) NOT NULL,
  product_code VARCHAR(16) NOT NULL,
  verifier_enc VARCHAR(255) NOT NULL,
  result VARCHAR(16) NOT NULL DEFAULT \'pending\',
  created_at BIGINT NOT NULL,
  expires_at BIGINT NOT NULL,
  used_at BIGINT NOT NULL DEFAULT 0
)'));
    $run('CREATE INDEX idx_gdrive_states_device ON gdrive_connect_states (product_code, device_id)');
    $run('CREATE INDEX idx_gdrive_states_exp ON gdrive_connect_states (expires_at)');
};
