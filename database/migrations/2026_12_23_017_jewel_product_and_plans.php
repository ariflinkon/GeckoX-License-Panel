<?php

/**
 * GeckoX Jewellery Shop Manager: an online product on geckox.net, sold as a cloud subscription.
 *
 * The product reads plan, end date and entitlements through geckox.net and keeps no copy of these numbers, so the
 * values below are the starting limits and are edited in Plans. null = unlimited, a missing key = not allowed.
 *
 * Only the Pro plan has a trial. Inserts only what is missing, so edits made in admin are kept. No prices are stored.
 * Safe to re-run.
 */
declare(strict_types=1);

use GeckoX\Db;
use GeckoX\Util;

return static function (): void {
    $now = Util::now();
    if (!Db::one("SELECT id FROM products WHERE code = 'geckox-jewel'")) {
        Db::insert('products', [
            'code' => 'geckox-jewel', 'key_prefix' => 'GXJW', 'name' => 'GeckoX Jewellery Shop Manager',
            'description' => 'Rate, stock, memos, old gold and karigars for jewellers. Online product on geckox.net, subscription.',
            'version' => '1.0.0', 'min_version' => '1.0.0', 'status' => 'active', 'kind' => 'installation', 'hosting' => 'cloud',
            'default_max_devices' => 1, 'default_offline_days' => 14,
            'trial_options' => '20160', 'trial_default_minutes' => 20160, 'trial_max_devices' => 1,   // 14 days
            'update_entitlement_months' => 12, 'policy_version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $productId = (int) Db::val("SELECT id FROM products WHERE code = 'geckox-jewel'");

    // null = no limit. Readings are 0 until the owner has a paid key. The last two flags wait for a lawyer's written opinion and stay false.
    $limits = static fn (?int $items, int $staff, int $branches, int $gb, int $messages): array => [
        'max_items' => $items, 'max_staff' => $staff, 'max_branches' => $branches, 'storage_gb' => $gb, 'channel_messages_month' => $messages, 'assist_reads_month' => 0,
    ];
    $flags = static fn (bool $pro, bool $business): array => [
        'own_brand' => $pro, 'karigar' => $pro, 'customer_page' => $pro, 'wholesale' => $business, 'pawn_ledger' => false, 'saving_scheme' => false,
    ];
    $plans = [
        ['starter', 'Starter', 0, 10, $limits(1000, 3, 1, 1, 0) + $flags(false, false)],
        ['pro', 'Pro', 14, 20, $limits(5000, 10, 2, 5, 300) + $flags(true, false)],
        ['business', 'Business', 0, 30, $limits(null, 30, 5, 20, 1000) + $flags(true, true)],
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
