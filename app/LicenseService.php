<?php
/**
 * License, trial and device rules. Used by the public API and by the admin dashboard.
 */
declare(strict_types=1);

namespace GeckoX;

final class LicenseService
{
    /**
     * Ready-made license periods offered next to Lifetime in forms and the store catalog. Any whole number of months
     * from 1 to MAX_TERM_MONTHS is accepted too (a geckox.net plan of 8 months, 18 months…), for new licenses and renewals.
     */
    public const TERM_MONTHS = [1, 3, 6, 12, 24];
    public const MAX_TERM_MONTHS = 120;

    /** True for a period this server accepts: any whole number of months from 1 to 120. */
    public static function validTermMonths(int $months): bool
    {
        return $months >= 1 && $months <= self::MAX_TERM_MONTHS;
    }

    public static function periodLabel(array $lic): string
    {
        return match ($lic['type']) {
            'trial' => 'Trial',
            'term' => self::monthsLabel((int) $lic['term_months']),
            default => 'Lifetime',
        };
    }

    public static function monthsLabel(int $m): string
    {
        return $m % 12 === 0 ? ($m / 12) . ($m === 12 ? ' year' : ' years') : $m . ($m === 1 ? ' month' : ' months');
    }

    public static function addMonths(int $ts, int $months): int
    {
        return (new \DateTimeImmutable('@' . $ts))->modify('+' . $months . ' months')->getTimestamp();
    }

    // ================================================================== issuing (admin)
    /** Creates a license and returns [licenseRow, plaintextKey]. The plaintext key is never stored. */
    public static function create(int $customerId, int $productId, string $type, array $opt, int $adminId): array
    {
        $product = Db::one('SELECT * FROM products WHERE id = ?', [$productId]) ?? throw new ApiError('NOT_FOUND', 'Product not found', 404);
        $customer = Db::one('SELECT * FROM customers WHERE id = ?', [$customerId]) ?? throw new ApiError('NOT_FOUND', 'Customer not found', 404);
        $now = Util::now();
        $type = in_array($type, ['trial', 'term'], true) ? $type : 'lifetime';
        $maxDevices = $type === 'trial' ? (int) $product['trial_max_devices'] : (int) ($opt['max_devices'] ?? $product['default_max_devices']);
        if ($maxDevices < 1 || $maxDevices > 10) {
            throw new ApiError('VALIDATION', 'Device limit must be between 1 and 10.');
        }
        $row = [
            'public_id' => 'LIC-' . Crypto::randomCode(10),
            'customer_id' => $customerId, 'product_id' => $productId, 'type' => $type, 'status' => 'active',
            'max_devices' => $maxDevices, 'offline_days' => $type === 'trial' ? 0 : (int) $product['default_offline_days'],
            'policy_version' => (int) $product['policy_version'],
            'update_until' => $type === 'trial' ? 0 : $now + (int) $product['update_entitlement_months'] * 30 * 86400,
            'purchase_date' => (int) ($opt['purchase_date'] ?? $now), 'notes' => $opt['notes'] ?? null,
            'created_by' => $adminId ?: null, 'created_at' => $now, 'updated_at' => $now,
        ];
        if ($type === 'term') {
            $months = (int) ($opt['term_months'] ?? 0);
            if (!self::validTermMonths($months)) {
                throw new ApiError('VALIDATION', 'Choose a license period of 1 to ' . self::MAX_TERM_MONTHS . ' months (or a lifetime license).');
            }
            $row['term_months'] = $months;
        }
        if ($type === 'trial') {
            $minutes = (int) ($opt['trial_minutes'] ?? $product['trial_default_minutes']);
            $allowed = array_map('intval', explode(',', (string) $product['trial_options']));
            if (!in_array($minutes, $allowed, true)) {
                throw new ApiError('VALIDATION', 'That trial duration is not enabled for this product.');
            }
            $row['trial_minutes'] = $minutes;
            $override = trim((string) ($opt['override_reason'] ?? ''));
            $elig = self::eligibilityKey($customer);
            if ($elig === null && $override === '') {
                throw new ApiError('VALIDATION', 'A trial needs the customer\'s mobile number or e-mail address for the one-trial-per-customer check.');
            }
            if ($override === '') {
                $existing = Db::one('SELECT l.public_id FROM licenses l JOIN customers c ON c.id = l.customer_id WHERE l.product_id = ? AND l.type = ?
                    AND (l.trial_eligibility_key = ? OR (c.mobile_norm IS NOT NULL AND c.mobile_norm = ?) OR (c.email_norm IS NOT NULL AND c.email_norm = ?))',
                    [$productId, 'trial', $elig, $customer['mobile_norm'], $customer['email_norm']]);
                if ($existing) {
                    throw new ApiError('TRIAL_ALREADY_USED', 'This customer (same mobile/e-mail) already had a trial: ' . $existing['public_id'] . '. Enter an override reason to approve another trial.');
                }
                $row['trial_eligibility_key'] = $elig;
            }
        }
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $key = Crypto::newLicenseKey((string) $product['key_prefix']);
            $body = Crypto::normaliseKey($key, (string) $product['key_prefix']);
            $row['key_hash'] = Crypto::keyHash((string) $body);
            $row['key_hint'] = substr($key, -4);
            try {
                $id = Db::insert('licenses', $row);
                $lic = Db::one('SELECT * FROM licenses WHERE id = ?', [$id]);
                $actor = (string) ($opt['actor'] ?? 'admin');
                Util::event($actor, $actor === 'admin' ? (string) $adminId : $actor, $id, $customerId, $type === 'trial' ? 'trial.created' : 'license.created', [
                    'type' => $type, 'max_devices' => $maxDevices, 'trial_minutes' => $row['trial_minutes'] ?? null, 'term_months' => $row['term_months'] ?? null,
                    'override_reason' => $opt['override_reason'] ?? null, 'policy_version' => $row['policy_version'], 'order' => $opt['order'] ?? null,
                ]);
                return [$lic, $key];
            } catch (\PDOException $e) {
                if (str_contains($e->getMessage(), 'trial_eligibility') || str_contains(strtolower($e->getMessage()), 'unique') && $type === 'trial' && isset($row['trial_eligibility_key'])) {
                    $dup = Db::one('SELECT id FROM licenses WHERE product_id = ? AND trial_eligibility_key = ?', [$productId, $row['trial_eligibility_key']]);
                    if ($dup) {
                        throw new ApiError('TRIAL_ALREADY_USED', 'This customer already had a trial.');
                    }
                }
                // key or public id collision (practically impossible) - retry with fresh randomness
            }
        }
        throw new \RuntimeException('Could not generate a unique license key.');
    }

    public static function eligibilityKey(array $customer): ?string
    {
        $m = $customer['mobile_norm'] ?: null;
        $e = $customer['email_norm'] ?: null;
        if ($m === null && $e === null) {
            return null;
        }
        return hash('sha256', 'trial|' . ($m ?? '') . '|' . ($m === null ? ($e ?? '') : ''));
    }

    /** Replace a license key (lost/leaked). Devices stay registered; the old key stops working immediately. */
    public static function replaceKey(int $licenseId, int $adminId, string $reason): string
    {
        $lic = Db::one('SELECT l.*, p.key_prefix FROM licenses l JOIN products p ON p.id = l.product_id WHERE l.id = ?', [$licenseId])
            ?? throw new ApiError('NOT_FOUND', 'License not found', 404);
        $key = Crypto::newLicenseKey((string) $lic['key_prefix']);
        Db::update('licenses', ['key_hash' => Crypto::keyHash((string) Crypto::normaliseKey($key, (string) $lic['key_prefix'])), 'key_hint' => substr($key, -4),
            'updated_at' => Util::now()], 'id = ?', [$licenseId]);
        Util::event('admin', (string) $adminId, $licenseId, (int) $lic['customer_id'], 'license.key_replaced', ['reason' => $reason]);
        return $key;
    }

    public static function setStatus(int $licenseId, string $status, int $adminId, string $reason, string $actor = 'admin'): void
    {
        if (!in_array($status, ['active', 'suspended', 'revoked'], true)) {
            throw new ApiError('VALIDATION', 'Unknown status');
        }
        $lic = Db::one('SELECT * FROM licenses WHERE id = ?', [$licenseId]) ?? throw new ApiError('NOT_FOUND', 'License not found', 404);
        if ($lic['status'] === 'converted') {
            throw new ApiError('VALIDATION', 'A converted trial cannot be changed; manage the lifetime license instead.');
        }
        if ($status === 'active' && $lic['type'] === 'trial' && (int) $lic['trial_expires_at'] > 0 && (int) $lic['trial_expires_at'] <= Util::now()) {
            throw new ApiError('VALIDATION', 'This trial has expired. Extend it instead of restoring it.');
        }
        if ($status === 'active' && $lic['type'] === 'term' && (int) $lic['expires_at'] > 0 && (int) $lic['expires_at'] <= Util::now()) {
            throw new ApiError('VALIDATION', 'This license period has ended. Use Renew instead of restoring it.');
        }
        Db::update('licenses', ['status' => $status, 'updated_at' => Util::now()], 'id = ?', [$licenseId]);
        Util::event($actor, $actor === 'admin' ? (string) $adminId : $actor, $licenseId, (int) $lic['customer_id'], 'license.status', ['from' => $lic['status'], 'to' => $status, 'reason' => $reason]);
    }

    /** Super Admin only: change an issued license's policy. Recorded with previous and new values. */
    public static function changePolicy(int $licenseId, array $new, int $adminId, string $reason): void
    {
        $lic = Db::one('SELECT * FROM licenses WHERE id = ?', [$licenseId]) ?? throw new ApiError('NOT_FOUND', 'License not found', 404);
        $set = [];
        foreach (['max_devices' => [1, 10], 'offline_days' => [0, 365]] as $f => [$lo, $hi]) {
            if (isset($new[$f]) && $new[$f] !== '') {
                $v = (int) $new[$f];
                if ($v < $lo || $v > $hi) {
                    throw new ApiError('VALIDATION', "$f must be between $lo and $hi.");
                }
                if ($v !== (int) $lic[$f]) {
                    $set[$f] = $v;
                }
            }
        }
        if (!$set) {
            return;
        }
        $set['policy_version'] = (int) $lic['policy_version'] + 1;
        $set['updated_at'] = Util::now();
        Db::update('licenses', $set, 'id = ?', [$licenseId]);
        $prev = array_intersect_key($lic, $set);
        Util::event('admin', (string) $adminId, $licenseId, (int) $lic['customer_id'], 'license.policy_changed', ['previous' => $prev, 'new' => $set, 'reason' => $reason]);
    }

    public static function extendTrial(int $licenseId, int $addMinutes, int $adminId, string $reason): void
    {
        if ($addMinutes < 60 || $addMinutes > 43200) {
            throw new ApiError('VALIDATION', 'Extension must be between 1 hour and 30 days.');
        }
        Db::tx(function () use ($licenseId, $addMinutes, $adminId, $reason) {
            $lic = Db::lockRow('licenses', $licenseId) ?? throw new ApiError('NOT_FOUND', 'License not found', 404);
            if ($lic['type'] !== 'trial' || in_array($lic['status'], ['converted', 'revoked'], true)) {
                throw new ApiError('VALIDATION', 'Only active, suspended or expired trials can be extended.');
            }
            $now = Util::now();
            if ((int) $lic['trial_started_at'] === 0) {
                $set = ['trial_minutes' => (int) $lic['trial_minutes'] + $addMinutes];       // not started: lengthen the duration
                $prevExp = 0;
                $newExp = 0;
            } else {
                $prevExp = (int) $lic['trial_expires_at'];
                $newExp = max($prevExp, $now) + $addMinutes * 60;
                $set = ['trial_expires_at' => $newExp];
            }
            if ($lic['status'] === 'expired') {
                $set['status'] = 'active';
            }
            $set['updated_at'] = $now;
            Db::update('licenses', $set, 'id = ?', [$licenseId]);
            Util::event('admin', (string) $adminId, $licenseId, (int) $lic['customer_id'], 'trial.extended', [
                'previous_expiry' => $prevExp, 'new_expiry' => $newExp, 'added_minutes' => $addMinutes, 'reason' => $reason,
            ]);
        });
    }

    /**
     * Trial -> Lifetime. Idempotent: converting the same trial twice returns the existing lifetime license
     * (licenses.converted_from_id is UNIQUE). Registered trial devices move to the new license.
     * Returns [lifetimeLicense, plaintextKeyOrNullIfAlreadyConverted].
     */
    public static function convertTrial(int $trialId, int $adminId, string $purchaseRef, int $termMonths = 0, string $actor = 'admin'): array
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
            throw new ApiError('VALIDATION', 'Enter the purchase reference (order / payment ID) for the lifetime license.');
        }
        try {
            return Db::tx(function () use ($trial, $adminId, $purchaseRef, $termMonths, $actor) {
                [$lic, $key] = self::create((int) $trial['customer_id'], (int) $trial['product_id'], $termMonths > 0 ? 'term' : 'lifetime',
                    ['notes' => 'Converted from trial ' . $trial['public_id'] . '. Purchase: ' . $purchaseRef, 'term_months' => $termMonths, 'actor' => $actor, 'order' => $purchaseRef], $adminId);
                Db::update('licenses', ['converted_from_id' => (int) $trial['id'], 'updated_at' => Util::now()], 'id = ?', [(int) $lic['id']]);
                Db::update('licenses', ['status' => 'converted', 'converted_to_id' => (int) $lic['id'], 'updated_at' => Util::now()], 'id = ?', [(int) $trial['id']]);
                $moved = Db::update('devices', ['license_id' => (int) $lic['id']], 'license_id = ? AND status = ?', [(int) $trial['id'], 'active']);
                if ($moved > 0) {
                    $start = ['activated_at' => Util::now()];
                    if ($termMonths > 0) {
                        $start['expires_at'] = self::addMonths(Util::now(), $termMonths);   // the trial computer is already in use: the period starts now
                    }
                    Db::update('licenses', $start, 'id = ?', [(int) $lic['id']]);
                }
                Util::customerUpdatePurchase((int) $trial['customer_id'], $purchaseRef);
                Util::event($actor, $actor === 'admin' ? (string) $adminId : $actor, (int) $trial['id'], (int) $trial['customer_id'], 'trial.converted', [
                    'lifetime_license' => $lic['public_id'], 'paid_license' => $lic['public_id'], 'term_months' => $termMonths ?: null,
                    'devices_moved' => $moved, 'purchase_ref' => $purchaseRef,
                ]);
                return [Db::one('SELECT * FROM licenses WHERE id = ?', [(int) $lic['id']]), $key];
            });
        } catch (\PDOException $e) {
            $existing = Db::one('SELECT * FROM licenses WHERE converted_from_id = ?', [$trialId]);   // lost a race with a parallel conversion
            if ($existing) {
                return [$existing, null];
            }
            throw $e;
        }
    }

    /**
     * Renew a fixed-period license by N months (from its current end, or from today if it already ended),
     * or turn it into a Lifetime License ($months = 0). Recorded with previous and new values.
     */
    public static function renewTerm(int $licenseId, int $months, int $adminId, string $reason): void
    {
        Db::tx(fn() => self::renewLocked($licenseId, $months, $adminId, $reason));
    }

    /** Renew inside the caller's transaction (the shop integration claims the order line in the same transaction). */
    public static function renewLocked(int $licenseId, int $months, int $adminId, string $reason, string $actor = 'admin'): array
    {
        if ($months !== 0 && !self::validTermMonths($months)) {
            throw new ApiError('VALIDATION', 'Choose 1 to ' . self::MAX_TERM_MONTHS . ' months, or Lifetime.');
        }
        $lic = Db::lockRow('licenses', $licenseId) ?? throw new ApiError('NOT_FOUND', 'License not found', 404);
        if ($lic['type'] !== 'term' || in_array($lic['status'], ['revoked', 'converted'], true)) {
            throw new ApiError('VALIDATION', 'Only active, suspended or ended period licenses can be renewed.');
        }
        $now = Util::now();
        $prev = ['term_months' => (int) $lic['term_months'], 'expires_at' => (int) $lic['expires_at'], 'type' => $lic['type']];
        if ($months === 0) {
            $set = ['type' => 'lifetime', 'expires_at' => 0];
        } elseif ((int) $lic['expires_at'] === 0) {
            $set = ['term_months' => (int) $lic['term_months'] + $months];        // not activated yet: lengthen the period
        } else {
            $set = ['expires_at' => self::addMonths(max((int) $lic['expires_at'], $now), $months), 'term_months' => (int) $lic['term_months'] + $months];
        }
        if ($lic['status'] === 'expired') {
            $set['status'] = 'active';
        }
        $set['updated_at'] = $now;
        Db::update('licenses', $set, 'id = ?', [$licenseId]);
        Util::event($actor, $actor === 'admin' ? (string) $adminId : $actor, $licenseId, (int) $lic['customer_id'], $months === 0 ? 'license.made_lifetime' : 'license.renewed',
            ['previous' => $prev, 'new' => $set, 'added_months' => $months, 'reason' => $reason]);
        return Db::one('SELECT * FROM licenses WHERE id = ?', [$licenseId]);
    }

    // ------------------------------------------------------------------ permanent deletion and moving (Super Admin)

    /** Permanently delete a license with its devices and reset requests. History (events) is kept with a snapshot. */
    public static function deleteLicense(int $licenseId, int $adminId, string $reason): array
    {
        return Db::tx(fn() => self::deleteLicenseLocked($licenseId, $adminId, $reason));
    }

    private static function deleteLicenseLocked(int $licenseId, int $adminId, string $reason): array
    {
        $lic = Db::lockRow('licenses', $licenseId) ?? throw new ApiError('NOT_FOUND', 'License not found', 404);
        $devices = (int) Db::val('SELECT COUNT(*) FROM devices WHERE license_id = ?', [$licenseId]);
        Db::q('DELETE FROM devices WHERE license_id = ?', [$licenseId]);
        Db::q('DELETE FROM reset_requests WHERE license_id = ?', [$licenseId]);
        Db::q('UPDATE licenses SET converted_from_id = NULL WHERE converted_from_id = ?', [$licenseId]);
        Db::q("UPDATE licenses SET converted_to_id = NULL, status = CASE WHEN status = 'converted' THEN 'expired' ELSE status END WHERE converted_to_id = ?", [$licenseId]);
        Db::q("UPDATE shop_orders SET status = 'deleted', key_enc = NULL, license_id = NULL, message = ?, updated_at = ? WHERE license_id = ?",
            ['License ' . $lic['public_id'] . ' was deleted by an admin', Util::now(), $licenseId]);
        Db::q('DELETE FROM licenses WHERE id = ?', [$licenseId]);
        $snap = array_intersect_key($lic, array_flip(['public_id', 'key_hint', 'type', 'status', 'term_months', 'expires_at', 'trial_minutes', 'trial_expires_at', 'max_devices', 'batch', 'purchase_date', 'activated_at', 'notes']));
        Util::event('admin', (string) $adminId, $licenseId, (int) $lic['customer_id'], 'license.deleted', ['license' => $snap, 'devices_removed' => $devices, 'reason' => $reason]);
        return $lic;
    }

    /** Permanently delete a customer and every license, device and reset request of that customer. */
    public static function deleteCustomer(int $customerId, int $adminId, string $reason): int
    {
        return Db::tx(function () use ($customerId, $adminId, $reason) {
            $c = Db::lockRow('customers', $customerId) ?? throw new ApiError('NOT_FOUND', 'Customer not found', 404);
            $ids = array_map('intval', array_column(Db::all('SELECT id FROM licenses WHERE customer_id = ? ORDER BY id DESC', [$customerId]), 'id'));
            foreach ($ids as $id) {
                self::deleteLicenseLocked($id, $adminId, 'Customer deleted: ' . $reason);
            }
            Db::q('UPDATE shop_orders SET customer_id = NULL WHERE customer_id = ?', [$customerId]);
            Db::q('DELETE FROM customers WHERE id = ?', [$customerId]);
            $snap = array_intersect_key($c, array_flip(['name', 'pharmacy_name', 'mobile', 'email', 'district', 'purchase_ref']));
            Util::event('admin', (string) $adminId, null, $customerId, 'customer.deleted', ['customer' => $snap, 'licenses_deleted' => count($ids), 'reason' => $reason]);
            return count($ids);
        });
    }

    /** Give a license to another customer (for example after a sale or a business hand-over). Devices stay bound. */
    public static function moveLicense(int $licenseId, int $toCustomerId, int $adminId, string $reason): array
    {
        return Db::tx(function () use ($licenseId, $toCustomerId, $adminId, $reason) {
            $lic = Db::lockRow('licenses', $licenseId) ?? throw new ApiError('NOT_FOUND', 'License not found', 404);
            $to = Db::one('SELECT * FROM customers WHERE id = ?', [$toCustomerId]) ?? throw new ApiError('NOT_FOUND', 'The target customer was not found.', 404);
            $from = (int) $lic['customer_id'];
            if ($from === $toCustomerId) {
                throw new ApiError('VALIDATION', 'The license already belongs to this customer.');
            }
            $set = ['customer_id' => $toCustomerId, 'updated_at' => Util::now()];
            if ($lic['type'] === 'trial') {
                $elig = self::eligibilityKey($to);                // the trial now counts as the new customer's trial (if they had none)
                $taken = $elig === null || (bool) Db::one('SELECT id FROM licenses WHERE product_id = ? AND trial_eligibility_key = ? AND id <> ?', [(int) $lic['product_id'], $elig, $licenseId]);
                $set['trial_eligibility_key'] = $taken ? null : $elig;
            }
            Db::update('licenses', $set, 'id = ?', [$licenseId]);
            Db::q('UPDATE shop_orders SET customer_id = ? WHERE license_id = ?', [$toCustomerId, $licenseId]);
            Util::event('admin', (string) $adminId, $licenseId, $toCustomerId, 'license.moved', ['from_customer' => $from, 'to_customer' => $toCustomerId, 'reason' => $reason]);
            return [$to, false];
        });
    }

    public static function adminDeactivateDevice(int $deviceRowId, int $adminId, string $reason): void
    {
        $d = Db::one('SELECT d.*, l.customer_id FROM devices d JOIN licenses l ON l.id = d.license_id WHERE d.id = ?', [$deviceRowId])
            ?? throw new ApiError('NOT_FOUND', 'Device not found', 404);
        Db::update('devices', ['status' => 'deactivated', 'active_slot' => null, 'deactivated_at' => Util::now(), 'deactivated_reason' => 'Admin: ' . $reason], 'id = ?', [$deviceRowId]);
        Util::event('admin', (string) $adminId, (int) $d['license_id'], (int) $d['customer_id'], 'device.reset', ['device_id' => $d['device_id'], 'device_name' => $d['device_name'], 'reason' => $reason]);
    }

    // ================================================================== device-facing operations (API)
    public static function challenge(string $product, string $deviceId): array
    {
        self::product($product);
        self::assertDeviceId($deviceId);
        $nonce = Crypto::b64u(random_bytes(32));
        $exp = Util::now() + 300;
        Db::insert('nonces', ['nonce' => $nonce, 'device_id' => $deviceId, 'product_code' => $product, 'expires_at' => $exp, 'used' => 0]);
        return ['nonce' => $nonce, 'expires_at' => $exp, 'server_time' => Util::now()];
    }

    /**
     * Device-signed call to an add-on service (Google Drive backup broker). Same checks as verify: the device
     * holds the active slot for this product and signed PSEM-DEVICE-V1|<action>|<nonce>|<device_id> over a
     * fresh nonce. With $requireUsable the license must also be usable (not expired, suspended or revoked).
     *
     * @return array{0: array, 1: array, 2: array} product, device row, license row
     */
    public static function authenticateDevice(array $in, string $action, bool $requireUsable): array
    {
        $product = self::product((string) ($in['product'] ?? ''));
        $deviceId = (string) ($in['device_id'] ?? '');
        self::assertDeviceId($deviceId);
        $dev = Db::one('SELECT * FROM devices WHERE product_id = ? AND active_slot = ?', [(int) $product['id'], $deviceId]);
        if (!$dev) {
            throw new ApiError('DEVICE_NOT_ACTIVE', 'This computer is not activated. Enter your license key to activate it.', 403);
        }
        self::checkSignature((string) Crypto::b64uDecode((string) $dev['public_key']), $action, $in, $deviceId, (string) $product['code']);
        $lic = Db::one('SELECT * FROM licenses WHERE id = ?', [(int) $dev['license_id']]);
        if ($requireUsable) {
            self::assertUsable($lic, $product);
        }

        return [$product, $dev, $lic];
    }

    public static function activate(array $in): array
    {
        $product = self::product((string) ($in['product'] ?? ''));
        $pub = self::devicePublicKey($in);
        $deviceId = (string) $in['device_id'];
        self::checkSignature($pub, 'activate', $in, $deviceId, (string) $product['code']);
        $lic = self::findByKey((string) ($in['license_key'] ?? ''), $product);
        return self::bindDevice($lic, $product, $deviceId, $pub, $in, 'activate');
    }

    public static function verify(array $in, string $action = 'verify', bool $issueToken = true): array
    {
        $product = self::product((string) ($in['product'] ?? ''));
        $deviceId = (string) ($in['device_id'] ?? '');
        self::assertDeviceId($deviceId);
        $dev = Db::one('SELECT * FROM devices WHERE product_id = ? AND active_slot = ?', [(int) $product['id'], $deviceId]);
        if (!$dev) {
            throw new ApiError('DEVICE_NOT_ACTIVE', 'This computer is not activated. Enter your license key to activate it.', 403);
        }
        $pub = (string) Crypto::b64uDecode((string) $dev['public_key']);
        self::checkSignature($pub, $action, $in, $deviceId, (string) $product['code']);
        $lic = Db::one('SELECT * FROM licenses WHERE id = ?', [(int) $dev['license_id']]);
        self::assertUsable($lic, $product);
        $now = Util::now();
        $set = ['last_verified_at' => $now, 'app_version' => substr((string) ($in['app_version'] ?? $dev['app_version']), 0, 20)];
        $fp = (string) ($in['fingerprint_hash'] ?? '');
        if ($fp !== '' && $dev['fingerprint_hash'] !== null && !hash_equals((string) $dev['fingerprint_hash'], $fp)) {
            $set['fingerprint_changed'] = (int) $dev['fingerprint_changed'] + 1;
            $set['fingerprint_hash'] = $fp;
            Util::security('warning', 'device.fingerprint_changed', ['license' => $lic['public_id'], 'device_id' => $deviceId]);
        }
        Db::update('devices', $set, 'id = ?', [(int) $dev['id']]);
        Db::update('licenses', ['last_verified_at' => $now], 'id = ?', [(int) $lic['id']]);
        $dev = Db::one('SELECT * FROM devices WHERE id = ?', [(int) $dev['id']]);
        return self::response($lic, $product, $dev, $issueToken);
    }

    public static function deactivate(array $in): array
    {
        $product = self::product((string) ($in['product'] ?? ''));
        $deviceId = (string) ($in['device_id'] ?? '');
        self::assertDeviceId($deviceId);
        $dev = Db::one('SELECT * FROM devices WHERE product_id = ? AND active_slot = ?', [(int) $product['id'], $deviceId]);
        if (!$dev) {
            throw new ApiError('DEVICE_NOT_ACTIVE', 'This computer is not activated.', 403);
        }
        self::checkSignature((string) Crypto::b64uDecode((string) $dev['public_key']), 'deactivate', $in, $deviceId, (string) $product['code']);
        Db::update('devices', ['status' => 'deactivated', 'active_slot' => null, 'deactivated_at' => Util::now(), 'deactivated_reason' => 'Deactivated from the device'], 'id = ?', [(int) $dev['id']]);
        $lic = Db::one('SELECT * FROM licenses WHERE id = ?', [(int) $dev['license_id']]);
        Util::event('device', $deviceId, (int) $lic['id'], (int) $lic['customer_id'], 'device.deactivated', ['device_name' => $dev['device_name']]);
        return ['deactivated' => true, 'license_id' => $lic['public_id'], 'active_devices' => self::activeCount((int) $lic['id']), 'max_devices' => (int) $lic['max_devices']];
    }

    public static function resetRequest(array $in): array
    {
        $product = self::product((string) ($in['product'] ?? ''));
        $lic = self::findByKey((string) ($in['license_key'] ?? ''), $product, false);
        $contact = trim((string) ($in['contact'] ?? ''));
        $reason = trim((string) ($in['reason'] ?? ''));
        if ($contact === '' || mb_strlen($contact) > 190 || $reason === '' || mb_strlen($reason) > 1000) {
            throw new ApiError('VALIDATION', 'Enter your contact number/e-mail and the reason (for example: old computer stolen).');
        }
        $open = (int) Db::val('SELECT COUNT(*) FROM reset_requests WHERE license_id = ? AND status = ?', [(int) $lic['id'], 'open']);
        if ($open >= 3) {
            throw new ApiError('TOO_MANY_REQUESTS', 'You already have open requests. GeckoX support will contact you.', 429);
        }
        $deviceId = isset($in['device_id']) && $in['device_id'] !== '' ? (string) $in['device_id'] : null;
        $id = Db::insert('reset_requests', ['license_id' => (int) $lic['id'], 'device_id' => $deviceId, 'contact' => $contact, 'reason' => $reason,
            'status' => 'open', 'created_at' => Util::now()]);
        Util::event('device', $deviceId, (int) $lic['id'], (int) $lic['customer_id'], 'device.reset_requested', ['request' => $id, 'contact' => $contact]);
        return ['request_id' => $id, 'status' => 'open', 'message' => 'Request received. GeckoX Technology support will contact you.'];
    }

    /** Replace a lost device using a one-time code issued by support (approved reset request). */
    public static function replace(array $in): array
    {
        $product = self::product((string) ($in['product'] ?? ''));
        $pub = self::devicePublicKey($in);
        $deviceId = (string) $in['device_id'];
        self::checkSignature($pub, 'replace', $in, $deviceId, (string) $product['code']);
        $lic = self::findByKey((string) ($in['license_key'] ?? ''), $product, false);
        $code = strtoupper(preg_replace('/[\s\-]+/', '', (string) ($in['replacement_code'] ?? '')) ?? '');
        $req = Db::one('SELECT * FROM reset_requests WHERE license_id = ? AND status = ? AND code_hash = ?', [(int) $lic['id'], 'approved', Crypto::secretHash($code)]);
        if (!$req || (int) $req['code_expires'] < Util::now()) {
            Util::security('warning', 'device.replace_bad_code', ['license' => $lic['public_id']]);
            throw new ApiError('REPLACEMENT_CODE_INVALID', 'The replacement code is not valid or has expired. Contact GeckoX support.', 403);
        }
        return Db::tx(function () use ($req, $lic, $product, $deviceId, $pub, $in) {
            $used = Db::update('reset_requests', ['status' => 'used', 'handled_at' => Util::now()], 'id = ? AND status = ?', [(int) $req['id'], 'approved']);
            if ($used !== 1) {
                throw new ApiError('REPLACEMENT_CODE_INVALID', 'The replacement code has already been used.', 409);
            }
            if ($req['device_id']) {
                Db::update('devices', ['status' => 'deactivated', 'active_slot' => null, 'deactivated_at' => Util::now(), 'deactivated_reason' => 'Replaced by ' . $deviceId],
                    'license_id = ? AND device_id = ? AND status = ?', [(int) $lic['id'], $req['device_id'], 'active']);
            }
            return self::bindDevice(Db::one('SELECT * FROM licenses WHERE id = ?', [(int) $lic['id']]), $product, $deviceId, $pub, $in, 'replace', true);
        });
    }

    // ================================================================== internals
    private static function bindDevice(array $lic, array $product, string $deviceId, string $pub, array $in, string $action, bool $inTx = false): array
    {
        $work = function () use ($lic, $product, $deviceId, $pub, $in, $action) {
            $lic = Db::lockRow('licenses', (int) $lic['id']);       // serialises activations of this license
            self::assertUsable($lic, $product);
            $now = Util::now();
            $existing = Db::one('SELECT * FROM devices WHERE license_id = ? AND device_id = ?', [(int) $lic['id'], $deviceId]);
            if ($existing && $existing['status'] === 'active') {
                $reused = true;                                       // reopening / re-activating a recognised device: no new slot
            } else {
                $reused = false;
                $elsewhere = Db::one('SELECT d.*, l.public_id FROM devices d JOIN licenses l ON l.id = d.license_id WHERE d.product_id = ? AND d.active_slot = ? AND d.license_id <> ?',
                    [(int) $product['id'], $deviceId, (int) $lic['id']]);
                if ($elsewhere) {                                     // same PC moving to another license (e.g. new purchase after trial)
                    Db::update('devices', ['status' => 'deactivated', 'active_slot' => null, 'deactivated_at' => $now, 'deactivated_reason' => 'Moved to ' . $lic['public_id']],
                        'id = ?', [(int) $elsewhere['id']]);
                    Util::event('device', $deviceId, (int) $elsewhere['license_id'], null, 'device.moved', ['to' => $lic['public_id']]);
                }
                $count = self::activeCount((int) $lic['id']);
                if ($count >= (int) $lic['max_devices']) {
                    Util::event('device', $deviceId, (int) $lic['id'], (int) $lic['customer_id'], 'activation.blocked_limit', ['active' => $count, 'max' => (int) $lic['max_devices']]);
                    $msg = $lic['type'] === 'trial'
                        ? 'This trial license is already active on another computer. Contact GeckoX Technology support.'
                        : 'Maximum device activation limit reached. This license is already active on ' . self::words((int) $lic['max_devices']) . ' devices. Please deactivate an existing device or contact GeckoX Technology support.';
                    throw new ApiError('DEVICE_LIMIT_REACHED', $msg, 403, ['active_devices' => $count, 'max_devices' => (int) $lic['max_devices']]);
                }
            }
            $dev = [
                'status' => 'active', 'active_slot' => $deviceId, 'public_key' => Crypto::b64u($pub),
                'fingerprint_hash' => self::fp($in), 'device_name' => mb_substr(trim((string) ($in['device_name'] ?? 'Computer')), 0, 120),
                'app_version' => substr((string) ($in['app_version'] ?? ''), 0, 20), 'last_verified_at' => $now,
            ];
            if ($existing) {
                if (!$reused) {
                    $dev += ['registered_at' => $now, 'deactivated_at' => 0, 'deactivated_reason' => null];
                }
                Db::update('devices', $dev, 'id = ?', [(int) $existing['id']]);
                $devId = (int) $existing['id'];
            } else {
                $devId = Db::insert('devices', $dev + ['license_id' => (int) $lic['id'], 'product_id' => (int) $product['id'], 'device_id' => $deviceId, 'registered_at' => $now]);
            }
            $set = ['last_verified_at' => $now, 'updated_at' => $now];
            if ((int) $lic['activated_at'] === 0) {
                $set['activated_at'] = $now;
            }
            if ($lic['type'] === 'term' && (int) $lic['expires_at'] === 0) {
                $set['expires_at'] = self::addMonths($now, (int) $lic['term_months']);   // the paid period starts at the first activation
            }
            if ($lic['type'] === 'trial' && (int) $lic['trial_started_at'] === 0) {
                $set['trial_started_at'] = $now;                     // the trial clock starts at the first successful activation (server time)
                $set['trial_expires_at'] = $now + (int) $lic['trial_minutes'] * 60;
            }
            Db::update('licenses', $set, 'id = ?', [(int) $lic['id']]);
            Util::event('device', $deviceId, (int) $lic['id'], (int) $lic['customer_id'], $reused ? 'device.reactivated' : 'device.activated',
                ['device_name' => $dev['device_name'], 'via' => $action, 'app_version' => $dev['app_version']]);
            return [Db::one('SELECT * FROM licenses WHERE id = ?', [(int) $lic['id']]), Db::one('SELECT * FROM devices WHERE id = ?', [$devId])];
        };
        [$lic2, $dev2] = $inTx ? $work() : Db::tx($work);
        return self::response($lic2, $product, $dev2, true);
    }

    private static function response(array $lic, array $product, array $dev, bool $withToken): array
    {
        $cust = Db::one('SELECT name, pharmacy_name FROM customers WHERE id = ?', [(int) $lic['customer_id']]);
        $now = Util::now();
        $active = self::activeCount((int) $lic['id']);
        if ($lic['type'] === 'trial') {
            $window = ((int) Util::setting('trial_verify_minutes', '240') + (int) Util::setting('trial_retry_minutes', '120')) * 60;
            $off = min((int) $lic['trial_expires_at'], $now + $window);
        } else {
            $off = $now + (int) $lic['offline_days'] * 86400;
            if ($lic['type'] === 'term' && (int) $lic['expires_at'] > 0) {
                $off = min($off, (int) $lic['expires_at']);           // an offline computer also stops at the end of the period
            }
        }
        $claims = [
            'ver' => 1, 'tid' => Crypto::b64u(random_bytes(12)), 'lic' => $lic['public_id'], 'prd' => $product['code'], 'typ' => $lic['type'],
            'st' => $lic['status'], 'dev' => $dev['device_id'], 'pol' => (int) $lic['policy_version'], 'iat' => $now, 'vat' => $now,
            'exp' => $lic['type'] === 'trial' ? (int) $lic['trial_expires_at'] : ($lic['type'] === 'term' ? (int) $lic['expires_at'] : 0), 'off' => $off,
            'per' => (int) $lic['term_months'],
            'cust' => $cust['name'] ?? '', 'phm' => $cust['pharmacy_name'] ?? '', 'maxd' => (int) $lic['max_devices'], 'actd' => $active,
            'act' => (int) $lic['activated_at'], 'upd' => (int) $lic['update_until'],
            'vint' => $lic['type'] === 'trial' ? (int) Util::setting('trial_verify_minutes', '240') * 60 : (int) Util::setting('paid_verify_days', '7') * 86400,
            'sup' => trim(Util::setting('support_phone') . ' ' . Util::setting('support_email')),
        ];
        $out = ['status' => $lic['status'], 'license' => [
            'license_id' => $lic['public_id'], 'type' => $lic['type'], 'customer' => $claims['cust'], 'pharmacy' => $claims['phm'],
            'max_devices' => (int) $lic['max_devices'], 'active_devices' => $active, 'activated_at' => (int) $lic['activated_at'],
            'trial_expires_at' => (int) $lic['trial_expires_at'], 'expires_at' => (int) $lic['expires_at'], 'term_months' => (int) $lic['term_months'],
            'offline_valid_until' => $off,
        ], 'support' => $claims['sup'], 'server_time' => $now];
        if ($withToken) {
            $out['token'] = Crypto::signJws($claims);
        }
        return $out;
    }

    public static function activeCount(int $licenseId): int
    {
        return (int) Db::val('SELECT COUNT(*) FROM devices WHERE license_id = ? AND status = ?', [$licenseId, 'active']);
    }

    private static function assertUsable(array $lic, array $product): void
    {
        if ((int) $lic['product_id'] !== (int) $product['id']) {
            throw new ApiError('LICENSE_INVALID', 'This license key is not valid for this product.', 403);
        }
        switch ($lic['status']) {
            case 'revoked':
                throw new ApiError('LICENSE_REVOKED', 'This license has been revoked. Contact GeckoX Technology support.', 403);
            case 'suspended':
                throw new ApiError('LICENSE_SUSPENDED', 'This license is suspended. Contact GeckoX Technology support.', 403);
            case 'converted':
                throw new ApiError('TRIAL_CONVERTED', 'This trial was upgraded to a Lifetime License. Activate with your new license key.', 403);
            case 'expired':
                if ($lic['type'] === 'term') {
                    throw new ApiError('LICENSE_EXPIRED', self::termEndedMessage($lic), 403, self::trialEndedInfo($lic) + ['expires_at' => (int) $lic['expires_at']]);
                }
                throw new ApiError('TRIAL_EXPIRED', 'Your trial has ended.', 403, self::trialEndedInfo($lic));
        }
        if ($lic['type'] === 'term' && (int) $lic['expires_at'] > 0 && (int) $lic['expires_at'] <= Util::now()) {
            Db::update('licenses', ['status' => 'expired', 'updated_at' => Util::now()], 'id = ? AND status = ?', [(int) $lic['id'], 'active']);
            Util::event('system', null, (int) $lic['id'], (int) $lic['customer_id'], 'license.expired', []);
            throw new ApiError('LICENSE_EXPIRED', self::termEndedMessage($lic), 403, self::trialEndedInfo($lic) + ['expires_at' => (int) $lic['expires_at']]);
        }
        if ($lic['type'] === 'trial' && (int) $lic['trial_expires_at'] > 0 && (int) $lic['trial_expires_at'] <= Util::now()) {
            Db::update('licenses', ['status' => 'expired', 'updated_at' => Util::now()], 'id = ? AND status = ?', [(int) $lic['id'], 'active']);
            Util::event('system', null, (int) $lic['id'], (int) $lic['customer_id'], 'trial.expired', []);
            throw new ApiError('TRIAL_EXPIRED', 'Your trial has ended.', 403, self::trialEndedInfo($lic));
        }
    }

    private static function termEndedMessage(array $lic): string
    {
        return 'Your ' . self::monthsLabel((int) $lic['term_months']) . ' license ended on ' . Util::dt((int) $lic['expires_at'], false)
            . '. Your data is safe. Contact GeckoX Technology to renew.';
    }

    private static function trialEndedInfo(array $lic): array
    {
        $c = Db::one('SELECT name, pharmacy_name FROM customers WHERE id = ?', [(int) $lic['customer_id']]) ?? [];
        return ['trial_expires_at' => (int) $lic['trial_expires_at'], 'customer' => $c['name'] ?? '', 'pharmacy' => $c['pharmacy_name'] ?? '',
            'support' => trim(Util::setting('support_phone') . ' ' . Util::setting('support_email'))];
    }

    private static function findByKey(string $key, array $product, bool $countFailure = true): array
    {
        $body = Crypto::normaliseKey($key, (string) $product['key_prefix']);
        if ($body === null) {
            throw new ApiError('LICENSE_KEY_FORMAT', 'The license key is not complete or has a typing mistake. Please check it.', 400);
        }
        $lic = Db::one('SELECT * FROM licenses WHERE key_hash = ?', [Crypto::keyHash($body)]);
        if (!$lic || (int) $lic['product_id'] !== (int) $product['id']) {
            if ($countFailure) {
                Util::security('warning', 'license.unknown_key', ['product' => $product['code']]);
            }
            throw new ApiError('LICENSE_INVALID', 'This license key is not valid.', 403);
        }
        return $lic;
    }

    private static function product(string $code): array
    {
        $p = Db::one('SELECT * FROM products WHERE code = ?', [$code]);
        if (!$p || $p['status'] !== 'active') {
            throw new ApiError('PRODUCT_INVALID', 'Unknown product.', 400);
        }
        return $p;
    }

    private static function assertDeviceId(string $id): void
    {
        if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $id)) {
            throw new ApiError('VALIDATION', 'Invalid device identifier.');
        }
    }

    private static function devicePublicKey(array $in): string
    {
        $pub = Crypto::b64uDecode((string) ($in['device_public_key'] ?? ''));
        if ($pub === false || strlen($pub) !== 64) {
            throw new ApiError('VALIDATION', 'Invalid device public key.');
        }
        if (!openssl_pkey_get_public(Crypto::publicPemFromRaw($pub))) {
            throw new ApiError('VALIDATION', 'Device public key is not a valid P-256 point.');
        }
        if (!hash_equals(Crypto::deviceIdFromKey($pub), (string) ($in['device_id'] ?? ''))) {
            throw new ApiError('VALIDATION', 'Device identifier does not match the device key.');
        }
        return $pub;
    }

    /** Proof of possession of the device private key over a fresh single-use server nonce (replay protection). */
    private static function checkSignature(string $pub, string $action, array $in, string $deviceId, string $productCode): void
    {
        $nonce = (string) ($in['nonce'] ?? '');
        $sig = Crypto::b64uDecode((string) ($in['signature'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $nonce) || $sig === false) {
            throw new ApiError('VALIDATION', 'Missing or malformed nonce/signature.');
        }
        if (!Crypto::verifyDevice($pub, Crypto::deviceMessage($action, $nonce, $deviceId), $sig)) {
            Util::security('warning', 'device.bad_signature', ['device_id' => $deviceId, 'action' => $action]);
            throw new ApiError('SIGNATURE_INVALID', 'Device signature check failed.', 403);
        }
        $used = Db::update('nonces', ['used' => 1], 'nonce = ? AND device_id = ? AND product_code = ? AND used = 0 AND expires_at >= ?',
            [$nonce, $deviceId, $productCode, Util::now()]);
        if ($used !== 1) {
            Util::security('warning', 'device.nonce_rejected', ['device_id' => $deviceId, 'action' => $action]);
            throw new ApiError('NONCE_INVALID', 'The request expired or was already used. Please try again.', 403);
        }
    }

    private static function fp(array $in): ?string
    {
        $fp = strtolower((string) ($in['fingerprint_hash'] ?? ''));
        return preg_match('/^[0-9a-f]{64}$/', $fp) ? $fp : null;
    }

    private static function words(int $n): string
    {
        return [1 => 'one', 2 => 'two', 3 => 'three', 4 => 'four', 5 => 'five'][$n] ?? (string) $n;
    }
}
