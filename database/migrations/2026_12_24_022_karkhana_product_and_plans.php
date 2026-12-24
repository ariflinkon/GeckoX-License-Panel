<?php

/**
 * Factory production and wages (উৎপাদন ও মজুরি): an online tool with its own app, sold on geckox.net as a subscription.
 *
 * A plan is where the factory works (mobile, cloud or both) and up to how many active workers; the code says both,
 * e.g. both-50. Prices are not here: the tool's own admin has the price table and geckox.net copies it. A new step of
 * workers in that table needs its three plans here first, or geckox.net can not deliver it.
 *
 * Only both-25 has a trial. Inserts only what is missing, so edits made in admin are kept. Safe to re-run.
 */
declare(strict_types=1);

use GeckoX\Db;
use GeckoX\Util;

return static function (): void {
    $now = Util::now();
    if (!Db::one("SELECT id FROM products WHERE code = 'geckox-karkhana'")) {
        Db::insert('products', [
            'code' => 'geckox-karkhana', 'key_prefix' => 'GXKM', 'name' => 'Factory Production & Wages',
            'description' => 'Attendance, piece work, advances and wages for small factories. Online tool with a mobile app, subscription.',
            'version' => '1.0.0', 'min_version' => '1.0.0', 'status' => 'active', 'kind' => 'installation', 'hosting' => 'cloud',
            'default_max_devices' => 1, 'default_offline_days' => 14,
            'trial_options' => '10080', 'trial_default_minutes' => 10080, 'trial_max_devices' => 1,   // 7 days
            'update_entitlement_months' => 12, 'policy_version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $productId = (int) Db::val("SELECT id FROM products WHERE code = 'geckox-karkhana'");

    $sort = 0;
    foreach (['mobile' => 'Mobile', 'cloud' => 'Cloud', 'both' => 'Mobile + Cloud'] as $package => $name) {
        foreach ([15, 25, 50, 100, 150] as $workers) {
            $sort += 10;
            $code = "$package-$workers";
            if (!Db::one('SELECT id FROM plans WHERE product_id = ? AND code = ?', [$productId, $code])) {
                Db::insert('plans', [
                    'product_id' => $productId, 'code' => $code, 'name' => "$name, up to $workers workers", 'billing_months' => 1,
                    'entitlements' => json_encode(['max_workers' => $workers]), 'trial_days' => $code === 'both-25' ? 7 : 0, 'grace_days' => 7, 'offline_days' => 14,
                    'max_installations' => 1, 'sort' => $sort, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }
};
