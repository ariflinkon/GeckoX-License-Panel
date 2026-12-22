<?php

/**
 * Tender Match Engine: an online tool on geckox.net, sold as a cloud subscription.
 *
 * The tool reads the customer's plan and end date from geckox.net, so nothing is activated here.
 * The limits live in the tool itself; the entitlements below only describe them in this panel.
 * Inserts only what is missing, so edits made in admin are kept. No prices are stored.
 */
declare(strict_types=1);

use GeckoX\Db;
use GeckoX\Util;

return static function (): void {
    $now = Util::now();

    if (!Db::one("SELECT id FROM products WHERE code = 'geckox-tender'")) {
        Db::insert('products', [
            'code' => 'geckox-tender', 'key_prefix' => 'GXTM', 'name' => 'Tender Match Engine',
            'description' => 'Government tenders matched to a contractor\'s company. Online tool on geckox.net, subscription.',
            'version' => '1.0.0', 'min_version' => '1.0.0', 'status' => 'active', 'kind' => 'installation', 'hosting' => 'cloud',
            'default_max_devices' => 1, 'default_offline_days' => 14,
            'trial_options' => '10080', 'trial_default_minutes' => 10080, 'trial_max_devices' => 1,   // 7 days
            'update_entitlement_months' => 12, 'policy_version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $productId = (int) Db::val("SELECT id FROM products WHERE code = 'geckox-tender'");

    $plans = [
        ['starter', 'Starter', ['max_users' => 1, 'max_tenants' => 1], 10],
        ['pro', 'Pro', ['max_users' => 3, 'max_tenants' => 1], 20],
        ['business', 'Business', ['max_users' => 10, 'max_tenants' => 3], 30],
    ];
    foreach ($plans as [$code, $name, $entitlements, $sort]) {
        if (!Db::one('SELECT id FROM plans WHERE product_id = ? AND code = ?', [$productId, $code])) {
            Db::insert('plans', [
                'product_id' => $productId, 'code' => $code, 'name' => $name, 'billing_months' => 1,
                'entitlements' => json_encode($entitlements), 'trial_days' => 7, 'grace_days' => 3, 'offline_days' => 14,
                'max_installations' => 1, 'sort' => $sort, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }
};
