<?php
/**
 * Subscription licenses (type 'subscription') point at a plan and can be
 * flagged for review. v1 rows keep NULL / 0.
 *
 * licenses.type widens from VARCHAR(10) to VARCHAR(16) to fit
 * 'subscription'. Widening a VARCHAR keeps every existing value and is an
 * in-place change on MySQL 8 / MariaDB 10.6. SQLite does not enforce
 * lengths, so it is skipped there.
 */
declare(strict_types=1);

use GeckoX\Db;

return static function (): void {
    $add = [
        'ALTER TABLE licenses ADD COLUMN plan_id INT NULL',
        'ALTER TABLE licenses ADD COLUMN flagged_at BIGINT NOT NULL DEFAULT 0',
        'ALTER TABLE licenses ADD COLUMN flag_reason VARCHAR(190) NULL',
    ];
    foreach ($add as $sql) {
        try {
            Db::pdo()->exec($sql);
        } catch (\PDOException $e) {
            if (!preg_match('/Duplicate column|duplicate column/i', $e->getMessage())) {
                throw $e;
            }
        }
    }
    if (!Db::isSqlite()) {
        Db::pdo()->exec('ALTER TABLE licenses MODIFY type VARCHAR(16) NOT NULL');
    }
};
