<?php

/**
 * GeckoX Travel (Travel & Hajj-Umrah Agency Software): an online tool on geckox.net, sold as a cloud subscription.
 *
 * The tool reads plan, end date and entitlements through geckox.net and keeps no copy of these numbers, so the
 * values below are the starting limits and are edited in Plans. null = unlimited, a missing key = not allowed.
 * The plan's code also decides which parts of the tool are open: starter, pro (leads, sub-agents, Hajj, ground
 * operations, matching, payroll, payment links) or business (branches and partner agencies too).
 *
 * Only the Pro plan has a trial. Inserts only what is missing, so edits made in admin are kept. No prices are stored.
 * Safe to re-run.
 */
declare(strict_types=1);

use GeckoX\Db;
use GeckoX\Util;

return static function (): void {
    $now = Util::now();
    if (!Db::one("SELECT id FROM products WHERE code = 'geckox-travel'")) {
        Db::insert('products', [
            'code' => 'geckox-travel', 'key_prefix' => 'GXTU', 'name' => 'GeckoX Travel',
            'description' => 'Software for travel, Hajj and Umrah agencies. Online tool on geckox.net, subscription.',
            'version' => '1.0.0', 'min_version' => '1.0.0', 'status' => 'active', 'kind' => 'installation', 'hosting' => 'cloud',
            'default_max_devices' => 1, 'default_offline_days' => 14,
            'trial_options' => '10080', 'trial_default_minutes' => 10080, 'trial_max_devices' => 1,   // 7 days
            'update_entitlement_months' => 12, 'policy_version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $productId = (int) Db::val("SELECT id FROM products WHERE code = 'geckox-travel'");

    $plans = [
        ['starter', 'Starter', 0, 10, ['max_users' => 3, 'max_batches' => 5, 'storage_gb' => 2, 'messages_month' => 300]],
        ['pro', 'Pro', 7, 20, ['max_users' => 10, 'max_batches' => 25, 'storage_gb' => 10, 'messages_month' => 2000]],
        ['business', 'Business', 0, 30, ['max_users' => null, 'max_batches' => null, 'storage_gb' => 50, 'messages_month' => 10000]],
    ];
    foreach ($plans as [$code, $name, $trialDays, $sort, $entitlements]) {
        if (!Db::one('SELECT id FROM plans WHERE product_id = ? AND code = ?', [$productId, $code])) {
            Db::insert('plans', [
                'product_id' => $productId, 'code' => $code, 'name' => $name, 'billing_months' => 1,
                'entitlements' => json_encode($entitlements), 'trial_days' => $trialDays, 'grace_days' => 3, 'offline_days' => 14,
                'max_installations' => 1, 'sort' => $sort, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }
};
