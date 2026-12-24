<?php

/**
 * Grocery & General Store POS (মুদি ও জেনারেল স্টোর POS): an online tool on geckox.net, sold as a cloud subscription.
 * Not the same as Grocery & Super Shop Pro (geckox-grocery), which stays as it is.
 *
 * The plan's code and end date are read through geckox.net. What each package allows (staff, products, branches, features,
 * message quotas) is edited in the package editor of the POS itself, so there are no entitlements here that could say
 * something else.
 *
 * Only the General store plan has a trial. Inserts only what is missing, so edits made in admin are kept. No prices are stored.
 * Safe to re-run.
 */
declare(strict_types=1);

use GeckoX\Db;
use GeckoX\Util;

return static function (): void {
    $now = Util::now();
    if (!Db::one("SELECT id FROM products WHERE code = 'geckox-mudi'")) {
        Db::insert('products', [
            'code' => 'geckox-mudi', 'key_prefix' => 'GXMD', 'name' => 'Grocery & General Store POS',
            'description' => 'POS for grocery shops, general stores and mini super shops, with a phone app. Online tool on geckox.net, subscription.',
            'version' => '1.0.0', 'min_version' => '1.0.0', 'status' => 'active', 'kind' => 'installation', 'hosting' => 'cloud',
            'default_max_devices' => 1, 'default_offline_days' => 14,
            'trial_options' => '20160', 'trial_default_minutes' => 20160, 'trial_max_devices' => 1,   // 14 days
            'update_entitlement_months' => 12, 'policy_version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $productId = (int) Db::val("SELECT id FROM products WHERE code = 'geckox-mudi'");

    foreach ([['starter', 'Small shop', 0, 10], ['business', 'General store', 14, 20], ['enterprise', 'Mini super shop', 0, 30]] as [$code, $name, $trialDays, $sort]) {
        if (!Db::one('SELECT id FROM plans WHERE product_id = ? AND code = ?', [$productId, $code])) {
            Db::insert('plans', [
                'product_id' => $productId, 'code' => $code, 'name' => $name, 'billing_months' => 1,
                'entitlements' => '{}', 'trial_days' => $trialDays, 'grace_days' => 7, 'offline_days' => 14,
                'max_installations' => 1, 'sort' => $sort, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }
};
