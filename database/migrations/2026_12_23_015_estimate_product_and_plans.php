<?php

/**
 * Construction Estimate Pack: an online tool on geckox.net, sold as a cloud subscription.
 *
 * The tool reads plan, end date and entitlements through geckox.net and keeps no copy of these numbers, so the
 * values below are the starting limits and are edited in Plans. null = unlimited, a missing key = not allowed.
 *
 * Only the Pro plan has a trial. Inserts only what is missing, so edits made in admin are kept. No prices are stored.
 * Safe to re-run.
 */
declare(strict_types=1);

use GeckoX\Db;
use GeckoX\Util;

return static function (): void {
    $now = Util::now();
    if (!Db::one("SELECT id FROM products WHERE code = 'geckox-estimate'")) {
        Db::insert('products', [
            'code' => 'geckox-estimate', 'key_prefix' => 'GXCE', 'name' => 'Construction Estimate Pack',
            'description' => 'Building cost estimates, BOQ and quotations. Online tool on geckox.net, subscription.',
            'version' => '1.0.0', 'min_version' => '1.0.0', 'status' => 'active', 'kind' => 'installation', 'hosting' => 'cloud',
            'default_max_devices' => 1, 'default_offline_days' => 14,
            'trial_options' => '10080', 'trial_default_minutes' => 10080, 'trial_max_devices' => 1,   // 7 days
            'update_entitlement_months' => 12, 'policy_version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $productId = (int) Db::val("SELECT id FROM products WHERE code = 'geckox-estimate'");

    $plans = [
        ['starter', 'Starter', 0, 10, ['max_projects' => 5, 'own_brand' => false, 'client_links' => false]],
        ['pro', 'Pro', 7, 20, ['max_projects' => 30, 'own_brand' => true, 'client_links' => true]],
        ['business', 'Business', 0, 30, ['max_projects' => null, 'own_brand' => true, 'client_links' => true]],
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
