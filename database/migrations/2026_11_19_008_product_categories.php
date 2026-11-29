<?php
/**
 * Product categories for the admin dashboard (1.3.0).
 *
 * Every product now belongs to one clear category:
 *   - Excel-Based  (kind = 'device', local/desktop, API v1)   -> hosting stays NULL
 *   - Cloud Server (kind = 'installation', hosting = 'cloud')
 *   - Self-Hosted  (kind = 'installation', hosting = 'self_hosted')
 *   - a server product offered both ways has hosting = 'both'
 *
 * Server licenses record where that customer runs the product
 * (licenses.hosting = 'cloud' | 'self_hosted'), so a product sold both ways
 * still lists each customer under the right menu.
 *
 * Additive only: two nullable columns plus a backfill. API v1 and v2 do not
 * read them. Safe to re-run.
 */
declare(strict_types=1);

use GeckoX\Db;

return static function (): void {
    foreach (['ALTER TABLE products ADD COLUMN hosting VARCHAR(16) NULL', 'ALTER TABLE licenses ADD COLUMN hosting VARCHAR(16) NULL'] as $sql) {
        try {
            Db::pdo()->exec($sql);
        } catch (\PDOException $e) {
            if (!preg_match('/Duplicate column|duplicate column/i', $e->getMessage())) {
                throw $e;
            }
        }
    }

    // Server products: Grocery & Super Shop Pro runs on GeckoX cloud or on the customer's server;
    // every other server product so far is self-hosted. Change it any time under Products -> Edit.
    Db::q("UPDATE products SET hosting = 'both' WHERE kind = 'installation' AND hosting IS NULL AND code = 'geckox-grocery'");
    Db::q("UPDATE products SET hosting = 'self_hosted' WHERE kind = 'installation' AND hosting IS NULL");

    // Existing server licenses: single-hosting products follow the product; for "both" the
    // internal cloud plan ("platform") is cloud and everything else starts as self-hosted.
    Db::q("UPDATE licenses SET hosting = (SELECT p.hosting FROM products p WHERE p.id = licenses.product_id)
        WHERE hosting IS NULL AND product_id IN (SELECT id FROM products WHERE kind = 'installation' AND hosting IN ('cloud', 'self_hosted'))");
    Db::q("UPDATE licenses SET hosting = 'cloud'
        WHERE hosting IS NULL AND plan_id IN (SELECT id FROM plans WHERE code = 'platform')
        AND product_id IN (SELECT id FROM products WHERE kind = 'installation' AND hosting = 'both')");
    Db::q("UPDATE licenses SET hosting = 'self_hosted'
        WHERE hosting IS NULL AND product_id IN (SELECT id FROM products WHERE kind = 'installation' AND hosting = 'both')");
};
