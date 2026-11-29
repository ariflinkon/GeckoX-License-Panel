<?php

/**
 * GecoX License Dashboard migration (for the dashboard, not for this app).
 *
 * Adds Grocery & Super Shop Pro as a server-installed (API v2) product with
 * four plans. Copy this file into the dashboard's database/migrations/ folder
 * and apply it with `php bin/migrate.php` or Admin -> Database Updates.
 *
 * Same pattern as 006_jobwork_product_and_plans.php: inserts only what is
 * missing, so later edits made in the admin are kept. Limits are starting
 * values to edit; no prices are stored.
 *
 * Entitlement keys read by Grocery & Super Shop Pro (null = unlimited):
 *   max_branches, max_users, max_products, max_tenants (1 = single business;
 *   null = GeckoX cloud with many businesses), modules (string[]), offline_pos (bool).
 *
 * NOTE: Admin -> Plans currently re-saves entitlements with Jobwork's keys
 * only (AdminV2::planSave). Editing one of these plans there would drop the
 * keys above. Edit them in the database, or update the Plans screen first.
 */
declare(strict_types=1);

use GeckoX\Db;
use GeckoX\Util;

return static function (): void {
    $now = Util::now();

    if (!Db::one("SELECT id FROM products WHERE code = 'geckox-grocery'")) {
        Db::insert('products', [
            'code' => 'geckox-grocery', 'key_prefix' => 'GSP', 'name' => 'Grocery & Super Shop Pro',
            'description' => 'Grocery, super shop and supermarket management for Bangladesh (self-hosted or GeckoX cloud, subscription).',
            'version' => '0.2.0', 'min_version' => '0.2.0', 'status' => 'active', 'kind' => 'installation',
            'default_max_devices' => 1, 'default_offline_days' => 14,
            'trial_options' => '20160', 'trial_default_minutes' => 20160, 'trial_max_devices' => 1,   // 14 days
            'update_entitlement_months' => 12, 'policy_version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $productId = (int) Db::val("SELECT id FROM products WHERE code = 'geckox-grocery'");

    $core = ['pos', 'inventory', 'purchases', 'customers', 'reports'];
    $business = array_merge($core, ['accounting', 'multi_branch', 'promotions', 'loyalty', 'online_orders']);
    $all = array_merge($business, ['hr', 'api', 'warehouses']);

    // [code, name, installations, entitlements, sort]
    // "platform" is GeckoX's own cloud installation. Its low sort keeps it out of
    // the trial fallback, which uses the last plan by sort (enterprise).
    $plans = [
        ['platform', 'GeckoX Cloud (internal)', 2, ['max_branches' => null, 'max_users' => null, 'max_products' => null, 'max_tenants' => null, 'modules' => $all, 'offline_pos' => true], 5],
        ['starter', 'Starter', 1, ['max_branches' => 1, 'max_users' => 3, 'max_products' => 2000, 'max_tenants' => 1, 'modules' => $core, 'offline_pos' => true], 10],
        ['business', 'Business', 1, ['max_branches' => 3, 'max_users' => 15, 'max_products' => null, 'max_tenants' => 1, 'modules' => $business, 'offline_pos' => true], 20],
        ['enterprise', 'Enterprise', 2, ['max_branches' => null, 'max_users' => 50, 'max_products' => null, 'max_tenants' => 1, 'modules' => $all, 'offline_pos' => true], 30],
    ];
    foreach ($plans as [$code, $name, $installs, $ent, $sort]) {
        if (!Db::one('SELECT id FROM plans WHERE product_id = ? AND code = ?', [$productId, $code])) {
            Db::insert('plans', [
                'product_id' => $productId, 'code' => $code, 'name' => $name, 'billing_months' => 12,
                'entitlements' => json_encode($ent), 'trial_days' => 14, 'grace_days' => 7, 'offline_days' => 14,
                'max_installations' => $installs, 'sort' => $sort, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }
};
