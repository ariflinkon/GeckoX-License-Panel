<?php

/**
 * School, Madrasa & Coaching (software for kindergartens, schools, madrasas and coaching centres in Bangladesh): an online tool on geckox.net
 * with a phone app and a web app, sold as a cloud subscription.
 *
 * Each of the four kinds has plans of its own, so their prices can differ: phone app, web, both; and three sizes by the number of students.
 * `platforms` says where a plan runs; the tool checks it on every call. The tool reads plan, end date and entitlements through geckox.net and
 * keeps no copy of these numbers, so the values below are the starting limits and are edited in Plans. null = unlimited, a missing key = not
 * allowed. No feature is held back: every plan has all of them.
 *
 * Only the middle size of `both` has a trial.
 * Inserts only what is missing, so edits made in admin are kept. No prices are stored. Safe to re-run.
 */
declare(strict_types=1);

use GeckoX\Db;
use GeckoX\Util;

return static function (): void {
    $now = Util::now();
    if (!Db::one("SELECT id FROM products WHERE code = 'geckox-academy'")) {
        Db::insert('products', [
            'code' => 'geckox-academy', 'key_prefix' => 'GXAC', 'name' => 'School, Madrasa & Coaching',
            'description' => 'Software for kindergartens, schools, madrasas and coaching centres. Online tool on geckox.net with a phone app and a web app, subscription.',
            'version' => '1.0.0', 'min_version' => '1.0.0', 'status' => 'active', 'kind' => 'installation', 'hosting' => 'cloud',
            'default_max_devices' => 1, 'default_offline_days' => 14,
            'trial_options' => '20160', 'trial_default_minutes' => 20160, 'trial_max_devices' => 1,   // 14 days
            'update_entitlement_months' => 12, 'policy_version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $productId = (int) Db::val("SELECT id FROM products WHERE code = 'geckox-academy'");

    $kinds = ['kg' => 'Kindergarten', 'school' => 'School', 'madrasa' => 'Madrasa', 'coaching' => 'Coaching'];
    $where = ['mobile' => ['Mobile', ['android', 'ios']], 'web' => ['Cloud', ['web']], 'both' => ['Mobile + Cloud', ['web', 'android', 'ios']]];
    // students, branches, staff, phones and computers, storage (GB)
    $sizes = ['s' => [200, 1, 15, 15, 3], 'm' => [600, 2, 50, 50, 10], 'l' => [2000, 5, 150, 150, 30]];
    $sort = 0;
    foreach ($kinds as $kind => $kindName) {
        foreach ($where as $place => [$placeName, $platforms]) {
            foreach ($sizes as $size => [$students, $branches, $users, $devices, $storage]) {
                $sort += 10;
                $code = "$kind-$place-$size";
                if (Db::one('SELECT id FROM plans WHERE product_id = ? AND code = ?', [$productId, $code])) {
                    continue;
                }
                Db::insert('plans', [
                    'product_id' => $productId, 'code' => $code, 'name' => "$kindName: $placeName, $students students", 'billing_months' => 1,
                    'entitlements' => json_encode(['platforms' => $platforms, 'max_students' => $students, 'max_branches' => $branches, 'max_users' => $users, 'max_devices' => $devices, 'storage_gb' => $storage]),
                    'trial_days' => $place === 'both' && $size === 'm' ? 14 : 0, 'grace_days' => 7, 'offline_days' => 14,
                    'max_installations' => 1, 'sort' => $sort, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }
};
