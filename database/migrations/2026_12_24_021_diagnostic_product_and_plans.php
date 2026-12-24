<?php

/**
 * Diagnostic & Clinic (software for diagnostic centres, laboratories, doctors' chambers and small clinics in Bangladesh):
 * an online tool on geckox.net, sold as a cloud subscription.
 *
 * Three packages (chamber, diagnostic, both) in three sizes by bills a month. The tool reads plan, end date and entitlements
 * through geckox.net and keeps no copy of these numbers, so the values below are the starting limits and are edited in Plans.
 * null = unlimited, a missing key = not allowed. Going over the size never stops a counter; the owner is told.
 * What keeps patients safe (signatures, dangerous results, sample identity, corrections, own data) is in every plan and has
 * no entitlement, so it cannot be switched off here.
 *
 * Only the middle size of the full package has a trial. Inserts only what is missing, so edits made in admin are kept.
 * No prices are stored. Safe to re-run.
 */
declare(strict_types=1);

use GeckoX\Db;
use GeckoX\Util;

return static function (): void {
    $now = Util::now();
    if (!Db::one("SELECT id FROM products WHERE code = 'geckox-diag'")) {
        Db::insert('products', [
            'code' => 'geckox-diag', 'key_prefix' => 'GXDC', 'name' => 'Diagnostic & Clinic',
            'description' => 'Software for diagnostic centres, laboratories, chambers and small clinics. Online tool on geckox.net, subscription.',
            'version' => '1.0.0', 'min_version' => '1.0.0', 'status' => 'active', 'kind' => 'installation', 'hosting' => 'cloud',
            'default_max_devices' => 1, 'default_offline_days' => 14,
            'trial_options' => '20160', 'trial_default_minutes' => 20160, 'trial_max_devices' => 1,   // 14 days
            'update_entitlement_months' => 12, 'policy_version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $productId = (int) Db::val("SELECT id FROM products WHERE code = 'geckox-diag'");

    $parts = [
        'chamber' => ['Chamber', ['chamber' => true, 'lab' => false, 'clinic' => false]],
        'diagnostic' => ['Diagnostic', ['chamber' => true, 'lab' => true, 'clinic' => false]],
        'both' => ['Diagnostic + Clinic', ['chamber' => true, 'lab' => true, 'clinic' => true]],
    ];
    $sort = 0;
    foreach ($parts as $part => [$name, $open]) {
        foreach ([1000 => 'S', 5000 => 'M', 20000 => 'L'] as $bills => $size) {
            $sort += 10;
            $code = $part . '-' . strtolower($size);
            if (Db::one('SELECT id FROM plans WHERE product_id = ? AND code = ?', [$productId, $code])) {
                continue;
            }
            Db::insert('plans', [
                'product_id' => $productId, 'code' => $code, 'name' => "$name $size", 'billing_months' => 1,
                'entitlements' => json_encode($open + ['bills_month' => $bills, 'max_branches' => 1, 'machines' => $code === 'both-m', 'auto_messages' => $code === 'both-m', 'reading_ai' => false]),
                'trial_days' => $code === 'both-m' ? 14 : 0, 'grace_days' => 7, 'offline_days' => 14,
                'max_installations' => 1, 'sort' => $sort, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }
};
