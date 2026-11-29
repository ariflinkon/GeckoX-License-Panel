<?php
/**
 * 2.0.0: geckox.net store connection, two-step sign-in for admins, faster overview.
 *
 *   customers.external_ref   "geckox:<account id>" for customers created by the geckox.net store (unique)
 *   api_clients              API keys the store signs its requests with (secret stored encrypted)
 *   api_nonces               one-time request nonces (replay protection), purged by cron
 *   webhook_outbox           events queued for the store's webhook URL, retried with back-off
 *   admins.totp_*            two-step sign-in (TOTP app) and hashed recovery codes
 *   indexes                  for the overview counts, charts and the store look-ups
 *
 * Additive only (new tables, nullable or defaulted columns, indexes). Safe to re-run.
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

    // customers created by the store
    $run('ALTER TABLE customers ADD COLUMN external_ref VARCHAR(80) NULL');
    $run('CREATE UNIQUE INDEX uq_customers_external ON customers (external_ref)');

    $run($table('CREATE TABLE IF NOT EXISTS api_clients (
  id INTEGER PRIMARY KEY AUTO_INCREMENT,
  name VARCHAR(80) NOT NULL,
  key_id VARCHAR(40) NOT NULL UNIQUE,
  secret_enc TEXT NOT NULL,
  allowed_ips VARCHAR(255) NULL,
  status VARCHAR(12) NOT NULL DEFAULT \'active\',
  last_used_at BIGINT NOT NULL DEFAULT 0,
  last_ip VARCHAR(64) NULL,
  created_by INT NULL,
  created_at BIGINT NOT NULL,
  revoked_at BIGINT NOT NULL DEFAULT 0
)'));
    $run($table('CREATE TABLE IF NOT EXISTS api_nonces (
  nonce VARCHAR(64) PRIMARY KEY,
  client_id INT NOT NULL,
  expires_at BIGINT NOT NULL
)'));
    $run('CREATE INDEX idx_api_nonces_exp ON api_nonces (expires_at)');
    $run($table('CREATE TABLE IF NOT EXISTS webhook_outbox (
  id INTEGER PRIMARY KEY AUTO_INCREMENT,
  event_id VARCHAR(40) NOT NULL UNIQUE,
  event VARCHAR(48) NOT NULL,
  payload TEXT NOT NULL,
  status VARCHAR(12) NOT NULL DEFAULT \'queued\',
  attempts INT NOT NULL DEFAULT 0,
  next_attempt_at BIGINT NOT NULL DEFAULT 0,
  last_error VARCHAR(255) NULL,
  created_at BIGINT NOT NULL,
  sent_at BIGINT NOT NULL DEFAULT 0
)'));
    $run('CREATE INDEX idx_webhook_due ON webhook_outbox (status, next_attempt_at)');

    // two-step sign-in
    $run('ALTER TABLE admins ADD COLUMN totp_secret_enc TEXT NULL');
    $run('ALTER TABLE admins ADD COLUMN totp_enabled_at BIGINT NOT NULL DEFAULT 0');
    $run('ALTER TABLE admins ADD COLUMN totp_last_step BIGINT NOT NULL DEFAULT 0');
    $run('ALTER TABLE admins ADD COLUMN recovery_codes TEXT NULL');

    // speed: overview counts, charts and store look-ups
    $run('CREATE INDEX idx_licenses_type_status ON licenses (type, status)');
    $run('CREATE INDEX idx_licenses_product ON licenses (product_id, status)');
    $run('CREATE INDEX idx_licenses_created ON licenses (created_at)');
    $run('CREATE INDEX idx_customers_created ON customers (created_at)');
    $run('CREATE INDEX idx_events_action_at ON events (action, at)');
    $run('CREATE INDEX idx_subscriptions_created ON subscriptions (created_at)');
    $run('CREATE INDEX idx_devices_license ON devices (license_id, status)');
    $run('CREATE INDEX idx_shop_orders_customer ON shop_orders (customer_id)');
};
