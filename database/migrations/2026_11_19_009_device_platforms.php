<?php
/**
 * Device-based product platforms (1.3.0).
 *
 * Products activated per device (kind = 'device', API v1) now say what they are:
 *   products.platform = 'excel'    Excel workbook (every existing device product)
 *                       'desktop'  Desktop software for Windows / macOS
 *                       'android'  Android app (APK or Play Store)
 * products.download_url is an optional link to the installer, APK or store page,
 * shown to admins next to a new license key so it can be sent with the key.
 *
 * Additive only: two nullable columns plus a backfill. API v1 and v2 do not
 * read them. Safe to re-run.
 */
declare(strict_types=1);

use GeckoX\Db;

return static function (): void {
    foreach (['ALTER TABLE products ADD COLUMN platform VARCHAR(16) NULL', 'ALTER TABLE products ADD COLUMN download_url VARCHAR(255) NULL'] as $sql) {
        try {
            Db::pdo()->exec($sql);
        } catch (\PDOException $e) {
            if (!preg_match('/Duplicate column|duplicate column/i', $e->getMessage())) {
                throw $e;
            }
        }
    }
    Db::q("UPDATE products SET platform = 'excel' WHERE platform IS NULL AND COALESCE(kind, 'device') <> 'installation'");
};
