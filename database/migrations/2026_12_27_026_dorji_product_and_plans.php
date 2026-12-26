<?php

/**
 * Dorji & Tailors (software for tailor shops, ladies tailors and boutiques in Bangladesh): an online tool on geckox.net with a
 * phone app and a web app, sold as a cloud subscription.
 *
 * Three plans by where it runs: `mobile` (phone app), `web` (cloud) and `both`; `platforms` says it and the tool checks it on
 * every call. The tool reads plan, end date and entitlements through geckox.net and keeps no copy of these numbers, so the
 * values below are the starting limits and are edited in Plans. null = unlimited, a missing key = not allowed.
 *
 * Only `both` has a trial, of 14 days. Inserts only what is missing, so edits made in admin are kept. No prices are stored. Safe to re-run.
 */
declare(strict_types=1);

use GeckoX\Db;
use GeckoX\Util;

return static function (): void {
    $now = Util::now();
    if (!Db::one("SELECT id FROM products WHERE code = 'geckox-dorji'")) {
        Db::insert('products', [
            'code' => 'geckox-dorji', 'key_prefix' => 'GXTL', 'name' => 'Dorji & Tailors',
            'description' => 'Software for tailor shops, ladies tailors and boutiques. Online tool on geckox.net with a phone app and a web app, subscription.',
            'version' => '1.0.0', 'min_version' => '1.0.0', 'status' => 'active', 'kind' => 'installation', 'hosting' => 'cloud',
            'default_max_devices' => 1, 'default_offline_days' => 14,
            'trial_options' => '20160', 'trial_default_minutes' => 20160, 'trial_max_devices' => 1,   // 14 days
            'update_entitlement_months' => 12, 'policy_version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $productId = (int) Db::val("SELECT id FROM products WHERE code = 'geckox-dorji'");

    $limits = static fn (array $platforms, int $users, int $branches, int $storage) => [
        'max_users' => $users, 'max_branches' => $branches, 'storage_gb' => $storage, 'orders_month' => null, 'showroom' => true, 'bulk' => true, 'stock' => true, 'platforms' => $platforms];
    $sort = 0;
    foreach ([
        'mobile' => ['Mobile', $limits(['android', 'ios'], 3, 1, 2)],
        'web' => ['Cloud', $limits(['web'], 5, 2, 5)],
        'both' => ['Mobile + Cloud', $limits(['android', 'ios', 'web'], 15, 5, 15)],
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
