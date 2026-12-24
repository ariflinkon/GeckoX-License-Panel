<?php

/**
 * Farm (software for poultry and dairy farms in Bangladesh): an online tool on geckox.net with a phone app and a web app,
 * sold as a cloud subscription.
 *
 * Three packages (phone app, web, both) in three sizes, and one for dealers and companies that look after many farms.
 * `platforms` says where a package runs; the tool checks it on every call. The tool reads plan, end date and entitlements
 * through geckox.net and keeps no copy of these numbers, so the values below are the starting limits and are edited in Plans.
 * null = unlimited, a missing key = not allowed. Going over the size stops only a new batch or a bought animal, never the daily work.
 * What keeps animals and people safe (medicine lock, vaccines, signals, antibiotic book, own data) is in every plan and has
 * no entitlement, so it cannot be switched off here.
 *
 * Only `both-m` has a trial. `free` is a very small free step; it is off until the owner decides, and is switched on in Plans.
 * Inserts only what is missing, so edits made in admin are kept. No prices are stored. Safe to re-run.
 */
declare(strict_types=1);

use GeckoX\Db;
use GeckoX\Util;

return static function (): void {
    $now = Util::now();
    if (!Db::one("SELECT id FROM products WHERE code = 'geckox-farm'")) {
        Db::insert('products', [
            'code' => 'geckox-farm', 'key_prefix' => 'GXFM', 'name' => 'Farm',
            'description' => 'Software for poultry and dairy farms. Online tool on geckox.net with a phone app and a web app, subscription.',
            'version' => '1.0.0', 'min_version' => '1.0.0', 'status' => 'active', 'kind' => 'installation', 'hosting' => 'cloud',
            'default_max_devices' => 1, 'default_offline_days' => 14,
            'trial_options' => '20160', 'trial_default_minutes' => 20160, 'trial_max_devices' => 1,   // 14 days
            'update_entitlement_months' => 12, 'policy_version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $productId = (int) Db::val("SELECT id FROM products WHERE code = 'geckox-farm'");

    $phone = ['android', 'ios'];
    $both = ['web', 'android', 'ios'];
    $limits = static fn (?int $birds, ?int $cattle) => ['max_birds' => $birds, 'max_cattle' => $cattle, 'max_contract_farms' => 0, 'dealer_panel' => false];
    $plans = [];
    foreach (['mobile' => ['Mobile', $phone], 'web' => ['Cloud', ['web']], 'both' => ['Mobile + Cloud', $both]] as $part => [$name, $platforms]) {
        foreach (['s' => ['small', 2000, 10], 'm' => ['medium', 10000, 50], 'l' => ['large', 30000, 200]] as $size => [$word, $birds, $cattle]) {
            $plans["$part-$size"] = ["$name, $word", $limits($birds, $cattle) + ['platforms' => $platforms]];
        }
    }
    $plans['dealer'] = ['Dealer and company', ['max_contract_farms' => 100, 'dealer_panel' => true] + $limits(null, null) + ['platforms' => $both]];
    $plans['free'] = ['Free, very small', ['max_batches' => 1] + $limits(null, 3) + ['platforms' => $both]];
    // Phones that may hold the farm at the same time, the owner's and those of the workers. A missing number would mean none.
    $phones = ['s' => 3, 'm' => 8, 'l' => 20];
    foreach ($plans as $code => $plan) {
        $plans[$code][1]['max_mobile_devices'] = str_starts_with($code, 'web-') ? 0 : (match (true) { $code === 'dealer' => null, $code === 'free' => 2, default => $phones[substr($code, -1)] });
    }

    $sort = 0;
    foreach ($plans as $code => [$name, $entitlements]) {
        $sort += 10;
        if (Db::one('SELECT id FROM plans WHERE product_id = ? AND code = ?', [$productId, $code])) {
            continue;
        }
        Db::insert('plans', [
            'product_id' => $productId, 'code' => $code, 'name' => $name, 'billing_months' => 1,
            'entitlements' => json_encode($entitlements), 'trial_days' => $code === 'both-m' ? 14 : 0, 'grace_days' => 7, 'offline_days' => 14,
            'max_installations' => 1, 'sort' => $sort, 'status' => $code === 'free' ? 'retired' : 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
};
