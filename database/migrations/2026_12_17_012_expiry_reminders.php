<?php
/**
 * 2.2.0: expiry reminders to geckox.net, and WooCommerce removed.
 *
 *   expiry_reminders   one row per license + end date + reminder day ("license.expiring" 14/7/3/1 days before, and
 *                      "license.expired" when a subscription period ends), so the cron sends each reminder once.
 *                      A renewal changes the end date, so reminders start over for the new period.
 *
 * Also forgets the WooCommerce shop secret (the WooCommerce connection is gone; nothing reads these settings any more).
 * Order lines in shop_orders are NOT touched: geckox.net orders keep working and older WooCommerce lines stay visible
 * in Admin → Orders as history.
 *
 * Additive only (one new table and its indexes). Safe to re-run.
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

    $run($table('CREATE TABLE IF NOT EXISTS expiry_reminders (
  id INTEGER PRIMARY KEY AUTO_INCREMENT,
  license_id INT NOT NULL,
  period_end BIGINT NOT NULL,
  stage INT NOT NULL,
  kind VARCHAR(16) NOT NULL,
  sent_at BIGINT NOT NULL
)'));
    $run('CREATE UNIQUE INDEX uq_expiry_reminders ON expiry_reminders (license_id, period_end, stage)');
    $run('CREATE INDEX idx_expiry_reminders_sent ON expiry_reminders (sent_at)');

    Db::q("DELETE FROM settings WHERE name IN ('woo_secret_enc', 'woo_secret_hint', 'woo_secret_created', 'woo_last_seen')");
};
