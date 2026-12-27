<?php

/**
 * ChamberDesk (serial, prescription and billing software for doctors' chambers): an online tool on geckox.net with a phone app and a web app,
 * sold as a cloud subscription.
 *
 * Three plans by where it runs: `mobile`, `web` and `both`; `platforms` says it and the tool checks it. The limits are the starting values and
 * are edited in Plans. null = unlimited. Only `both` has a trial, of 14 days. Inserts only what is missing. No prices are stored. Safe to re-run.
 */
declare(strict_types=1);

use GeckoX\Db;
use GeckoX\Util;

return static function (): void {
    $now = Util::now();
    if (!Db::one("SELECT id FROM products WHERE code = 'geckox-chamber'")) {
        Db::insert('products', [
            'code' => 'geckox-chamber', 'key_prefix' => 'GXCH', 'name' => 'ChamberDesk',
            'description' => 'Serial, prescription and billing software for doctors\' chambers. Online tool on geckox.net with a phone app and a web app, subscription.',
            'version' => '1.0.0', 'min_version' => '1.0.0', 'status' => 'active', 'kind' => 'installation', 'hosting' => 'cloud',
            'default_max_devices' => 1, 'default_offline_days' => 14,
            'trial_options' => '20160', 'trial_default_minutes' => 20160, 'trial_max_devices' => 1,   // 14 days
            'update_entitlement_months' => 12, 'policy_version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $productId = (int) Db::val("SELECT id FROM products WHERE code = 'geckox-chamber'");

    $limits = static fn (array $platforms, int $doctors, int $chambers, int $staff) => [
        'platforms' => $platforms, 'max_doctors' => $doctors, 'max_chambers' => $chambers, 'max_staff' => $staff];
    $sort = 0;
    foreach ([
        'mobile' => ['Mobile', $limits(['android'], 1, 2, 3)],
        'web' => ['Cloud', $limits(['web'], 3, 3, 8)],
        'both' => ['Mobile + Cloud', $limits(['android', 'web'], 10, 6, 25)],
    ] as $code => [$name, $entitlements]) {
        $sort += 10;
        if (Db::one('SELECT id FROM plans WHERE product_id = ? AND code = ?', [$productId, $code])) {
            continue;
        }
        Db::insert('plans', [
            'product_id' => $productId, 'code' => $code, 'name' => $name, 'billing_months' => 1,
            'entitlements' => json_encode($entitlements), 'trial_days' => $code === 'both' ? 14 : 0, 'grace_days' => 7, 'offline_days' => 14,
            'max_installations' => 1, 'sort' => $sort, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
};
