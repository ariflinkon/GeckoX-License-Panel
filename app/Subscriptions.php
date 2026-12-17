<?php
/**
 * Subscription licenses for server-installed products (API v2).
 *
 * A subscription license is a normal `licenses` row with type
 * 'subscription' and a plan. Its paid time is an append-only timeline in
 * `subscriptions`: each payment adds a period; a refund marks one refunded.
 * The current period is the active row with the latest end.
 *
 * Every admin change needs a reason and is written to `events`.
 */
declare(strict_types=1);

namespace GeckoX;

final class Subscriptions
{
    public static function plan(int $planId): array
    {
        return Db::one('SELECT * FROM plans WHERE id = ?', [$planId]) ?? throw new ApiError('NOT_FOUND', 'Plan not found', 404);
    }

    /** Plans of a product, cheapest first. */
    public static function plans(int $productId, bool $activeOnly = true): array
    {
        return Db::all('SELECT * FROM plans WHERE product_id = ?' . ($activeOnly ? " AND status = 'active'" : '') . ' ORDER BY sort, id', [$productId]);
    }

    /** The plan whose features a trial unlocks: the licence's plan, else the product's top plan. */
    public static function planForLicense(array $lic): ?array
    {
        if (!empty($lic['plan_id'])) {
            return Db::one('SELECT * FROM plans WHERE id = ?', [(int) $lic['plan_id']]);
        }
        $plans = self::plans((int) $lic['product_id']);

        return $plans ? end($plans) : null;
    }

    public static function current(int $licenseId): ?array
    {
        return Db::one("SELECT * FROM subscriptions WHERE license_id = ? AND status = 'active' ORDER BY period_end DESC, id DESC LIMIT 1", [$licenseId]);
    }

    public static function timeline(int $licenseId): array
    {
        return Db::all('SELECT s.*, p.code AS plan_code, p.name AS plan_name FROM subscriptions s JOIN plans p ON p.id = s.plan_id WHERE s.license_id = ? ORDER BY s.id DESC', [$licenseId]);
    }

    /**
     * New subscription license. Returns [licenseRow, plaintextKey]; the key is shown once.
     * No period yet: the first payment (recordPayment) starts it.
     */
    public static function createLicense(int $customerId, int $planId, int $adminId, ?string $notes = null): array
    {
        $plan = self::plan($planId);
        $product = Db::one('SELECT * FROM products WHERE id = ?', [(int) $plan['product_id']]);
        if (!$product || ($product['kind'] ?? 'device') !== 'installation') {
            throw new ApiError('VALIDATION', 'Subscriptions are only for server-installed products.');
        }
        Db::one('SELECT id FROM customers WHERE id = ?', [$customerId]) ?? throw new ApiError('NOT_FOUND', 'Customer not found', 404);

        $now = Util::now();
        $row = [
            'customer_id' => $customerId, 'product_id' => (int) $product['id'], 'type' => 'subscription', 'status' => 'active',
            'max_devices' => max(1, min(10, (int) $plan['max_installations'])), 'offline_days' => (int) $plan['offline_days'],
            'policy_version' => (int) $product['policy_version'], 'update_until' => 0, 'plan_id' => (int) $plan['id'],
            'purchase_date' => $now, 'notes' => $notes, 'created_by' => $adminId, 'created_at' => $now, 'updated_at' => $now,
        ];

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $key = Crypto::newLicenseKey((string) $product['key_prefix']);
            $row['public_id'] = 'LIC-' . Crypto::randomCode(10);
            $row['key_hash'] = Crypto::keyHash((string) Crypto::normaliseKey($key, (string) $product['key_prefix']));
            $row['key_hint'] = substr($key, -4);
            try {
                $id = Db::insert('licenses', $row);
                Util::event('admin', (string) $adminId, $id, $customerId, 'subscription.created', ['plan' => $plan['code']]);

                return [Db::one('SELECT * FROM licenses WHERE id = ?', [$id]), $key];
            } catch (\PDOException $e) {
                if ($e->getCode() !== '23000') {
                    throw $e;                                  // anything but a duplicate key is a real error
                }
                // public_id or key collision (practically impossible): retry
            }
        }
        throw new \RuntimeException('Could not generate a unique license key.');
    }

    /**
     * Add a paid period. It starts when the current one ends (or now, if
     * none is running) and lasts the plan's billing months, unless
     * $until is given (manual extension to a date).
     */
    public static function recordPayment(int $licenseId, int $adminId, string $source, string $ref, string $reason, ?int $months = null, ?int $until = null): array
    {
        if (!in_array($source, ['admin', 'piprapay', 'conversion', 'geckox'], true)) {
            throw new ApiError('VALIDATION', 'Unknown payment source.');
        }
        if ($source === 'admin' && mb_strlen(trim($reason)) < 3) {
            throw new ApiError('VALIDATION', 'Enter a reason (it is recorded in the license history).');
        }

        return Db::tx(function () use ($licenseId, $adminId, $source, $ref, $reason, $months, $until) {
            $lic = Db::lockRow('licenses', $licenseId) ?? throw new ApiError('NOT_FOUND', 'License not found', 404);
            if ($lic['type'] !== 'subscription') {
                throw new ApiError('VALIDATION', 'Only subscription licenses have paid periods. Convert the trial first.');
            }
            $plan = self::plan((int) $lic['plan_id']);
            $now = Util::now();
            $cur = self::current($licenseId);
            $start = $cur && (int) $cur['period_end'] > $now ? (int) $cur['period_end'] : $now;

            if ($until !== null) {
                if ($until <= $start) {
                    throw new ApiError('VALIDATION', 'The new end date must be after ' . Util::dt($start, false) . '.');
                }
                $end = $until;
            } else {
                $m = $months ?? (int) $plan['billing_months'];
                if ($m < 1 || $m > 60) {
                    throw new ApiError('VALIDATION', 'Months must be between 1 and 60.');
                }
                $end = self::addMonths($start, $m);
            }
            $grace = $end + (int) $plan['grace_days'] * 86400;

            $id = Db::insert('subscriptions', [
                'license_id' => $licenseId, 'plan_id' => (int) $plan['id'], 'period_start' => $start, 'period_end' => $end, 'grace_until' => $grace,
                'status' => 'active', 'source' => $source, 'source_ref' => mb_substr(trim($ref), 0, 120) ?: null,
                'reason' => mb_substr(trim($reason), 0, 500) ?: null, 'created_by' => $adminId ?: null, 'created_at' => $now,
            ]);
            Util::event($source === 'admin' ? 'admin' : 'system', (string) $adminId, $licenseId, (int) $lic['customer_id'], 'subscription.period_added', [
                'subscription' => $id, 'plan' => $plan['code'], 'from' => $start, 'to' => $end, 'grace_until' => $grace,
                'source' => $source, 'ref' => $ref, 'reason' => $reason, 'previous_end' => $cur['period_end'] ?? null,
            ]);

            return Db::one('SELECT * FROM subscriptions WHERE id = ?', [$id]);
        });
    }

    /** Refund one period. If no paid time is left, the license is revoked. */
    public static function refund(int $subscriptionId, int $adminId, string $reason): void
    {
        if (mb_strlen(trim($reason)) < 3) {
            throw new ApiError('VALIDATION', 'Enter a reason (it is recorded in the license history).');
        }
        Db::tx(function () use ($subscriptionId, $adminId, $reason) {
            $s = Db::lockRow('subscriptions', $subscriptionId) ?? throw new ApiError('NOT_FOUND', 'Period not found', 404);
            if ($s['status'] !== 'active') {
                throw new ApiError('VALIDATION', 'This period is already refunded.');
            }
            $lic = Db::lockRow('licenses', (int) $s['license_id']);
            Db::update('subscriptions', ['status' => 'refunded'], 'id = ?', [$subscriptionId]);
            Util::event('admin', (string) $adminId, (int) $lic['id'], (int) $lic['customer_id'], 'subscription.refunded', [
                'subscription' => $subscriptionId, 'period_start' => (int) $s['period_start'], 'period_end' => (int) $s['period_end'], 'reason' => $reason,
            ]);

            $left = self::current((int) $lic['id']);
            if ((!$left || (int) $left['period_end'] <= Util::now()) && $lic['status'] !== 'revoked') {
                Db::update('licenses', ['status' => 'revoked', 'updated_at' => Util::now()], 'id = ?', [(int) $lic['id']]);
                Util::event('admin', (string) $adminId, (int) $lic['id'], (int) $lic['customer_id'], 'license.status',
                    ['from' => $lic['status'], 'to' => 'revoked', 'reason' => 'Refund: ' . $reason]);
            }
        });
    }

    /** Move a license to another plan of the same product. Takes effect at the next refresh. */
    public static function changePlan(int $licenseId, int $planId, int $adminId, string $reason): void
    {
        if (mb_strlen(trim($reason)) < 3) {
            throw new ApiError('VALIDATION', 'Enter a reason (it is recorded in the license history).');
        }
        Db::tx(function () use ($licenseId, $planId, $adminId, $reason) {
            $lic = Db::lockRow('licenses', $licenseId) ?? throw new ApiError('NOT_FOUND', 'License not found', 404);
            $plan = self::plan($planId);
            if ((int) $plan['product_id'] !== (int) $lic['product_id']) {
                throw new ApiError('VALIDATION', 'That plan belongs to another product.');
            }
            $old = $lic['plan_id'] ? Db::val('SELECT code FROM plans WHERE id = ?', [(int) $lic['plan_id']]) : null;
            Db::update('licenses', ['plan_id' => $planId, 'max_devices' => max(1, min(10, (int) $plan['max_installations'])),
                'offline_days' => (int) $plan['offline_days'], 'updated_at' => Util::now()], 'id = ?', [$licenseId]);
            Util::event('admin', (string) $adminId, $licenseId, (int) $lic['customer_id'], 'subscription.plan_changed', ['from' => $old, 'to' => $plan['code'], 'reason' => $reason]);
        });
    }

    /**
     * Trial → subscription. Idempotent like the v1 conversion: converting the
     * same trial twice returns the existing subscription. Installations move
     * to the new license, and the first period is recorded.
     * Returns [license, plaintextKeyOrNullIfAlreadyConverted].
     */
    public static function convertTrial(int $trialId, int $planId, int $adminId, string $purchaseRef, ?int $months = null, string $actor = 'admin'): array
    {
        $existing = Db::one('SELECT * FROM licenses WHERE converted_from_id = ?', [$trialId]);
        if ($existing) {
            return [$existing, null];
        }
        $trial = Db::one('SELECT * FROM licenses WHERE id = ?', [$trialId]) ?? throw new ApiError('NOT_FOUND', 'Trial not found', 404);
        if ($trial['type'] !== 'trial') {
            throw new ApiError('VALIDATION', 'Only trial licenses can be converted.');
        }
        if (trim($purchaseRef) === '') {
            throw new ApiError('VALIDATION', 'Enter the purchase reference (order / payment ID).');
        }

        [$lic, $key] = self::createLicense((int) $trial['customer_id'], $planId, $adminId, 'Converted from trial ' . $trial['public_id'] . '. Purchase: ' . $purchaseRef);
        Db::tx(function () use ($trial, $lic, $adminId, $purchaseRef, $actor) {
            Db::update('licenses', ['converted_from_id' => (int) $trial['id'], 'updated_at' => Util::now()], 'id = ?', [(int) $lic['id']]);
            Db::update('licenses', ['status' => 'converted', 'converted_to_id' => (int) $lic['id'], 'updated_at' => Util::now()], 'id = ?', [(int) $trial['id']]);
            $moved = Db::update('devices', ['license_id' => (int) $lic['id']], 'license_id = ? AND status = ?', [(int) $trial['id'], 'active']);
            if ($moved > 0) {
                Db::update('licenses', ['activated_at' => Util::now()], 'id = ?', [(int) $lic['id']]);
            }
            Util::customerUpdatePurchase((int) $trial['customer_id'], $purchaseRef);
            Util::event($actor, $actor === 'admin' ? (string) $adminId : $actor, (int) $trial['id'], (int) $trial['customer_id'], 'trial.converted', [
                'subscription_license' => $lic['public_id'], 'paid_license' => $lic['public_id'], 'installations_moved' => $moved, 'purchase_ref' => $purchaseRef,
            ]);
        });
        self::recordPayment((int) $lic['id'], $adminId, 'conversion', $purchaseRef, 'First period after trial ' . $trial['public_id'], $months);

        return [Db::one('SELECT * FROM licenses WHERE id = ?', [(int) $lic['id']]), $key];
    }

    /**
     * Distinct domains a license was seen on in the last 30 days. More than
     * it may run on raises the abuse flag (nothing is blocked).
     */
    public static function checkAbuse(array $lic): void
    {
        $since = Util::now() - 30 * 86400;
        $domains = [];
        foreach (Db::all("SELECT detail FROM events WHERE license_id = ? AND at >= ? AND action IN ('installation.activated', 'installation.domain_changed', 'installation.refreshed_on')",
            [(int) $lic['id'], $since]) as $e) {
            $d = json_decode((string) $e['detail'], true)['domain'] ?? null;
            if (is_string($d) && $d !== '') {
                $domains[$d] = true;
            }
        }
        if (count($domains) > (int) $lic['max_devices'] && (int) $lic['flagged_at'] === 0) {
            $reason = 'Seen on ' . count($domains) . ' domains in 30 days (allowed ' . (int) $lic['max_devices'] . '): ' . implode(', ', array_slice(array_keys($domains), 0, 5));
            Db::update('licenses', ['flagged_at' => Util::now(), 'flag_reason' => mb_substr($reason, 0, 190)], 'id = ?', [(int) $lic['id']]);
            Util::event('system', null, (int) $lic['id'], (int) $lic['customer_id'], 'license.flagged', ['reason' => $reason]);
            Util::security('warning', 'license.multi_domain', ['license' => $lic['public_id'], 'domains' => array_keys($domains)]);
        }
    }

    public static function clearFlag(int $licenseId, int $adminId, string $reason): void
    {
        if (mb_strlen(trim($reason)) < 3) {
            throw new ApiError('VALIDATION', 'Enter a reason (it is recorded in the license history).');
        }
        $lic = Db::one('SELECT * FROM licenses WHERE id = ?', [$licenseId]) ?? throw new ApiError('NOT_FOUND', 'License not found', 404);
        Db::update('licenses', ['flagged_at' => 0, 'flag_reason' => null], 'id = ?', [$licenseId]);
        Util::event('admin', (string) $adminId, $licenseId, (int) $lic['customer_id'], 'license.flag_cleared', ['previous' => $lic['flag_reason'], 'reason' => $reason]);
    }

    public static function addMonths(int $ts, int $months): int
    {
        return (new \DateTimeImmutable('@' . $ts))->modify('+' . $months . ' months')->getTimestamp();
    }
}
