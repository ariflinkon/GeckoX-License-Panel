<?php

/**
 * Pharmacy Counter (software for pharmacies in Bangladesh): an online tool on geckox.net, sold as a cloud subscription.
 *
 * The tool reads plan, end date and entitlements through geckox.net and keeps no copy of these numbers, so the
 * values below are the starting limits and are edited in Plans. null = unlimited, a missing key = not allowed.
 * What the law asks for (no sale after expiry, registers, prescriptions, the inspection file, own data) is in every plan
 * and has no entitlement, so it cannot be switched off here.
 *
 * Only the Pro plan has a trial. Inserts only what is missing, so edits made in admin are kept. No prices are stored.
 * Safe to re-run.
 */
declare(strict_types=1);

use GeckoX\Db;
use GeckoX\Util;

return static function (): void {
    $now = Util::now();
    if (!Db::one("SELECT id FROM products WHERE code = 'geckox-pharmacy'")) {
        Db::insert('products', [
            'code' => 'geckox-pharmacy', 'key_prefix' => 'GXPH', 'name' => 'Pharmacy Counter',
            'description' => 'Software for pharmacies: counter, expiry, buying, registers and accounts. Online tool on geckox.net, subscription.',
            'version' => '1.0.0', 'min_version' => '1.0.0', 'status' => 'active', 'kind' => 'installation', 'hosting' => 'cloud',
            'default_max_devices' => 1, 'default_offline_days' => 14,
            'trial_options' => '10080', 'trial_default_minutes' => 10080, 'trial_max_devices' => 1,   // 7 days
            'update_entitlement_months' => 12, 'policy_version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $productId = (int) Db::val("SELECT id FROM products WHERE code = 'geckox-pharmacy'");

    $plans = [
        ['starter', 'Starter', 0, 10, ['max_branches' => 1, 'max_counters' => 1, 'max_staff' => 3, 'wholesale' => false, 'delivery' => false, 'central_buying' => false]],
        ['pro', 'Pro', 7, 20, ['max_branches' => 1, 'max_counters' => 4, 'max_staff' => 15, 'wholesale' => true, 'delivery' => true, 'central_buying' => false]],
        ['chain', 'Chain', 0, 30, ['max_branches' => null, 'max_counters' => null, 'max_staff' => null, 'wholesale' => true, 'delivery' => true, 'central_buying' => true]],
    ];
    foreach ($plans as [$code, $name, $trialDays, $sort, $entitlements]) {
        if (!Db::one('SELECT id FROM plans WHERE product_id = ? AND code = ?', [$productId, $code])) {
            Db::insert('plans', [
                'product_id' => $productId, 'code' => $code, 'name' => $name, 'billing_months' => 1,
                'entitlements' => json_encode($entitlements), 'trial_days' => $trialDays, 'grace_days' => 7, 'offline_days' => 14,
                'max_installations' => 1, 'sort' => $sort, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }
};
