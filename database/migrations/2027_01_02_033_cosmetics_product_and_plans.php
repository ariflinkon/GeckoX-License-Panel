<?php

/**
 * SajGhor (software for cosmetics and fancy shops, wholesalers, Facebook sellers and importers in Bangladesh): an online tool on geckox.net
 * with a phone app and a web app, sold as a cloud subscription.
 *
 * Three plans: phone app, web, both. `platforms` says where a plan runs; the tool checks it on every call. The tool reads plan, end
 * date and entitlements through geckox.net and keeps no copy of these numbers, so the values below are the starting limits and are
 * edited in Plans. null = unlimited, a missing key = not allowed. No feature is held back: every plan has all of them.
 *
 * Only `both` has a trial.
 * Inserts only what is missing, so edits made in admin are kept. No prices are stored. Safe to re-run.
 */
declare(strict_types=1);

use GeckoX\Db;
use GeckoX\Util;

return static function (): void {
    $now = Util::now();
    if (!Db::one("SELECT id FROM products WHERE code = 'geckox-cosmetics'")) {
        Db::insert('products', [
            'code' => 'geckox-cosmetics', 'key_prefix' => 'GXCS', 'name' => 'SajGhor',
            'description' => 'Software for cosmetics and fancy shops, wholesalers, Facebook sellers and importers. Online tool on geckox.net with a phone app and a web app, subscription.',
            'version' => '1.0.0', 'min_version' => '1.0.0', 'status' => 'active', 'kind' => 'installation', 'hosting' => 'cloud',
            'default_max_devices' => 1, 'default_offline_days' => 14,
            'trial_options' => '20160', 'trial_default_minutes' => 20160, 'trial_max_devices' => 1,   // 14 days
            'update_entitlement_months' => 12, 'policy_version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $productId = (int) Db::val("SELECT id FROM products WHERE code = 'geckox-cosmetics'");

    $limits = static fn (array $platforms, int $branches, int $users, int $devices, int $storage, int $products) => [
        'platforms' => $platforms, 'max_branches' => $branches, 'max_users' => $users, 'max_devices' => $devices, 'storage_gb' => $storage, 'max_products' => $products];
    $sort = 0;
    foreach ([
        'mobile' => ['Mobile', $limits(['android', 'ios'], 1, 3, 3, 2, 3000)],
        'web' => ['Cloud', $limits(['web'], 1, 5, 5, 5, 5000)],
        'both' => ['Mobile + Cloud', $limits(['web', 'android', 'ios'], 3, 15, 15, 10, 20000)],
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
