<?php

/**
 * GeckoX Landlord & Rent Manager: an online product on geckox.net, sold as a cloud subscription.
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
    if (!Db::one("SELECT id FROM products WHERE code = 'geckox-rent'")) {
        Db::insert('products', [
            'code' => 'geckox-rent', 'key_prefix' => 'GXLR', 'name' => 'GeckoX Landlord & Rent Manager',
            'description' => 'Rent, bills, caretaker cash and tax file for landlords. Online product on geckox.net, subscription.',
            'version' => '1.0.0', 'min_version' => '1.0.0', 'status' => 'active', 'kind' => 'installation', 'hosting' => 'cloud',
            'default_max_devices' => 1, 'default_offline_days' => 14,
            'trial_options' => '20160', 'trial_default_minutes' => 20160, 'trial_max_devices' => 1,   // 14 days
            'update_entitlement_months' => 12, 'policy_version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $productId = (int) Db::val("SELECT id FROM products WHERE code = 'geckox-rent'");

    // Units, staff, storage, messages through GeckoX and the reading assistant (off until the owner gives it a number).
    $limits = static fn (int $units, int $staff, int $gb, int $messages): array => [
        'max_units' => $units, 'max_staff' => $staff, 'storage_gb' => $gb, 'channel_messages_month' => $messages, 'assist_reads_month' => 0,
    ];
    $flags = static fn (bool $pro, bool $business): array => [
        'own_brand' => $pro, 'tax_file' => $pro, 'co_owners' => $pro, 'building_fund' => $pro, 'service_business' => $business,
    ];
    $plans = [
        ['starter', 'Starter', 0, 10, $limits(10, 1, 1, 0) + $flags(false, false)],
        ['pro', 'Pro', 14, 20, $limits(30, 5, 5, 150) + $flags(true, false)],
        ['business', 'Business', 0, 30, $limits(100, 20, 20, 600) + $flags(true, true)],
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
