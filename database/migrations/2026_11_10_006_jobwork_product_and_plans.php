<?php
/**
 * GeckoX Jobwork Pro and its default plans. Limits are starting values, to
 * be edited in Admin → Plans; no prices are stored anywhere.
 * Inserts only what is missing, so edits made in admin are kept.
 */
declare(strict_types=1);

use GeckoX\Db;
use GeckoX\Util;

return static function (): void {
    $now = Util::now();

    if (!Db::one("SELECT id FROM products WHERE code = 'geckox-jobwork'")) {
        Db::insert('products', [
            'code' => 'geckox-jobwork', 'key_prefix' => 'JWK', 'name' => 'GeckoX Jobwork Pro',
            'description' => 'Garments subcontractor jobwork management and reconciliation (self-hosted, subscription).',
            'version' => '0.2.0', 'min_version' => '0.2.0', 'status' => 'active', 'kind' => 'installation',
            'default_max_devices' => 1, 'default_offline_days' => 14,
            'trial_options' => '20160', 'trial_default_minutes' => 20160, 'trial_max_devices' => 1,   // 14 days
            'update_entitlement_months' => 12, 'policy_version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $productId = (int) Db::val("SELECT id FROM products WHERE code = 'geckox-jobwork'");

    $plans = [
        ['starter', 'Starter', 1, ['max_active_work_orders' => 25, 'max_users' => 3, 'max_buyers' => 10, 'modules' => ['core'], 'custom_print_templates' => false], 10],
        ['business', 'Business', 1, ['max_active_work_orders' => 150, 'max_users' => 10, 'max_buyers' => 50, 'modules' => ['core', 'reconciliation', 'reports'], 'custom_print_templates' => false], 20],
        ['enterprise', 'Enterprise', 3, ['max_active_work_orders' => null, 'max_users' => 25, 'max_buyers' => null, 'modules' => ['core', 'reconciliation', 'reports', 'job_profit'], 'custom_print_templates' => true], 30],
    ];
    foreach ($plans as [$code, $name, $installs, $ent, $sort]) {
        if (!Db::one('SELECT id FROM plans WHERE product_id = ? AND code = ?', [$productId, $code])) {
            Db::insert('plans', [
                'product_id' => $productId, 'code' => $code, 'name' => $name, 'billing_months' => 12,
                'entitlements' => json_encode($ent), 'trial_days' => 14, 'grace_days' => 7, 'offline_days' => 14,
                'max_installations' => $installs, 'sort' => $sort, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    foreach (['v2_check_hours' => '24', 'v2_rl_per_license_hour' => '60', 'portal_rl_per_hour' => '10'] as $k => $v) {
        if (!Db::one('SELECT name FROM settings WHERE name = ?', [$k])) {
            Util::saveSetting($k, $v);
        }
    }
};
