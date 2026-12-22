<?php

/**
 * GeckoX Site Log: an online tool on geckox.net with phone and desktop apps, sold as a cloud subscription.
 *
 * The tool reads plan, end date and entitlements through geckox.net and keeps no copy of these numbers, so the
 * values below are the starting limits and are edited in Plans. null = unlimited, a missing key = not allowed.
 * Phones and computers are counted separately (max_mobile_devices, max_desktop_devices) with devices.platform,
 * because licenses.max_devices stops at 10.
 *
 * Only the Pro plan has a trial. Inserts only what is missing, so edits made in admin are kept. No prices are stored.
 * Safe to re-run.
 */
declare(strict_types=1);

use GeckoX\Db;
use GeckoX\Util;

return static function (): void {
    try {
        Db::pdo()->exec('ALTER TABLE devices ADD COLUMN platform VARCHAR(16) NULL');
    } catch (\PDOException $e) {
        if (!preg_match('/Duplicate column|duplicate column/i', $e->getMessage())) {
            throw $e;
        }
    }

    $now = Util::now();
    if (!Db::one("SELECT id FROM products WHERE code = 'geckox-sitelog'")) {
        Db::insert('products', [
            'code' => 'geckox-sitelog', 'key_prefix' => 'GXSL', 'name' => 'GeckoX Site Log',
            'description' => 'Daily construction site reports from voice notes and photos. Online tool on geckox.net with phone and desktop apps, subscription.',
            'version' => '1.0.0', 'min_version' => '1.0.0', 'status' => 'active', 'kind' => 'installation', 'hosting' => 'cloud',
            'default_max_devices' => 1, 'default_offline_days' => 14,
            'trial_options' => '10080', 'trial_default_minutes' => 10080, 'trial_max_devices' => 1,   // 7 days
            'update_entitlement_months' => 12, 'policy_version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $productId = (int) Db::val("SELECT id FROM products WHERE code = 'geckox-sitelog'");

    $all = ['web', 'android', 'ios', 'windows', 'macos'];
    $plans = [
        ['starter', 'Starter', 0, 10, [
            'max_users' => 2, 'max_projects' => 1, 'ai_logs_month' => 30, 'voice_minutes_month' => 90, 'max_photos_per_log' => 10, 'storage_gb' => 2,
            'max_mobile_devices' => 2, 'max_desktop_devices' => 0, 'trial_ai_logs' => 0, 'trial_voice_minutes' => 0,
            'hide_geckox_mark' => false, 'summary_reports' => false, 'platforms' => ['web', 'android', 'ios'],
        ]],
        ['pro', 'Pro', 7, 20, [
            'max_users' => 8, 'max_projects' => 5, 'ai_logs_month' => 150, 'voice_minutes_month' => 450, 'max_photos_per_log' => 20, 'storage_gb' => 10,
            'max_mobile_devices' => 8, 'max_desktop_devices' => 3, 'trial_ai_logs' => 15, 'trial_voice_minutes' => 45,
            'hide_geckox_mark' => true, 'summary_reports' => true, 'platforms' => $all,
        ]],
        ['business', 'Business', 0, 30, [
            'max_users' => 25, 'max_projects' => 20, 'ai_logs_month' => 500, 'voice_minutes_month' => 1500, 'max_photos_per_log' => 30, 'storage_gb' => 40,
            'max_mobile_devices' => 25, 'max_desktop_devices' => 10, 'trial_ai_logs' => 0, 'trial_voice_minutes' => 0,
            'hide_geckox_mark' => true, 'summary_reports' => true, 'platforms' => $all,
        ]],
    ];
    foreach ($plans as [$code, $name, $trialDays, $sort, $entitlements]) {
        if (!Db::one('SELECT id FROM plans WHERE product_id = ? AND code = ?', [$productId, $code])) {
            Db::insert('plans', [
                'product_id' => $productId, 'code' => $code, 'name' => $name, 'billing_months' => 1,
                'entitlements' => json_encode($entitlements), 'trial_days' => $trialDays, 'grace_days' => 3, 'offline_days' => 14,
                'max_installations' => 1, 'sort' => $sort, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }
};
