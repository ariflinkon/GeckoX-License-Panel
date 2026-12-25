<?php

/**
 * Vehicle Owner Manager (software for owners of auto-rickshaws, trucks and rental cars in Bangladesh): an online tool on
 * geckox.net with a phone app and a web app, sold as a cloud subscription.
 *
 * Four plans by the number of vehicles. The tool reads plan, end date and entitlements through geckox.net and keeps no copy
 * of these numbers, so the values below are the starting limits and are edited in Plans.
 * null = unlimited, a missing key = not allowed. A backup of the own data and every report is in every plan.
 *
 * Only `pro` has a trial. `free` is one vehicle for nothing.
 * Inserts only what is missing, so edits made in admin are kept. No prices are stored. Safe to re-run.
 */
declare(strict_types=1);

use GeckoX\Db;
use GeckoX\Util;

return static function (): void {
    $now = Util::now();
    if (!Db::one("SELECT id FROM products WHERE code = 'geckox-gari'")) {
        Db::insert('products', [
            'code' => 'geckox-gari', 'key_prefix' => 'GXGM', 'name' => 'Vehicle Owner Manager',
            'description' => 'Software for owners of auto-rickshaws, trucks and rental cars. Online tool on geckox.net with a phone app and a web app, subscription.',
            'version' => '1.0.0', 'min_version' => '1.0.0', 'status' => 'active', 'kind' => 'installation', 'hosting' => 'cloud',
            'default_max_devices' => 1, 'default_offline_days' => 14,
            'trial_options' => '20160', 'trial_default_minutes' => 20160, 'trial_max_devices' => 1,   // 14 days
            'update_entitlement_months' => 12, 'policy_version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $productId = (int) Db::val("SELECT id FROM products WHERE code = 'geckox-gari'");

    $limits = static fn (?int $vehicles, ?int $users, ?int $branches, bool $driverApp, bool $gps, float|int $storage) => [
        'max_vehicles' => $vehicles, 'max_users' => $users, 'max_branches' => $branches, 'driver_app' => $driverApp, 'gps' => $gps, 'storage_gb' => $storage];
    $sort = 0;
    foreach ([
        'free' => ['Free', $limits(1, 1, 1, false, false, 0.2)],
        'starter' => ['Starter', $limits(5, 3, 1, true, false, 1)],
        'pro' => ['Pro', $limits(20, 10, 3, true, true, 5)],
        'business' => ['Business', $limits(null, null, null, true, true, 20)],
    ] as $code => [$name, $entitlements]) {
        $sort += 10;
        if (Db::one('SELECT id FROM plans WHERE product_id = ? AND code = ?', [$productId, $code])) {
            continue;
        }
        Db::insert('plans', [
            'product_id' => $productId, 'code' => $code, 'name' => $name, 'billing_months' => 1,
            'entitlements' => json_encode($entitlements), 'trial_days' => $code === 'pro' ? 14 : 0, 'grace_days' => 7, 'offline_days' => 14,
            'max_installations' => 1, 'sort' => $sort, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
};
