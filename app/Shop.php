<?php
/**
 * Online shop integration (WooCommerce). The "GeckoX License for WooCommerce" plugin calls
 *   POST /api/v1/integrations/woocommerce
 * when an order is paid, refunded or cancelled. Every request is signed:
 *   X-GX-Timestamp: unix seconds      X-GX-Signature: hex HMAC-SHA256(secret, timestamp + "." + raw body)
 * The secret is generated in System Settings → WooCommerce (Super Admin) and stored encrypted.
 *
 * Delivery is idempotent: each order line is claimed in shop_orders in the same transaction that creates the
 * license, so a retried or duplicated request returns the same key instead of creating a second license.
 */
declare(strict_types=1);

namespace GeckoX;

final class Shop
{
    public const SOURCE = 'woocommerce';
    public const PATH = '/api/v1/integrations/woocommerce';
    private const MAX_BODY = 65536;
    private const SKEW = 300;                 // seconds a signed request stays valid
    private const KEEP_KEYS_DAYS = 30;        // encrypted keys are kept this long for retries, then purged by cron

    public static function handle(string $method): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        $event = '';
        try {
            if ($method !== 'POST') {
                throw new ApiError('NOT_FOUND', 'Use POST.', 405);
            }
            if (Config::get('require_https', true) && !self::isHttps()) {
                throw new ApiError('HTTPS_REQUIRED', 'HTTPS is required.', 403);
            }
            if (!Util::rateLimit('api:shop:' . Util::ip(), 600, 3600)) {
                throw new ApiError('RATE_LIMITED', 'Too many requests. Please wait and try again.', 429);
            }
            $raw = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
            if (strlen($raw) > self::MAX_BODY) {
                throw new ApiError('VALIDATION', 'Request too large.', 413);
            }
            self::verifySignature($raw, (string) ($_SERVER['HTTP_X_GX_TIMESTAMP'] ?? ''), (string) ($_SERVER['HTTP_X_GX_SIGNATURE'] ?? ''));
            $in = json_decode($raw, true, 8);
            if (!is_array($in)) {
                throw new ApiError('VALIDATION', 'Request body must be a JSON object.');
            }
            $event = (string) ($in['event'] ?? '');
            $out = match ($event) {
                'ping' => self::ping(),
                'order.paid' => self::paid($in),
                'order.refunded', 'order.cancelled' => self::reversed($in, $event === 'order.refunded' ? 'refunded' : 'cancelled'),
                default => throw new ApiError('VALIDATION', 'Unknown event.'),
            };
            Util::saveSetting('woo_last_seen', (string) Util::now());
            self::log($event, 'ok');
            echo json_encode(['ok' => true, 'request_id' => Util::requestId()] + $out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (ApiError $e) {
            self::log($event, $e->codeName);
            http_response_code($e->http);
            echo json_encode(['ok' => false, 'error' => ['code' => $e->codeName, 'message' => $e->getMessage()], 'request_id' => Util::requestId()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            error_log('[shop ' . Util::requestId() . '] ' . $e);
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => ['code' => 'SERVER_ERROR', 'message' => 'The license server had a problem. The shop will retry.'], 'request_id' => Util::requestId()]);
        }
    }

    // ------------------------------------------------------------------ secret

    public static function secret(): ?string
    {
        return Crypto::open(Util::setting('woo_secret_enc', '') ?: null, 'woo-secret');
    }

    /** New random secret (shown once to the Super Admin). The previous secret stops working immediately. */
    public static function newSecret(int $adminId): string
    {
        $secret = 'gxs_' . Crypto::b64u(random_bytes(32));
        Util::saveSetting('woo_secret_enc', Crypto::seal($secret, 'woo-secret'));
        Util::saveSetting('woo_secret_hint', substr($secret, -4));
        Util::saveSetting('woo_secret_created', (string) Util::now());
        Util::security('warning', 'shop.secret_generated', [], $adminId);
        return $secret;
    }

    public static function disconnect(int $adminId): void
    {
        foreach (['woo_secret_enc', 'woo_secret_hint', 'woo_secret_created'] as $k) {
            Util::saveSetting($k, '');
        }
        Util::security('warning', 'shop.disconnected', [], $adminId);
    }

    private static function verifySignature(string $raw, string $ts, string $sig): void
    {
        $secret = self::secret();
        if ($secret === null) {
            throw new ApiError('NOT_CONFIGURED', 'The WooCommerce connection is not set up on the license server. Generate the secret in System Settings.', 503);
        }
        if (!ctype_digit($ts) || abs(Util::now() - (int) $ts) > self::SKEW) {
            throw new ApiError('BAD_TIMESTAMP', 'The request time is more than 5 minutes away from the license server time. Check the shop server clock.', 401);
        }
        if (!hash_equals(hash_hmac('sha256', $ts . '.' . $raw, $secret), strtolower($sig))) {
            Util::security('warning', 'shop.bad_signature', []);
            throw new ApiError('BAD_SIGNATURE', 'Signature check failed. Copy the secret again from the license server (System Settings → WooCommerce).', 401);
        }
    }

    // ------------------------------------------------------------------ events

    private static function ping(): array
    {
        $products = Db::all("SELECT code, name FROM products WHERE status = 'active' ORDER BY id");
        return ['pong' => true, 'server_time' => Util::now(), 'products' => $products];
    }

    private static function paid(array $in): array
    {
        [$orderRef, $number] = self::order($in);
        $product = self::product($in);
        $items = $in['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || count($items) < 1 || count($items) > 50) {
            throw new ApiError('VALIDATION', 'The order has no license items.');
        }
        $lines = [];
        foreach ($items as $it) {
            if (!is_array($it)) {
                throw new ApiError('VALIDATION', 'Invalid order item.');
            }
            $line = self::token((string) ($it['line_id'] ?? ''), 40, 'line_id');
            $spec = self::spec((string) ($it['license'] ?? ''), $product);
            $qty = (int) ($it['qty'] ?? 1);
            if ($qty < 1 || $qty > 20) {
                throw new ApiError('VALIDATION', 'Quantity must be between 1 and 20 per order line.');
            }
            for ($n = 1; $n <= $qty; $n++) {
                $lines[] = [$qty > 1 ? $line . '#' . $n : $line, $spec, mb_substr(trim((string) ($it['name'] ?? '')), 0, 190)];
            }
        }
        $customerId = self::customer(is_array($in['customer'] ?? null) ? $in['customer'] : [], $number);
        $out = [];
        $issued = false;
        foreach ($lines as [$lineRef, $spec, $name]) {
            $r = self::line($orderRef, $number, $lineRef, $name, $spec, $customerId, $product);
            $issued = $issued || in_array($r['status'], ['issued', 'renewed'], true);
            $out[] = $r;
        }
        if ($issued) {
            Util::customerUpdatePurchase($customerId, 'WooCommerce #' . $number);
        }
        return ['order' => $orderRef, 'items' => $out];
    }

    private static function reversed(array $in, string $why): array
    {
        [$orderRef, $number] = self::order($in);
        $rows = Db::all('SELECT * FROM shop_orders WHERE source = ? AND order_ref = ? ORDER BY id', [self::SOURCE, $orderRef]);
        $out = [];
        foreach ($rows as $row) {
            if (in_array($row['status'], ['issued', 'renewed'], true) && $row['license_id']) {
                $lic = Db::one('SELECT * FROM licenses WHERE id = ?', [(int) $row['license_id']]);
                if ($row['status'] === 'renewed') {
                    // the license existed before this order: never suspend it automatically, ask a person to review the end date
                    $msg = 'Renewal ' . $why . ' — review the end date of ' . ($lic['public_id'] ?? 'the license') . ' manually.';
                    Util::security('warning', 'shop.renewal_reversed', ['order' => $number, 'license' => $lic['public_id'] ?? null]);
                } else {
                    if ($lic && $lic['status'] === 'active') {
                        LicenseService::setStatus((int) $lic['id'], 'suspended', 0, 'WooCommerce order #' . $number . ' ' . $why, 'shop');
                    }
                    $msg = 'License suspended: order ' . $why . '.';
                }
                Db::update('shop_orders', ['status' => $why, 'message' => $msg, 'updated_at' => Util::now()], 'id = ?', [(int) $row['id']]);
                $row = Db::one('SELECT * FROM shop_orders WHERE id = ?', [(int) $row['id']]);
            }
            $out[] = self::result($row);
        }
        return ['order' => $orderRef, 'items' => $out];
    }

    /** One license per order line (and per unit of quantity). Claim and work happen in one transaction. */
    private static function line(string $orderRef, string $number, string $lineRef, string $name, array $spec, int $customerId, array $product): array
    {
        $existing = self::row($orderRef, $lineRef);
        if ($existing) {
            return self::result(self::reinstate($existing, $number));
        }
        try {
            $row = Db::tx(function () use ($orderRef, $number, $lineRef, $name, $spec, $customerId, $product) {
                $now = Util::now();
                $rowId = Db::insert('shop_orders', ['source' => self::SOURCE, 'order_ref' => $orderRef, 'order_number' => $number, 'line_ref' => $lineRef,
                    'item_name' => $name ?: null, 'action' => $spec['label'], 'status' => 'pending', 'customer_id' => $customerId, 'created_at' => $now, 'updated_at' => $now]);
                $set = self::work($spec, $customerId, $product, $number);
                Db::update('shop_orders', $set + ['updated_at' => Util::now()], 'id = ?', [$rowId]);
                return Db::one('SELECT * FROM shop_orders WHERE id = ?', [$rowId]);
            });
        } catch (\PDOException $e) {
            $row = self::row($orderRef, $lineRef);           // a parallel retry claimed this line first
            if (!$row) {
                throw $e;
            }
        } catch (ApiError $e) {
            return ['line_id' => $lineRef, 'status' => 'error', 'message' => $e->getMessage()];   // nothing recorded: the next retry tries again
        }
        return self::result($row);
    }

    private static function work(array $spec, int $customerId, array $product, string $number): array
    {
        $pid = (int) $product['id'];
        $ref = 'WooCommerce order #' . $number;
        $opt = ['actor' => 'shop', 'order' => $number, 'notes' => $ref];
        switch ($spec['action']) {
            case 'trial':
                try {
                    [$lic, $key] = LicenseService::create($customerId, $pid, 'trial', $opt + ['trial_minutes' => $spec['minutes']], 0);
                } catch (ApiError $e) {
                    if ($e->codeName !== 'TRIAL_ALREADY_USED') {
                        throw $e;
                    }
                    return ['status' => 'refused', 'message' => 'This customer (same mobile number or e-mail) has already used the free trial.'];
                }
                break;
            case 'renew':
                $cur = Db::one("SELECT id FROM licenses WHERE customer_id = ? AND product_id = ? AND type = 'term' AND status IN ('active','suspended','expired') ORDER BY id DESC LIMIT 1", [$customerId, $pid]);
                if ($cur) {
                    $lic = LicenseService::renewLocked((int) $cur['id'], $spec['months'], 0, $ref, 'shop');
                    return ['status' => 'renewed', 'license_id' => (int) $lic['id'],
                        'message' => 'License ' . $lic['public_id'] . ' (key ending ' . $lic['key_hint'] . ') extended by ' . LicenseService::monthsLabel($spec['months']) . '. Keep using your current key.'];
                }
                [$lic, $key] = LicenseService::create($customerId, $pid, 'term', $opt + ['term_months' => $spec['months']], 0);   // nothing to renew: new license
                break;
            case 'term':
                [$lic, $key] = LicenseService::create($customerId, $pid, 'term', $opt + ['term_months' => $spec['months']], 0);
                break;
            default:
                [$lic, $key] = LicenseService::create($customerId, $pid, 'lifetime', $opt, 0);
        }
        return ['status' => 'issued', 'license_id' => (int) $lic['id'], 'key_enc' => Crypto::seal($key, 'shop-key'), 'message' => null];
    }

    /** Order paid again after a refund/cancellation (status changed back): lift the suspension the shop applied. */
    private static function reinstate(array $row, string $number): array
    {
        if (!in_array($row['status'], ['refunded', 'cancelled'], true) || !$row['license_id'] || str_starts_with((string) $row['action'], 'renew')) {
            return $row;
        }
        $lic = Db::one('SELECT * FROM licenses WHERE id = ?', [(int) $row['license_id']]);
        if ($lic && $lic['status'] === 'suspended') {
            try {
                LicenseService::setStatus((int) $lic['id'], 'active', 0, 'WooCommerce order #' . $number . ' paid again', 'shop');
            } catch (ApiError) {
                return $row;                                    // e.g. period already over: leave it for a person
            }
        }
        Db::update('shop_orders', ['status' => 'issued', 'message' => null, 'updated_at' => Util::now()], 'id = ?', [(int) $row['id']]);
        return Db::one('SELECT * FROM shop_orders WHERE id = ?', [(int) $row['id']]);
    }

    private static function result(array $row): array
    {
        $lic = $row['license_id'] ? Db::one('SELECT * FROM licenses WHERE id = ?', [(int) $row['license_id']]) : null;
        $r = ['line_id' => $row['line_ref'], 'status' => $row['status'], 'message' => $row['message']];
        if ($lic) {
            $r += ['license_id' => $lic['public_id'], 'key_hint' => $lic['key_hint'], 'type' => $lic['type'], 'period' => LicenseService::periodLabel($lic),
                'license_status' => $lic['status'], 'expires_at' => (int) ($lic['type'] === 'trial' ? $lic['trial_expires_at'] : $lic['expires_at']),
                'max_devices' => (int) $lic['max_devices']];
            if ($row['status'] === 'issued') {
                $key = Crypto::open($row['key_enc'], 'shop-key');
                $r['key'] = $key;                               // null after 30 days: the shop already has it stored
            }
        }
        return $r;
    }

    // ------------------------------------------------------------------ input helpers

    private static function row(string $orderRef, string $lineRef): ?array
    {
        return Db::one('SELECT * FROM shop_orders WHERE source = ? AND order_ref = ? AND line_ref = ?', [self::SOURCE, $orderRef, $lineRef]);
    }

    private static function order(array $in): array
    {
        $o = is_array($in['order'] ?? null) ? $in['order'] : [];
        $ref = self::token((string) ($o['id'] ?? ''), 40, 'order id');
        $num = trim((string) ($o['number'] ?? '')) !== '' ? self::token((string) $o['number'], 40, 'order number') : $ref;
        return [$ref, $num];
    }

    private static function token(string $v, int $max, string $what): string
    {
        $v = trim($v);
        if ($v === '' || strlen($v) > $max || !preg_match('/^[A-Za-z0-9_.#\/-]+$/', $v)) {
            throw new ApiError('VALIDATION', 'Invalid ' . $what . '.');
        }
        return $v;
    }

    private static function product(array $in): array
    {
        $code = strtoupper(trim((string) ($in['product'] ?? '')));
        $p = $code !== '' ? Db::one('SELECT * FROM products WHERE code = ?', [$code]) : Db::one("SELECT * FROM products WHERE status = 'active' ORDER BY id LIMIT 1");
        if (!$p || $p['status'] !== 'active') {
            throw new ApiError('VALIDATION', 'Unknown or inactive product code "' . $code . '". Check the product code in the plugin settings.');
        }
        return $p;
    }

    /** lifetime | term:N | renew:N | trial:MINUTES */
    public static function spec(string $s, array $product): array
    {
        $s = strtolower(trim($s));
        if ($s === 'lifetime') {
            return ['action' => 'lifetime', 'label' => 'lifetime'];
        }
        if (preg_match('/^(term|renew):(\d{1,2})$/', $s, $m) && in_array((int) $m[2], LicenseService::TERM_MONTHS, true)) {
            return ['action' => $m[1], 'months' => (int) $m[2], 'label' => $m[1] . ':' . (int) $m[2]];
        }
        if (preg_match('/^trial:(\d{1,6})$/', $s, $m)) {
            if (!in_array((int) $m[1], array_map('intval', explode(',', (string) $product['trial_options'])), true)) {
                throw new ApiError('VALIDATION', 'That trial duration is not enabled for this product on the license server.');
            }
            return ['action' => 'trial', 'minutes' => (int) $m[1], 'label' => 'trial:' . (int) $m[1]];
        }
        throw new ApiError('VALIDATION', 'Unknown license type "' . $s . '" on an order item.');
    }

    /** Find the customer by e-mail, then mobile; create one if new. Existing details are only filled in, never overwritten. */
    private static function customer(array $c, string $number): int
    {
        $str = fn(string $k, int $max) => mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) ($c[$k] ?? '')) ?? ''), 0, $max);
        $email = Util::normEmail($str('email', 190));
        if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $email = null;
        }
        $mobileRaw = $str('mobile', 32);
        $mobile = Util::normMobile($mobileRaw);
        if ($email === null && ($mobile === null || strlen($mobile) < 6)) {
            throw new ApiError('VALIDATION', 'The order needs the customer\'s e-mail address or mobile number.');
        }
        $name = $str('name', 160) ?: ($email ?? $mobileRaw);
        $pharmacy = $str('pharmacy', 190) ?: $name;
        $found = $email !== null ? Db::one('SELECT * FROM customers WHERE email_norm = ? ORDER BY id LIMIT 1', [$email]) : null;
        $found ??= $mobile !== null ? Db::one('SELECT * FROM customers WHERE mobile_norm = ? ORDER BY id LIMIT 1', [$mobile]) : null;
        $now = Util::now();
        if ($found) {
            $set = [];
            foreach (['mobile' => $mobileRaw ?: null, 'mobile_norm' => $mobile, 'email' => $email, 'email_norm' => $email, 'address' => $str('address', 500) ?: null, 'district' => $str('district', 80) ?: null] as $k => $v) {
                if ($v !== null && ($found[$k] === null || $found[$k] === '')) {
                    $set[$k] = $v;
                }
            }
            if ($found['pharmacy_name'] === '(not provided yet)') {
                $set['pharmacy_name'] = $pharmacy;
            }
            if ($set) {
                Db::update('customers', $set + ['updated_at' => $now], 'id = ?', [(int) $found['id']]);
            }
            return (int) $found['id'];
        }
        $id = Db::insert('customers', ['name' => $name, 'pharmacy_name' => $pharmacy, 'mobile' => $mobileRaw ?: null, 'mobile_norm' => $mobile, 'email' => $email, 'email_norm' => $email,
            'address' => $str('address', 500) ?: null, 'district' => $str('district', 80) ?: null, 'notes' => 'Created from WooCommerce order #' . $number . '.',
            'created_at' => $now, 'updated_at' => $now]);
        Util::event('shop', 'woocommerce', null, $id, 'customer.created', ['order' => $number]);
        return $id;
    }

    // ------------------------------------------------------------------ misc

    /** Cron: forget encrypted keys after 30 days (the shop has stored them by then). */
    public static function purgeOldKeys(): int
    {
        return Db::q('UPDATE shop_orders SET key_enc = NULL WHERE key_enc IS NOT NULL AND created_at < ?', [Util::now() - self::KEEP_KEYS_DAYS * 86400])->rowCount();
    }

    private static function isHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443
            || (Config::get('trust_proxy_https', false) && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
    }

    private static function log(string $event, string $result): void
    {
        try {
            Db::insert('api_log', ['at' => Util::now(), 'endpoint' => substr('shop:' . ($event ?: '?'), 0, 48), 'result' => substr($result, 0, 40), 'ip' => Util::ip(), 'request_id' => Util::requestId()]);
        } catch (\Throwable) {
        }
    }
}
