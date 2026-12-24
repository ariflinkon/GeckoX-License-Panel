<?php
/**
 * geckox.net store connection (Store API v1 + outgoing webhooks).
 *
 * The geckox.net website (customer accounts, checkout, customer portal) talks to this panel server-to-server:
 *
 *   GET  /api/store/v1/ping                                     connection test
 *   GET  /api/store/v1/catalog                                  products, license options and plans to sell
 *   PUT  /api/store/v1/customers/{external_id}                  create or update the customer behind a store account
 *   GET  /api/store/v1/customers/{external_id}                  profile + every license with devices (customer portal)
 *   POST /api/store/v1/orders                                   deliver a paid order: licenses / subscriptions / renewals / trial upgrades
 *   GET  /api/store/v1/orders/{order_id}                        what was delivered for an order (reconciliation, lost keys)
 *   POST /api/store/v1/orders/{order_id}/reverse                refund or cancellation
 *   GET  /api/store/v1/licenses/{public_id}?customer=ID         one license (portal detail page)
 *   POST /api/store/v1/licenses/{public_id}/reset-key           customer lost the key: issue a new one, old one stops
 *   POST /api/store/v1/licenses/{public_id}/devices                a phone or desktop app takes a slot of the plan
 *   POST /api/store/v1/licenses/{public_id}/devices/{id}/sign-out  the app signed out by itself: slot free, not counted as a release
 *   POST /api/store/v1/licenses/{public_id}/devices/{id}/release   customer frees a device slot (limited per 30 days)
 *
 * Every request is signed with an API key created in Admin → System → geckox.net Store API:
 *   X-GX-Key: key id      X-GX-Timestamp: unix seconds      X-GX-Nonce: 16-64 random characters
 *   X-GX-Signature: hex HMAC-SHA256(secret, METHOD \n PATH?QUERY \n TIMESTAMP \n NONCE \n hex SHA-256(raw body))
 * A nonce is accepted once (replay protection) and the timestamp must be within 5 minutes.
 *
 * Events the store cares about (license created, renewed, suspended, device activated…) are queued in
 * webhook_outbox and POSTed to the store's webhook URL, signed with the webhook secret. Delivery is retried
 * with back-off by the cron job and attempted right after the request that caused it.
 *
 * Full contract with examples: docs/store-api.md.
 */
declare(strict_types=1);

namespace GeckoX;

final class Store
{
    public const PREFIX = '/api/store/v1';
    public const SOURCE = 'geckox';
    private const SKEW = 300;
    private const MAX_BODY = 131072;
    private const KEEP_KEYS_DAYS = 30;
    /** Platforms an app of an online tool can register from. */
    public const PLATFORMS = ['android' => 'Android', 'ios' => 'iOS', 'windows' => 'Windows', 'macos' => 'macOS'];
    /** Entitlement that limits a group of platforms, counted together. */
    private const DEVICE_GROUPS = ['max_mobile_devices' => ['android', 'ios'], 'max_desktop_devices' => ['windows', 'macos']];
    /** Webhook retry delays in seconds after attempt 1, 2, 3… */
    private const BACKOFF = [60, 300, 900, 3600, 10800, 21600, 43200, 86400];

    /** Event names (from Util::event) that are sent to the store, for store customers only. */
    public const WEBHOOK_EVENTS = [
        'license.created', 'trial.created', 'subscription.created', 'subscription.period_added', 'subscription.refunded', 'subscription.plan_changed',
        'license.status', 'license.expired', 'trial.expired', 'trial.converted', 'trial.extended', 'license.renewed', 'license.key_replaced',
        'license.made_lifetime', 'license.deleted', 'license.moved', 'license.policy_changed', 'device.activated', 'device.reactivated',
        'device.deactivated', 'device.reset', 'installation.activated', 'installation.deactivated',
    ];

    private static ?bool $ready = null;
    private static bool $queued = false;
    private static ?array $client = null;

    /** True once the 2.0 database update (api_clients, webhook_outbox, customers.external_ref) is applied. */
    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = !in_array('2026_11_29_010_store_and_security', Migrator::pending(), true);
            } catch (\Throwable) {
                self::$ready = false;
            }
        }

        return self::$ready;
    }

    // ================================================================== request handling

    public static function handle(string $method, string $path): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        $route = substr($path, strlen(self::PREFIX)) ?: '/';
        try {
            if (!self::ready()) {
                throw new ApiError('NOT_CONFIGURED', 'The license server database needs its 2.0 update (Admin → Database Updates).', 503);
            }
            if (Config::get('require_https', true) && !LicenseV2::isHttps()) {
                throw new ApiError('HTTPS_REQUIRED', 'HTTPS is required.', 403);
            }
            if (!Util::rateLimit('api:store:ip:' . Util::ip(), 3000, 3600)) {
                throw new ApiError('RATE_LIMITED', 'Too many requests. Please wait and try again.', 429);
            }
            $raw = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
            if (strlen($raw) > self::MAX_BODY) {
                throw new ApiError('VALIDATION', 'Request too large.', 413);
            }
            self::$client = self::authenticate($method, (string) ($_SERVER['REQUEST_URI'] ?? $path), $raw);
            $in = [];
            if ($raw !== '') {
                $in = json_decode($raw, true, 16);
                if (!is_array($in)) {
                    throw new ApiError('VALIDATION', 'Request body must be a JSON object.');
                }
            }
            $seg = array_values(array_filter(explode('/', $route), 'strlen'));
            $out = match (true) {
                $method === 'GET' && $seg === ['ping'] => ['pong' => true, 'server_time' => Util::now(), 'client' => self::$client['name']],
                $method === 'GET' && $seg === ['catalog'] => self::catalog(),
                $method === 'PUT' && count($seg) === 2 && $seg[0] === 'products' => self::upsertProduct($seg[1], $in),
                $method === 'PUT' && count($seg) === 2 && $seg[0] === 'customers' => ['customer' => self::customerOut(self::upsertCustomer($seg[1], $in, true))],
                $method === 'GET' && count($seg) === 2 && $seg[0] === 'customers' => self::customerWithLicenses($seg[1]),
                $method === 'POST' && $seg === ['orders'] => self::order($in),
                $method === 'GET' && count($seg) === 2 && $seg[0] === 'orders' => self::orderStatus($seg[1]),
                $method === 'POST' && count($seg) === 3 && $seg[0] === 'orders' && $seg[2] === 'reverse' => self::reverse($seg[1], $in),
                $method === 'GET' && count($seg) === 2 && $seg[0] === 'licenses' => ['license' => self::licenseOut(self::ownedLicense($seg[1], Http::get('customer')), true)],
                $method === 'POST' && count($seg) === 3 && $seg[0] === 'licenses' && $seg[2] === 'reset-key' => self::resetKey($seg[1], $in),
                $method === 'POST' && count($seg) === 3 && $seg[0] === 'licenses' && $seg[2] === 'devices' => self::registerDevice($seg[1], $in),
                $method === 'POST' && count($seg) === 5 && $seg[0] === 'licenses' && $seg[2] === 'devices' && $seg[4] === 'sign-out' => self::signOutDevice($seg[1], (int) $seg[3], $in),
                $method === 'POST' && count($seg) === 5 && $seg[0] === 'licenses' && $seg[2] === 'devices' && $seg[4] === 'release' => self::releaseDevice($seg[1], (int) $seg[3], $in),
                default => throw new ApiError('NOT_FOUND', 'Unknown endpoint.', 404),
            };
            self::log($method . ' ' . ($seg[0] ?? ''), 'ok');
            echo json_encode(['ok' => true, 'request_id' => Util::requestId()] + $out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (ApiError $e) {
            self::log($method . ' ' . ($seg[0] ?? ''), $e->codeName);
            http_response_code($e->http);
            echo json_encode(['ok' => false, 'error' => ['code' => $e->codeName, 'message' => $e->getMessage()] + $e->extra, 'request_id' => Util::requestId()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            error_log('[store ' . Util::requestId() . '] ' . $e);
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => ['code' => 'SERVER_ERROR', 'message' => 'The license server had a problem. Retry with the same order id; delivery is idempotent.'], 'request_id' => Util::requestId()]);
        }
    }

    /** Check key, IP allow-list, timestamp, one-time nonce and signature. Returns the api_clients row. */
    private static function authenticate(string $method, string $uri, string $raw): array
    {
        $kid = (string) ($_SERVER['HTTP_X_GX_KEY'] ?? '');
        $ts = (string) ($_SERVER['HTTP_X_GX_TIMESTAMP'] ?? '');
        $nonce = (string) ($_SERVER['HTTP_X_GX_NONCE'] ?? '');
        $sig = strtolower((string) ($_SERVER['HTTP_X_GX_SIGNATURE'] ?? ''));
        if (!preg_match('/^gxk_[A-Za-z0-9]{8,40}$/', $kid) || !preg_match('/^[A-Za-z0-9_-]{16,64}$/', $nonce) || !preg_match('/^[0-9a-f]{64}$/', $sig)) {
            throw new ApiError('UNAUTHORIZED', 'Missing or malformed X-GX-Key, X-GX-Nonce or X-GX-Signature header.', 401);
        }
        if (!ctype_digit($ts) || abs(Util::now() - (int) $ts) > self::SKEW) {
            throw new ApiError('BAD_TIMESTAMP', 'X-GX-Timestamp is more than 5 minutes away from the license server time.', 401);
        }
        $c = Db::one("SELECT * FROM api_clients WHERE key_id = ? AND status = 'active'", [$kid]);
        $secret = $c ? Crypto::open($c['secret_enc'], 'api-client') : null;
        $expected = $secret === null ? str_repeat('0', 64) : hash_hmac('sha256', strtoupper($method) . "\n" . $uri . "\n" . $ts . "\n" . $nonce . "\n" . hash('sha256', $raw), $secret);
        if ($secret === null || !hash_equals($expected, $sig)) {
            if (!Util::rateLimit('api:store:badsig:' . Util::ip(), 20, 3600)) {
                Util::security('critical', 'store.signature_flood', ['key' => substr($kid, 0, 40)]);
            } else {
                Util::security('warning', 'store.bad_signature', ['key' => substr($kid, 0, 40)]);
            }
            throw new ApiError('UNAUTHORIZED', 'Signature check failed.', 401);
        }
        $ips = array_filter(array_map('trim', explode(',', (string) ($c['allowed_ips'] ?? ''))));
        if ($ips && !in_array(Util::ip(), $ips, true)) {
            Util::security('warning', 'store.ip_refused', ['key' => $kid, 'ip' => Util::ip()]);
            throw new ApiError('FORBIDDEN', 'This API key may not be used from ' . Util::ip() . '.', 403);
        }
        if (!Util::rateLimit('api:store:key:' . $c['id'], 6000, 3600)) {
            throw new ApiError('RATE_LIMITED', 'Too many requests for this API key.', 429);
        }
        try {
            Db::insert('api_nonces', ['nonce' => $nonce, 'client_id' => (int) $c['id'], 'expires_at' => Util::now() + 2 * self::SKEW]);
        } catch (\PDOException) {
            Util::security('warning', 'store.replay', ['key' => $kid]);
            throw new ApiError('REPLAY', 'This nonce was already used. Send every request with a new X-GX-Nonce.', 401);
        }
        Db::update('api_clients', ['last_used_at' => Util::now(), 'last_ip' => Util::ip()], 'id = ?', [(int) $c['id']]);

        return $c;
    }

    // ================================================================== catalog

    private static function catalog(): array
    {
        $products = [];
        foreach (Db::all("SELECT * FROM products WHERE status = 'active' ORDER BY id") as $p) {
            $isServer = Catalog::isServer($p);
            $row = [
                'code' => $p['code'], 'name' => $p['name'], 'version' => $p['version'],
                'categories' => Catalog::categoriesOf($p), 'kind' => $isServer ? 'subscription' : 'device',
                'download_url' => $p['download_url'] ?? null,
            ];
            if ($isServer) {
                $row['hosting'] = Catalog::hosting($p);
                $row['plans'] = array_map(fn ($pl) => [
                    'code' => $pl['code'], 'name' => $pl['name'], 'billing_months' => (int) $pl['billing_months'], 'trial_days' => (int) $pl['trial_days'],
                    'grace_days' => (int) $pl['grace_days'], 'max_installations' => (int) $pl['max_installations'],
                    'entitlements' => json_decode((string) $pl['entitlements'], true) ?: new \stdClass(),
                ], Subscriptions::plans((int) $p['id']));
            } else {
                $row['max_devices'] = (int) $p['default_max_devices'];
                $row['license_options'] = array_merge(['lifetime'], array_map(fn ($m) => 'term:' . $m, LicenseService::TERM_MONTHS),
                    array_map(fn ($m) => 'trial:' . (int) $m, array_filter(explode(',', (string) $p['trial_options']))));
                $row['term_months'] = ['min' => 1, 'max' => LicenseService::MAX_TERM_MONTHS];   // any whole number of months in this range is accepted, not only the presets
            }
            $products[] = $row;
        }

        return ['products' => $products];
    }

    /**
     * PUT /products/{code}: a product made on geckox.net appears here too. A new code creates the product with the panel's
     * defaults (trial lengths, devices, offline days); an existing one only gets its name, description, version,
     * download link and status updated, so policies set in this panel are never overwritten from the website.
     */
    private static function upsertProduct(string $code, array $in): array
    {
        $category = (string) ($in['category'] ?? '');
        if (!Catalog::valid($category)) {
            throw new ApiError('VALIDATION', 'category must be one of: ' . implode(', ', array_keys(Catalog::CATEGORIES)) . '.');
        }
        $device = Catalog::isDeviceCategory($category);
        $code = $device ? strtoupper($code) : $code;
        if (!preg_match($device ? '/^[A-Z0-9]{2,16}$/' : '/^[A-Za-z0-9-]{2,16}$/', $code)) {
            throw new ApiError('VALIDATION', 'Product code: letters and digits only, 2–16 characters' . ($device ? '' : ' (and -)') . '.');
        }
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 160) {
            throw new ApiError('VALIDATION', 'name is required (up to 160 characters).');
        }
        $download = isset($in['download_url']) && $in['download_url'] !== '' ? (string) $in['download_url'] : null;
        if ($download !== null && !preg_match('#^https://#i', $download)) {
            throw new ApiError('VALIDATION', 'download_url must start with https://.');
        }
        $row = ['name' => $name, 'description' => mb_substr(trim((string) ($in['description'] ?? '')), 0, 2000) ?: null,
            'status' => ($in['active'] ?? true) ? 'active' : 'retired', 'updated_at' => Util::now()];
        if (isset($in['version']) && preg_match('/^[0-9A-Za-z.\-]{1,20}$/', (string) $in['version'])) {
            $row['version'] = (string) $in['version'];
        }
        if (Catalog::platformsReady() && $device) {
            $row['download_url'] = $download;
        }

        $prev = Db::one('SELECT * FROM products WHERE code = ?', [$code]);
        if ($prev && !empty($in['create_only'])) {
            throw new ApiError('CONFLICT', 'Another product already uses the code ' . $code . '.', 409);
        }
        if ($prev) {
            Db::update('products', $row, 'id = ?', [(int) $prev['id']]);
            Util::event('store', self::SOURCE, null, null, 'product.updated', ['product' => $code, 'via' => 'website']);
            $created = false;
        } else {
            $hasV2 = !in_array('2026_11_10_001_products_release_info', Migrator::pending(), true);
            if (!$device && !$hasV2) {
                throw new ApiError('NOT_CONFIGURED', 'Run Admin → Database Updates before adding cloud or self-hosted products.', 503);
            }
            $prefix = self::keyPrefix($code);
            $new = $row + ['code' => $code, 'key_prefix' => $prefix, 'version' => $row['version'] ?? '1.0.0', 'policy_version' => 1, 'created_at' => Util::now()];
            if ($hasV2) {
                $new['kind'] = $device ? 'device' : 'installation';
            }
            if (Catalog::ready()) {
                $hosting = (string) ($in['hosting'] ?? $category);
                $new['hosting'] = $device ? null : (isset(Catalog::HOSTING[$hosting]) ? $hosting : $category);
            }
            if (Catalog::platformsReady()) {
                $new['platform'] = $device ? $category : null;
            }
            if (!$device) {
                $new['trial_options'] = '1440,4320,10080,20160';
            }
            Db::insert('products', $new);
            Util::event('store', self::SOURCE, null, null, 'product.created', ['product' => $code, 'category' => $category, 'via' => 'website']);
            $created = true;
        }
        $p = Db::one('SELECT * FROM products WHERE code = ?', [$code]);

        return ['created' => $created, 'product' => ['code' => $p['code'], 'name' => $p['name'], 'status' => $p['status'],
            'kind' => Catalog::isServer($p) ? 'subscription' : 'device', 'categories' => Catalog::categoriesOf($p)]];
    }

    /** A free license-key prefix made from the code: PSEM → PSEM, GECKOXPOS → GECKOXPO, then GECKOXP2… when taken. */
    private static function keyPrefix(string $code): string
    {
        $base = substr(preg_replace('/[^A-Z0-9]/', '', strtoupper($code)) ?: 'GX', 0, 8);
        $base = strlen($base) < 2 ? $base . 'X' : $base;
        for ($i = 0; $i < 100; $i++) {
            $try = $i === 0 ? $base : substr($base, 0, 8 - strlen((string) ($i + 1))) . ($i + 1);
            if (!Db::one('SELECT id FROM products WHERE key_prefix = ?', [$try])) {
                return $try;
            }
        }
        throw new ApiError('VALIDATION', 'Could not find a free key prefix for ' . $code . '.');
    }

    // ================================================================== customers

    /** external_id: the customer's account id on geckox.net (letters, digits, - _ . up to 64). */
    private static function externalId(string $v): string
    {
        $v = trim(rawurldecode($v));
        if (!preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $v)) {
            throw new ApiError('VALIDATION', 'Invalid customer external_id.');
        }

        return $v;
    }

    public static function findCustomer(string $externalId): ?array
    {
        return Db::one('SELECT * FROM customers WHERE external_ref = ?', [self::SOURCE . ':' . self::externalId($externalId)]);
    }

    /**
     * Create or update the customer for a store account. A store customer is linked to an existing panel
     * customer only by e-mail AND only when the store says the e-mail is verified (never by mobile number:
     * anyone can type someone else's number and would then see that person's licenses).
     */
    private static function upsertCustomer(string $externalId, array $c, bool $overwrite): array
    {
        $ext = self::SOURCE . ':' . self::externalId($externalId);
        $overwrite = $overwrite || ($c['overwrite'] ?? false) === true;          // an order may also carry the corrected profile
        $str = fn (string $k, int $max) => mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) ($c[$k] ?? '')) ?? ''), 0, $max);
        $email = Util::normEmail($str('email', 190));
        if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ApiError('VALIDATION', 'Invalid customer e-mail.');
        }
        $mobileRaw = $str('mobile', 32);
        $fields = array_filter([
            'name' => $str('name', 160), 'pharmacy_name' => $str('business', 190), 'mobile' => $mobileRaw, 'mobile_norm' => Util::normMobile($mobileRaw),
            'email' => $email, 'email_norm' => $email, 'address' => $str('address', 500), 'district' => $str('district', 80),
        ], fn ($v) => $v !== null && $v !== '');
        $now = Util::now();
        $found = Db::one('SELECT * FROM customers WHERE external_ref = ?', [$ext]);
        if (!$found && $email !== null && ($c['email_verified'] ?? false) === true) {
            $found = Db::one('SELECT * FROM customers WHERE email_norm = ? AND external_ref IS NULL ORDER BY id LIMIT 1', [$email]);
            if ($found) {
                Db::update('customers', ['external_ref' => $ext, 'updated_at' => $now], 'id = ?', [(int) $found['id']]);
                Util::event('store', self::SOURCE, null, (int) $found['id'], 'customer.linked', ['external_id' => $externalId]);
            }
        }
        if ($found) {
            $set = [];
            foreach ($fields as $k => $v) {
                $fix = ($k === 'name' && self::nameLooksWrong($found, $fields)) || ($k === 'pharmacy_name' && self::businessLooksCopied($found, $fields));
                if (($overwrite || $fix || $found[$k] === null || $found[$k] === '') && (string) $found[$k] !== (string) $v) {
                    $set[$k] = $v;
                }
            }
            if ($set) {
                Db::update('customers', $set + ['updated_at' => $now], 'id = ?', [(int) $found['id']]);
                Util::event('store', self::SOURCE, null, (int) $found['id'], 'customer.updated', ['fields' => implode(',', array_keys($set))]);
            }

            return Db::one('SELECT * FROM customers WHERE id = ?', [(int) $found['id']]);
        }
        if (!isset($fields['name'])) {
            $fields['name'] = $email ?? ($mobileRaw ?: 'geckox.net customer ' . $externalId);
        }
        $fields['pharmacy_name'] ??= $fields['name'];
        $id = Db::insert('customers', $fields + ['external_ref' => $ext, 'notes' => 'Created from geckox.net account ' . $externalId . '.', 'created_at' => $now, 'updated_at' => $now]);
        Util::event('store', self::SOURCE, null, $id, 'customer.created', ['external_id' => $externalId]);

        return Db::one('SELECT * FROM customers WHERE id = ?', [$id]);
    }

    /**
     * The stored personal name is a stand-in that a real one from geckox.net may replace even when the caller does not
     * ask to overwrite (orders): the e-mail or mobile used because no name was sent, the "geckox.net customer N"
     * placeholder, or the business name copied into the name field while geckox.net now sends a different personal name.
     */
    public static function nameLooksWrong(array $found, array $incoming = []): bool
    {
        $name = mb_strtolower(trim((string) $found['name']));
        if ($name === '' || str_starts_with($name, 'geckox.net customer ') || $name === mb_strtolower(trim((string) $found['email']))
            || $name === mb_strtolower(trim((string) $found['mobile'])) || filter_var($name, FILTER_VALIDATE_EMAIL)) {
            return true;
        }
        $new = mb_strtolower(trim((string) ($incoming['name'] ?? '')));
        $biz = mb_strtolower(trim((string) ($incoming['pharmacy_name'] ?? $found['pharmacy_name'])));

        return $new !== '' && $name === mb_strtolower(trim((string) $found['pharmacy_name'])) && $new !== $name && $new !== $biz;
    }

    /** The business name is only a copy of the personal name (no business was sent at sign-up) and a real one arrives now. */
    private static function businessLooksCopied(array $found, array $incoming): bool
    {
        $biz = mb_strtolower(trim((string) $found['pharmacy_name']));
        $new = mb_strtolower(trim((string) ($incoming['pharmacy_name'] ?? '')));

        return $new !== '' && $new !== $biz && ($biz === '' || $biz === '(not provided yet)' || $biz === mb_strtolower(trim((string) $found['name'])));
    }

    private static function customerOut(array $c): array
    {
        return ['external_id' => substr((string) $c['external_ref'], strlen(self::SOURCE) + 1), 'name' => $c['name'], 'business' => $c['pharmacy_name'],
            'email' => $c['email'], 'mobile' => $c['mobile'], 'district' => $c['district'], 'created_at' => (int) $c['created_at']];
    }

    private static function customerWithLicenses(string $externalId): array
    {
        $c = self::findCustomer($externalId) ?? throw new ApiError('NOT_FOUND', 'No customer with that external_id.', 404);
        $lics = Db::all('SELECT * FROM licenses WHERE customer_id = ? ORDER BY id DESC', [(int) $c['id']]);

        return ['customer' => self::customerOut($c), 'licenses' => array_map(fn ($l) => self::licenseOut($l, true), $lics)];
    }

    // ================================================================== licenses (portal)

    private static function ownedLicense(string $publicId, string $externalId): array
    {
        $c = self::findCustomer($externalId) ?? throw new ApiError('NOT_FOUND', 'No customer with that external_id.', 404);
        $l = Db::one('SELECT * FROM licenses WHERE public_id = ? AND customer_id = ?', [strtoupper(trim($publicId)), (int) $c['id']]);

        return $l ?? throw new ApiError('NOT_FOUND', 'License not found for this customer.', 404);
    }

    /** What the store may show a customer. Never the key itself (only its last 4 characters). */
    public static function licenseOut(array $l, bool $withDevices = false): array
    {
        $p = Catalog::find((int) $l['product_id']) ?? [];
        $out = [
            'license_id' => $l['public_id'], 'product' => $p['code'] ?? null, 'product_name' => $p['name'] ?? null,
            'category' => $p ? Catalog::licenseCategory($l, $p) : null, 'type' => $l['type'], 'period' => LicenseService::periodLabel($l),
            'status' => $l['status'], 'key_hint' => $l['key_hint'], 'max_devices' => (int) $l['max_devices'],
            'created_at' => (int) $l['created_at'], 'activated_at' => (int) $l['activated_at'], 'download_url' => $p['download_url'] ?? null,
        ];
        if ($l['type'] === 'trial') {
            $out['expires_at'] = (int) $l['trial_expires_at'] ?: null;
            $out['trial_minutes'] = (int) $l['trial_minutes'];
            if (!empty($l['plan_id'])) {                                       // a server trial runs with the limits of one plan
                $plan = Db::one('SELECT code, name, entitlements FROM plans WHERE id = ?', [(int) $l['plan_id']]);
                $out['plan'] = self::planOut($plan);
                $out['hosting'] = $l['hosting'] ?? null;
            }
        } elseif ($l['type'] === 'term') {
            $out['expires_at'] = (int) $l['expires_at'] ?: null;            // null: the period starts at first activation
            $out['term_months'] = (int) $l['term_months'];
        } elseif ($l['type'] === 'subscription') {
            $cur = Subscriptions::current((int) $l['id']);
            $plan = !empty($l['plan_id']) ? Db::one('SELECT code, name, entitlements FROM plans WHERE id = ?', [(int) $l['plan_id']]) : null;
            $out['plan'] = self::planOut($plan);
            $out['expires_at'] = $cur ? (int) $cur['period_end'] : null;
            $out['grace_until'] = $cur ? (int) $cur['grace_until'] : null;
            $out['hosting'] = $l['hosting'] ?? null;
        } else {
            $out['expires_at'] = null;
        }
        if ($withDevices) {
            $out['devices'] = array_map(fn ($d) => [
                'id' => (int) $d['id'], 'name' => $d['device_name'] ?: ($d['domain'] ?? null), 'app_version' => $d['app_version'],
                'status' => $d['status'], 'registered_at' => (int) $d['registered_at'], 'last_seen_at' => (int) $d['last_verified_at'],
                'platform' => $d['platform'] ?? null,
            ], Db::all('SELECT * FROM devices WHERE license_id = ? ORDER BY status, id DESC LIMIT 50', [(int) $l['id']]));
            $out['active_devices'] = count(array_filter($out['devices'], fn ($d) => $d['status'] === 'active'));
        }

        return $out;
    }

    private static function resetKey(string $publicId, array $in): array
    {
        $l = self::ownedLicense($publicId, (string) ($in['customer'] ?? ''));
        if (!in_array($l['status'], ['active', 'suspended'], true)) {
            throw new ApiError('VALIDATION', 'Only active or suspended licenses can get a new key.');
        }
        if (!Util::rateLimit('store:rekey:' . $l['id'], 3, 86400)) {
            throw new ApiError('RATE_LIMITED', 'A new key was already issued for this license today. Contact support.', 429);
        }
        $key = LicenseService::replaceKey((int) $l['id'], 0, 'Customer asked for a new key on geckox.net');

        return ['license' => self::licenseOut(Db::one('SELECT * FROM licenses WHERE id = ?', [(int) $l['id']])), 'key' => $key];
    }

    /** The plan of a license, with what it allows. An empty list of limits stays an object in JSON. */
    private static function planOut(?array $plan): ?array
    {
        return $plan ? ['code' => $plan['code'], 'name' => $plan['name'], 'entitlements' => json_decode((string) $plan['entitlements'], true) ?: new \stdClass()] : null;
    }

    /**
     * A phone or desktop app of an online tool takes a slot. The plan decides: `platforms` lists where it may run, and
     * phones and computers have their own limits. The same key again keeps its slot, so a retry is safe.
     */
    private static function registerDevice(string $publicId, array $in): array
    {
        $lic = self::ownedLicense($publicId, (string) ($in['customer'] ?? ''));
        if (in_array('2026_12_22_014_sitelog_product_and_plans', Migrator::pending(), true)) {
            throw new ApiError('NOT_CONFIGURED', 'Run Admin → Database Updates before apps can register.', 503);
        }
        $platform = (string) ($in['platform'] ?? '');
        if (!isset(self::PLATFORMS[$platform])) {
            throw new ApiError('VALIDATION', 'platform must be one of: ' . implode(', ', array_keys(self::PLATFORMS)) . '.');
        }
        $pub = Crypto::b64uDecode((string) ($in['public_key'] ?? ''));
        if ($pub === false || strlen($pub) !== 64 || openssl_pkey_get_public(Crypto::publicPemFromRaw($pub)) === false) {
            throw new ApiError('VALIDATION', 'public_key must be a P-256 public key (base64url of X and Y).');
        }
        $deviceId = Crypto::deviceIdFromKey($pub);
        if (!hash_equals($deviceId, strtoupper((string) ($in['device_id'] ?? '')))) {
            throw new ApiError('VALIDATION', 'device_id does not belong to this public_key.');
        }
        $clean = fn (string $k, int $max) => mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) ($in[$k] ?? '')) ?? ''), 0, $max);

        $id = Db::tx(function () use ($lic, $platform, $pub, $deviceId, $clean): int {
            $lic = Db::lockRow('licenses', (int) $lic['id']);                    // two apps can never take the last slot together
            self::assertRunning($lic);
            $plan = !empty($lic['plan_id']) ? Db::one('SELECT * FROM plans WHERE id = ?', [(int) $lic['plan_id']]) : null;
            $ent = $plan ? (json_decode((string) $plan['entitlements'], true) ?: []) : [];
            if (!in_array($platform, (array) ($ent['platforms'] ?? []), true)) {
                throw new ApiError('PLATFORM_NOT_ALLOWED', 'This plan does not include the ' . self::PLATFORMS[$platform] . ' app.', 403, ['platform' => $platform]);
            }
            $now = Util::now();
            $seen = ['device_name' => $clean('name', 120) ?: self::PLATFORMS[$platform], 'app_version' => $clean('app_version', 20), 'last_verified_at' => $now];
            $row = Db::one('SELECT * FROM devices WHERE license_id = ? AND device_id = ?', [(int) $lic['id'], $deviceId]);
            if ($row && $row['status'] === 'active') {
                if ($row['platform'] !== $platform) {
                    throw new ApiError('VALIDATION', 'This device is registered with another platform.');
                }
                Db::update('devices', $seen, 'id = ?', [(int) $row['id']]);

                return (int) $row['id'];
            }

            $other = Db::one('SELECT d.id, d.license_id, l.customer_id FROM devices d JOIN licenses l ON l.id = d.license_id WHERE d.product_id = ? AND d.active_slot = ?', [(int) $lic['product_id'], $deviceId]);
            if ($other && (int) $other['customer_id'] !== (int) $lic['customer_id']) {
                throw new ApiError('CONFLICT', 'This device key is in use on another license. The app must make a new key for this company.', 409);
            }
            $limitKey = in_array($platform, self::DEVICE_GROUPS['max_mobile_devices'], true) ? 'max_mobile_devices' : 'max_desktop_devices';
            $group = self::DEVICE_GROUPS[$limitKey];
            $limit = array_key_exists($limitKey, $ent) ? $ent[$limitKey] : 0;    // null = unlimited, missing = not allowed
            $used = (int) Db::val("SELECT COUNT(*) FROM devices WHERE license_id = ? AND status = 'active' AND platform IN (?, ?)", [(int) $lic['id'], ...$group]);
            if ($limit !== null && $used >= (int) $limit) {
                throw new ApiError('DEVICE_LIMIT_REACHED', 'All ' . ($limitKey === 'max_mobile_devices' ? 'phone' : 'computer') . ' slots of this plan are in use.', 403,
                    ['active_devices' => $used, 'max_devices' => (int) $limit, 'limit' => $limitKey]);
            }
            if ($other) {                                                        // the same customer's older license: the device moves
                Db::update('devices', ['status' => 'deactivated', 'active_slot' => null, 'deactivated_at' => $now, 'deactivated_reason' => 'Moved to ' . $lic['public_id']], 'id = ?', [(int) $other['id']]);
                Util::event('store', self::SOURCE, (int) $other['license_id'], (int) $lic['customer_id'], 'device.moved', ['to' => $lic['public_id']]);
            }
            $set = $seen + ['status' => 'active', 'active_slot' => $deviceId, 'public_key' => Crypto::b64u($pub), 'platform' => $platform,
                'registered_at' => $now, 'deactivated_at' => 0, 'deactivated_reason' => null];
            if ($row) {
                Db::update('devices', $set, 'id = ?', [(int) $row['id']]);
                $id = (int) $row['id'];
            } else {
                $id = Db::insert('devices', $set + ['license_id' => (int) $lic['id'], 'product_id' => (int) $lic['product_id'], 'device_id' => $deviceId]);
            }
            if ((int) $lic['activated_at'] === 0) {
                Db::update('licenses', ['activated_at' => $now, 'updated_at' => $now], 'id = ?', [(int) $lic['id']]);
            }
            Util::event('store', self::SOURCE, (int) $lic['id'], (int) $lic['customer_id'], 'device.activated',
                ['device_name' => $seen['device_name'], 'platform' => $platform, 'app_version' => $seen['app_version'], 'via' => 'store']);

            return $id;
        });

        return ['device' => ['id' => $id, 'device_id' => $deviceId, 'platform' => $platform, 'status' => 'active'],
            'license' => self::licenseOut(Db::one('SELECT * FROM licenses WHERE id = ?', [(int) $lic['id']]), true)];
    }

    /** The license may take new devices now: running, or in the extra days after a paid period. */
    private static function assertRunning(array $lic): void
    {
        if ($lic['status'] === 'suspended') {
            throw new ApiError('LICENSE_SUSPENDED', 'This license is suspended. Contact GeckoX Technology support.', 403);
        }
        if ($lic['status'] === 'revoked') {
            throw new ApiError('LICENSE_REVOKED', 'This license has been revoked. Contact GeckoX Technology support.', 403);
        }
        $end = match ($lic['type']) {
            'trial' => (int) $lic['trial_expires_at'],
            'subscription' => (int) (Subscriptions::current((int) $lic['id'])['grace_until'] ?? 0),
            default => 0,                                                        // device licenses use the device API
        };
        if ($lic['status'] !== 'active' || $end <= Util::now()) {
            throw new ApiError('LICENSE_EXPIRED', 'This license has ended.', 403, ['expires_at' => $end ?: null]);
        }
    }

    /** The app signed out by itself. Works on any license, and twice, and does not count as a release by the customer. */
    private static function signOutDevice(string $publicId, int $deviceRowId, array $in): array
    {
        $l = self::ownedLicense($publicId, (string) ($in['customer'] ?? ''));
        $d = Db::one('SELECT * FROM devices WHERE id = ? AND license_id = ?', [$deviceRowId, (int) $l['id']])
            ?? throw new ApiError('NOT_FOUND', 'No device with that id on this license.', 404);
        $freed = Db::update('devices', ['status' => 'deactivated', 'active_slot' => null, 'deactivated_at' => Util::now(), 'deactivated_reason' => 'Signed out in the app'],
            "id = ? AND status = 'active'", [$deviceRowId]);
        if ($freed === 1) {
            Util::event('store', self::SOURCE, (int) $l['id'], (int) $l['customer_id'], 'device.deactivated', ['device_name' => $d['device_name'], 'by' => 'app']);
        }

        return ['license' => self::licenseOut(Db::one('SELECT * FROM licenses WHERE id = ?', [(int) $l['id']]), true)];
    }

    private static function releaseDevice(string $publicId, int $deviceRowId, array $in): array
    {
        $l = self::ownedLicense($publicId, (string) ($in['customer'] ?? ''));
        $d = Db::one("SELECT * FROM devices WHERE id = ? AND license_id = ? AND status = 'active'", [$deviceRowId, (int) $l['id']])
            ?? throw new ApiError('NOT_FOUND', 'No active device with that id on this license.', 404);
        $limit = max(0, (int) Util::setting('store_self_release_per_30d', '2'));
        $used = (int) Db::val("SELECT COUNT(*) FROM events WHERE license_id = ? AND action = 'device.reset' AND actor_type = 'store' AND at > ?", [(int) $l['id'], Util::now() - 30 * 86400]);
        if ($used >= $limit) {
            throw new ApiError('LIMIT_REACHED', 'This license already freed ' . $used . ' device(s) in the last 30 days. Ask support for another reset.', 429, ['limit' => $limit]);
        }
        Db::update('devices', ['status' => 'deactivated', 'active_slot' => null, 'deactivated_at' => Util::now(), 'deactivated_reason' => 'Released by the customer on geckox.net'], 'id = ?', [$deviceRowId]);
        Util::event('store', self::SOURCE, (int) $l['id'], (int) $l['customer_id'], 'device.reset', ['device_name' => $d['device_name'], 'by' => 'customer']);

        return ['license' => self::licenseOut(Db::one('SELECT * FROM licenses WHERE id = ?', [(int) $l['id']]), true), 'releases_left' => max(0, $limit - $used - 1)];
    }

    // ================================================================== orders

    /**
     * Deliver a paid order. Items:
     *   {"line_id":"11","product":"PSEM","license":"lifetime|term:12|trial:1440","qty":1}         device products
     *   {"line_id":"12","product":"geckox-grocery","plan":"starter","months":12,"hosting":"cloud"} subscription (months default: plan billing)
     *   {"line_id":"13","product":"geckox-grocery","plan":"starter","trial":true}                server trial
     *   {"line_id":"14","renew":"LIC-ABCDE12345","months":12}                                      renew a term license or subscription
     * Idempotent per (order id, line id): a retry returns the same result and, for 30 days, the same key.
     */
    private static function order(array $in): array
    {
        $o = is_array($in['order'] ?? null) ? $in['order'] : [];
        $orderRef = self::token((string) ($o['id'] ?? ''), 40, 'order.id');
        $number = trim((string) ($o['number'] ?? '')) !== '' ? self::token((string) $o['number'], 40, 'order.number') : $orderRef;
        $cust = is_array($in['customer'] ?? null) ? $in['customer'] : [];
        $customer = self::upsertCustomer((string) ($cust['external_id'] ?? ''), $cust, false);
        $items = $in['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || count($items) < 1 || count($items) > 50) {
            throw new ApiError('VALIDATION', 'items must be a list of 1 to 50 order lines.');
        }
        $lines = [];
        foreach ($items as $it) {
            if (!is_array($it)) {
                throw new ApiError('VALIDATION', 'Invalid order item.');
            }
            $line = self::token((string) ($it['line_id'] ?? ''), 40, 'line_id');
            $qty = (int) ($it['qty'] ?? 1);
            if ($qty < 1 || $qty > 20) {
                throw new ApiError('VALIDATION', 'qty must be between 1 and 20.');
            }
            for ($n = 1; $n <= $qty; $n++) {
                $lines[] = [$qty > 1 ? $line . '#' . $n : $line, $it];
            }
        }
        $out = [];
        foreach ($lines as [$lineRef, $it]) {
            $out[] = self::line($orderRef, $number, $lineRef, $it, $customer);
        }
        if (array_filter($out, fn ($r) => in_array($r['status'], ['issued', 'renewed'], true))) {
            Util::customerUpdatePurchase((int) $customer['id'], 'geckox.net #' . $number);
        }

        return ['order' => $orderRef, 'customer' => self::customerOut(Db::one('SELECT * FROM customers WHERE id = ?', [(int) $customer['id']])), 'items' => $out];
    }

    private static function line(string $orderRef, string $number, string $lineRef, array $it, array $customer): array
    {
        $existing = Db::one('SELECT * FROM shop_orders WHERE source = ? AND order_ref = ? AND line_ref = ?', [self::SOURCE, $orderRef, $lineRef]);
        if ($existing) {
            return self::lineResult($existing);
        }
        try {
            $row = Db::tx(function () use ($orderRef, $number, $lineRef, $it, $customer) {
                $now = Util::now();
                $rowId = Db::insert('shop_orders', ['source' => self::SOURCE, 'order_ref' => $orderRef, 'order_number' => $number, 'line_ref' => $lineRef,
                    'item_name' => mb_substr(trim((string) ($it['name'] ?? '')), 0, 190) ?: null, 'action' => 'pending', 'status' => 'pending',
                    'customer_id' => (int) $customer['id'], 'created_at' => $now, 'updated_at' => $now]);
                $set = self::work($it, (int) $customer['id'], $number);
                Db::update('shop_orders', $set + ['updated_at' => Util::now()], 'id = ?', [$rowId]);

                return Db::one('SELECT * FROM shop_orders WHERE id = ?', [$rowId]);
            });
        } catch (\PDOException $e) {
            $row = Db::one('SELECT * FROM shop_orders WHERE source = ? AND order_ref = ? AND line_ref = ?', [self::SOURCE, $orderRef, $lineRef]);
            if (!$row) {
                throw $e;
            }
        } catch (ApiError $e) {
            return ['line_id' => $lineRef, 'status' => 'error', 'code' => $e->codeName, 'message' => $e->getMessage()];   // nothing stored: a retry tries again
        }

        return self::lineResult($row);
    }

    private static function work(array $it, int $customerId, string $number): array
    {
        $ref = 'geckox.net order #' . $number;
        $opt = ['actor' => 'store', 'order' => $number, 'notes' => $ref];
        $months = isset($it['months']) ? (int) $it['months'] : null;

        if (isset($it['renew'])) {                                                // renewal of something the customer already has
            $lic = Db::one('SELECT * FROM licenses WHERE public_id = ? AND customer_id = ?', [strtoupper(trim((string) $it['renew'])), $customerId])
                ?? throw new ApiError('NOT_FOUND', 'License ' . $it['renew'] . ' does not belong to this customer.', 404);
            return self::renewExisting($lic, $months, $number, $ref);
        }
        if (isset($it['convert'])) {                                              // trial → paid, keeping the trial's devices
            return self::convertLine($it, $customerId, $number, $ref, $months);
        }
        if (isset($it['change_plan'])) {                                          // a bigger package for the days that are already paid
            return self::changePlanLine($it, $customerId, $ref);
        }
        $extend = ($it['extend_existing'] ?? false) === true;                    // same product bought again: add the time to what they have

        $code = trim((string) ($it['product'] ?? ''));
        $product = $code !== '' ? Db::one('SELECT * FROM products WHERE code = ? OR code = ?', [$code, strtoupper($code)]) : null;
        if (!$product || $product['status'] !== 'active') {
            throw new ApiError('VALIDATION', 'Unknown or inactive product "' . $code . '".');
        }
        // A normal new-license line that also names the customer's trial ("convert_trial"): upgrade that trial instead of
        // issuing beside it, so the trial is marked converted, keeps its devices and counts in Reports. A trial that is not
        // this customer's, is for another product, or was already converted/revoked is ignored and the line issues normally.
        if (isset($it['convert_trial']) && !isset($it['trial'])) {
            $trial = Db::one("SELECT * FROM licenses WHERE public_id = ? AND customer_id = ? AND product_id = ? AND type = 'trial' AND status NOT IN ('converted','revoked')",
                [strtoupper(trim((string) $it['convert_trial'])), $customerId, (int) $product['id']]);
            $deviceOk = Catalog::isServer($product) || preg_match('/^(lifetime|term:\d{1,4})$/', strtolower(trim((string) ($it['license'] ?? ''))));
            if ($trial && $deviceOk) {
                return self::convertLine(['convert' => $trial['public_id']] + $it, $customerId, $number, $ref, $months);
            }
        }

        if (Catalog::isServer($product)) {
            $plan = Db::one("SELECT * FROM plans WHERE product_id = ? AND code = ? AND status = 'active'", [(int) $product['id'], (string) ($it['plan'] ?? '')])
                ?? throw new ApiError('VALIDATION', 'Unknown or inactive plan "' . ($it['plan'] ?? '') . '" for ' . $product['code'] . '.');
            $hosting = Catalog::hostingForNewLicense($product, (string) ($it['hosting'] ?? ''));
            if (($it['trial'] ?? false) === true) {
                if ((int) $plan['trial_days'] < 1) {
                    throw new ApiError('VALIDATION', 'The plan ' . $plan['code'] . ' offers no trial.');
                }
                try {
                    [$lic, $key] = LicenseService::create($customerId, (int) $product['id'], 'trial', $opt + ['trial_minutes' => (int) $product['trial_default_minutes']], 0);
                } catch (ApiError $e) {
                    if ($e->codeName === 'TRIAL_ALREADY_USED') {
                        return ['action' => 'trial', 'status' => 'refused', 'message' => 'This customer has already used the free trial.'];
                    }
                    throw $e;
                }
                Db::update('licenses', ['plan_id' => (int) $plan['id'], 'offline_days' => (int) $plan['offline_days'], 'trial_minutes' => (int) $plan['trial_days'] * 1440]
                    // A tool the customer only opens in the browser never activates an installation, so its trial starts with the order.
                    + (($it['start_now'] ?? false) === true ? ['activated_at' => Util::now(), 'trial_started_at' => Util::now(), 'trial_expires_at' => Util::now() + (int) $plan['trial_days'] * 86400] : []), 'id = ?', [(int) $lic['id']]);
                $action = 'trial:' . $plan['code'];
            } elseif ($extend && ($cur = Db::one("SELECT * FROM licenses WHERE customer_id = ? AND product_id = ? AND type = 'subscription' AND status = 'active' ORDER BY id DESC LIMIT 1",
                [$customerId, (int) $product['id']]))) {
                if ((int) $cur['plan_id'] !== (int) $plan['id']) {
                    Subscriptions::changePlan((int) $cur['id'], (int) $plan['id'], 0, $ref);
                }

                return self::renewExisting(Db::one('SELECT * FROM licenses WHERE id = ?', [(int) $cur['id']]), $months, $number, $ref);
            } else {
                [$lic, $key] = Subscriptions::createLicense($customerId, (int) $plan['id'], 0, $ref);
                Subscriptions::recordPayment((int) $lic['id'], 0, self::SOURCE, '#' . $number, $ref, $months);
                $action = 'plan:' . $plan['code'];
            }
            if ($hosting !== null && Catalog::ready()) {
                Db::update('licenses', ['hosting' => $hosting], 'id = ?', [(int) $lic['id']]);
            }

            return ['action' => $action, 'status' => 'issued', 'license_id' => (int) $lic['id'], 'key_enc' => Crypto::seal($key, 'shop-key'), 'message' => null];
        }

        $spec = self::spec((string) ($it['license'] ?? ''), $product);
        if ($spec['action'] === 'renew' || ($extend && in_array($spec['action'], ['term', 'lifetime'], true))) {
            // Bought again: extend the customer's newest running (or ended) fixed-period license of this product instead of
            // refusing or issuing a second key. Lifetime bought on top of a fixed period makes that license lifetime.
            $cur = Db::one("SELECT * FROM licenses WHERE customer_id = ? AND product_id = ? AND type = 'term' AND status IN ('active','expired')
                ORDER BY CASE WHEN status = 'active' THEN 0 ELSE 1 END, expires_at DESC, id DESC LIMIT 1", [$customerId, (int) $product['id']]);
            if ($cur) {
                $m = $spec['action'] === 'lifetime' ? 0 : (int) $spec['months'];
                $lic = LicenseService::renewLocked((int) $cur['id'], $m, 0, $ref, 'store');

                return ['action' => $m === 0 ? 'upgrade:lifetime' : 'renew:' . $m, 'status' => 'renewed', 'license_id' => (int) $lic['id'],
                    'message' => ($m === 0 ? 'License ' . $lic['public_id'] . ' is now lifetime.' : 'Added ' . LicenseService::monthsLabel($m) . ' to ' . $lic['public_id'] . '.') . ' Keep using the same key.'];
            }
            if ($spec['action'] === 'renew') {                                    // nothing to extend: a new fixed-period license
                $spec = ['action' => 'term', 'months' => $spec['months'], 'label' => 'term:' . $spec['months']];
            }
        }
        try {
            [$lic, $key] = match ($spec['action']) {
                'trial' => LicenseService::create($customerId, (int) $product['id'], 'trial', $opt + ['trial_minutes' => $spec['minutes']], 0),
                'term' => LicenseService::create($customerId, (int) $product['id'], 'term', $opt + ['term_months' => $spec['months']], 0),
                default => LicenseService::create($customerId, (int) $product['id'], 'lifetime', $opt, 0),
            };
        } catch (ApiError $e) {
            if ($e->codeName === 'TRIAL_ALREADY_USED') {
                return ['action' => $spec['label'], 'status' => 'refused', 'message' => 'This customer has already used the free trial.'];
            }
            throw $e;
        }

        return ['action' => $spec['label'], 'status' => 'issued', 'license_id' => (int) $lic['id'], 'key_enc' => Crypto::seal($key, 'shop-key'), 'message' => null];
    }

    /**
     * {"change_plan":"LIC-…","plan":"both-m"}: another package for a running subscription. No period is added and no date moves;
     * the shop has already charged the difference for the days that are left.
     */
    private static function changePlanLine(array $it, int $customerId, string $ref): array
    {
        $lic = Db::one('SELECT * FROM licenses WHERE public_id = ? AND customer_id = ?', [strtoupper(trim((string) $it['change_plan'])), $customerId])
            ?? throw new ApiError('NOT_FOUND', 'License ' . $it['change_plan'] . ' does not belong to this customer.', 404);
        if ($lic['type'] !== 'subscription' || $lic['status'] !== 'active') {
            throw new ApiError('VALIDATION', 'Only a running subscription can change its package.');
        }
        $plan = Db::one("SELECT * FROM plans WHERE product_id = ? AND code = ? AND status = 'active'", [(int) $lic['product_id'], (string) ($it['plan'] ?? '')])
            ?? throw new ApiError('VALIDATION', 'Unknown or inactive plan "' . ($it['plan'] ?? '') . '" for this license.');
        if ((int) $lic['plan_id'] !== (int) $plan['id']) {
            Subscriptions::changePlan((int) $lic['id'], (int) $plan['id'], 0, $ref);
        }

        return ['action' => substr('change:' . $plan['code'], 0, 20), 'status' => 'renewed', 'license_id' => (int) $lic['id'], 'message' => 'The package is now ' . $plan['name'] . '. Keep using the same key.'];
    }

    /** Add paid time to a license the customer already has (fixed-period: N months; subscription: a new period). */
    private static function renewExisting(array $lic, ?int $months, string $number, string $ref): array
    {
        if ($lic['type'] === 'subscription') {
            Subscriptions::recordPayment((int) $lic['id'], 0, self::SOURCE, '#' . $number, $ref, $months);

            return ['action' => 'renew', 'status' => 'renewed', 'license_id' => (int) $lic['id'], 'message' => null];
        }
        if ($lic['type'] === 'term') {
            if ($months === null || !LicenseService::validTermMonths($months)) {
                throw new ApiError('VALIDATION', 'months must be a whole number from 1 to ' . LicenseService::MAX_TERM_MONTHS . ' to renew a fixed-period license.');
            }
            LicenseService::renewLocked((int) $lic['id'], $months, 0, $ref, 'store');

            return ['action' => 'renew:' . $months, 'status' => 'renewed', 'license_id' => (int) $lic['id'], 'message' => null];
        }
        throw new ApiError('VALIDATION', 'Only fixed-period licenses and subscriptions can be renewed.');
    }

    /**
     * {"convert":"LIC-TRIAL","license":"lifetime|term:N"} (device trial) or {"convert":"LIC-TRIAL","plan":"starter","months":12} (server trial).
     * The trial becomes "converted", its devices move to the new paid license, and the conversion shows in Reports.
     */
    private static function convertLine(array $it, int $customerId, string $number, string $ref, ?int $months): array
    {
        $trial = Db::one('SELECT * FROM licenses WHERE public_id = ? AND customer_id = ?', [strtoupper(trim((string) $it['convert'])), $customerId])
            ?? throw new ApiError('NOT_FOUND', 'Trial ' . $it['convert'] . ' does not belong to this customer.', 404);
        if ($trial['type'] !== 'trial') {
            throw new ApiError('VALIDATION', $trial['public_id'] . ' is not a trial. Use "renew" to extend a paid license.');
        }
        if ($trial['status'] === 'revoked') {
            throw new ApiError('VALIDATION', 'Trial ' . $trial['public_id'] . ' was revoked and cannot be upgraded.');
        }
        $product = Catalog::find((int) $trial['product_id']) ?? throw new ApiError('NOT_FOUND', 'Product not found.', 404);
        if (Catalog::isServer($product)) {
            $plan = isset($it['plan']) ? Db::one("SELECT * FROM plans WHERE product_id = ? AND code = ? AND status = 'active'", [(int) $product['id'], (string) $it['plan']])
                : Subscriptions::planForLicense($trial);
            if (!$plan) {
                throw new ApiError('VALIDATION', 'Unknown or inactive plan "' . ($it['plan'] ?? '') . '" for ' . $product['code'] . '.');
            }
            [$lic, $key] = Subscriptions::convertTrial((int) $trial['id'], (int) $plan['id'], 0, $ref, $months, 'store');
            if ($key !== null && !empty($trial['hosting']) && Catalog::ready()) {
                Db::update('licenses', ['hosting' => $trial['hosting']], 'id = ?', [(int) $lic['id']]);
            }
            $action = 'convert:' . $plan['code'];
        } else {
            $spec = self::spec((string) ($it['license'] ?? 'lifetime'), $product);
            if (!in_array($spec['action'], ['lifetime', 'term'], true)) {
                throw new ApiError('VALIDATION', 'A trial converts to "lifetime" or "term:N".');
            }
            [$lic, $key] = LicenseService::convertTrial((int) $trial['id'], 0, $ref, $spec['action'] === 'term' ? (int) $spec['months'] : 0, 'store');
            $action = 'convert:' . $spec['label'];
        }
        $action = substr($action, 0, 20);
        if ($key === null) {                                                      // converted earlier (e.g. by an admin): nothing new to issue
            return ['action' => $action, 'status' => 'issued', 'license_id' => (int) $lic['id'], 'key_enc' => null,
                'message' => 'This trial was already converted to ' . $lic['public_id'] . '. Use reset-key if the customer needs the key again.'];
        }

        return ['action' => $action, 'status' => 'issued', 'license_id' => (int) $lic['id'], 'key_enc' => Crypto::seal($key, 'shop-key'), 'message' => null];
    }

    /** GET /orders/{order_id}: every delivered line of an order with its license (and key, for 30 days), to find paid orders without a key. */
    private static function orderStatus(string $orderRef): array
    {
        $orderRef = self::token(rawurldecode($orderRef), 40, 'order id');
        $rows = Db::all("SELECT * FROM shop_orders WHERE source = ? AND order_ref = ? AND status <> 'purged' ORDER BY id", [self::SOURCE, $orderRef]);
        if (!$rows) {
            throw new ApiError('NOT_FOUND', 'Nothing was delivered for that order yet. Send it with POST /orders (safe to repeat).', 404);
        }

        return ['order' => $orderRef, 'number' => $rows[0]['order_number'], 'items' => array_map(fn ($r) => self::lineResult($r), $rows)];
    }

    /** lifetime | term:N | renew:N (N = 1–120 months) | trial:MINUTES (must be enabled on the product) */
    public static function spec(string $s, array $product): array
    {
        $s = strtolower(trim($s));
        if ($s === 'lifetime') {
            return ['action' => 'lifetime', 'label' => 'lifetime'];
        }
        if (preg_match('/^(term|renew):(\d{1,4})$/', $s, $m)) {
            if (!LicenseService::validTermMonths((int) $m[2])) {
                throw new ApiError('VALIDATION', 'A license period must be 1 to ' . LicenseService::MAX_TERM_MONTHS . ' months.');
            }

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

    private static function lineResult(array $row): array
    {
        $r = ['line_id' => $row['line_ref'], 'status' => $row['status'], 'action' => $row['action'], 'message' => $row['message']];
        $lic = $row['license_id'] ? Db::one('SELECT * FROM licenses WHERE id = ?', [(int) $row['license_id']]) : null;
        if ($lic) {
            $r['license'] = self::licenseOut($lic);
            if ($row['status'] === 'issued') {
                $r['key'] = Crypto::open($row['key_enc'], 'shop-key');       // null after 30 days: store it on your side when you receive it
            }
        }

        return $r;
    }

    private static function reverse(string $orderRef, array $in): array
    {
        $orderRef = self::token(rawurldecode($orderRef), 40, 'order id');
        $why = ($in['status'] ?? 'refunded') === 'cancelled' ? 'cancelled' : 'refunded';
        $rows = Db::all('SELECT * FROM shop_orders WHERE source = ? AND order_ref = ? ORDER BY id', [self::SOURCE, $orderRef]);
        if (!$rows) {
            throw new ApiError('NOT_FOUND', 'No delivered lines for that order.', 404);
        }
        $out = [];
        foreach ($rows as $row) {
            if (in_array($row['status'], ['issued', 'renewed'], true) && $row['license_id']) {
                $lic = Db::one('SELECT * FROM licenses WHERE id = ?', [(int) $row['license_id']]);
                if ($row['status'] === 'renewed') {
                    // the license existed before this order: never cut it automatically, a person reviews the end date
                    $msg = 'Renewal ' . $why . ': review the end date of ' . ($lic['public_id'] ?? 'the license') . ' manually.';
                    Util::security('warning', 'store.renewal_reversed', ['order' => $row['order_number'], 'license' => $lic['public_id'] ?? null]);
                } else {
                    if ($lic && $lic['status'] === 'active') {
                        LicenseService::setStatus((int) $lic['id'], 'suspended', 0, 'geckox.net order #' . $row['order_number'] . ' ' . $why, 'store');
                    }
                    $msg = 'License suspended: order ' . $why . '.';
                }
                Db::update('shop_orders', ['status' => $why, 'message' => $msg, 'key_enc' => null, 'updated_at' => Util::now()], 'id = ?', [(int) $row['id']]);
                $row = Db::one('SELECT * FROM shop_orders WHERE id = ?', [(int) $row['id']]);
            }
            $out[] = self::lineResult($row);
        }

        return ['order' => $orderRef, 'items' => $out];
    }

    private static function token(string $v, int $max, string $what): string
    {
        $v = trim($v);
        if ($v === '' || strlen($v) > $max || !preg_match('/^[A-Za-z0-9_.#\/-]+$/', $v)) {
            throw new ApiError('VALIDATION', 'Invalid ' . $what . '.');
        }

        return $v;
    }

    private static function log(string $endpoint, string $result): void
    {
        try {
            Db::insert('api_log', ['at' => Util::now(), 'endpoint' => substr('store:' . strtolower($endpoint), 0, 48), 'result' => substr($result, 0, 40), 'ip' => Util::ip(), 'request_id' => Util::requestId()]);
        } catch (\Throwable) {
        }
    }

    // ================================================================== API keys (admin)

    /** New API key. Returns [key id, secret]; the secret is shown once and stored encrypted. */
    public static function createClient(string $name, string $allowedIps, int $adminId): array
    {
        $name = mb_substr(trim($name), 0, 80);
        if ($name === '') {
            throw new ApiError('VALIDATION', 'Give the key a name, for example "geckox.net production".');
        }
        $ips = array_filter(array_map('trim', explode(',', $allowedIps)));
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                throw new ApiError('VALIDATION', '"' . $ip . '" is not an IP address.');
            }
        }
        $kid = 'gxk_' . substr(Crypto::base32(random_bytes(10)), 0, 16);
        $secret = 'gxs_' . Crypto::b64u(random_bytes(32));
        Db::insert('api_clients', ['name' => $name, 'key_id' => $kid, 'secret_enc' => Crypto::seal($secret, 'api-client'), 'allowed_ips' => $ips ? implode(',', $ips) : null,
            'status' => 'active', 'created_by' => $adminId, 'created_at' => Util::now()]);
        Util::security('warning', 'store.key_created', ['key' => $kid, 'name' => $name], $adminId);

        return [$kid, $secret];
    }

    public static function revokeClient(int $id, int $adminId): void
    {
        $c = Db::one('SELECT * FROM api_clients WHERE id = ?', [$id]) ?? throw new ApiError('NOT_FOUND', 'API key not found', 404);
        Db::update('api_clients', ['status' => 'revoked', 'revoked_at' => Util::now()], 'id = ?', [$id]);
        Util::security('warning', 'store.key_revoked', ['key' => $c['key_id']], $adminId);
    }

    /**
     * Delete an API key for good: a revoked key, or one that was never used. A key in use must be revoked first,
     * so a click can never cut off the live website. Logged in the security log.
     */
    public static function deleteClient(int $id, int $adminId): array
    {
        $c = Db::one('SELECT * FROM api_clients WHERE id = ?', [$id]) ?? throw new ApiError('NOT_FOUND', 'API key not found', 404);
        if ($c['status'] === 'active' && (int) $c['last_used_at'] > 0) {
            throw new ApiError('VALIDATION', 'This key is active and has been used. Revoke it first, then delete it.');
        }
        Db::tx(function () use ($id) {
            Db::q('DELETE FROM api_nonces WHERE client_id = ?', [$id]);
            Db::q('DELETE FROM api_clients WHERE id = ?', [$id]);
        });
        Util::security('warning', 'store.key_deleted', ['key' => $c['key_id'], 'name' => $c['name'], 'was' => $c['status'],
            'last_used_at' => (int) $c['last_used_at'] ?: null], $adminId);

        return $c;
    }

    // ================================================================== sign-in to the website

    /** The website's address (scheme + host), taken from the webhook URL set on the geckox.net Store page. */
    public static function websiteUrl(): ?string
    {
        foreach ([Util::setting('store_site_url', ''), Util::setting('store_webhook_url', '')] as $raw) {   // the address typed in Website sign-in, else the webhook's site
            if (($origin = self::origin($raw)) !== null) {
                return $origin;
            }
        }

        return null;
    }

    /** "https://host[:port]" from a full https address, or null. */
    public static function origin(string $raw): ?string
    {
        $u = parse_url(trim($raw));
        if (!is_array($u) || strtolower($u['scheme'] ?? '') !== 'https' || empty($u['host'])) {
            return null;
        }

        return 'https://' . strtolower($u['host']) . (isset($u['port']) ? ':' . $u['port'] : '');
    }

    /** True when the sidebar shows the one-click "Open GeckoX Admin" link (it explains what is missing if the link can't be signed yet). */
    public static function websiteButtonOn(): bool
    {
        return self::ready() && Util::setting('store_sso_out_enabled', '0') === '1';
    }

    /** True when the one-click link to the geckox.net admin can be signed. */
    public static function websiteSignInOn(): bool
    {
        return self::websiteButtonOn() && self::websiteUrl() !== null;
    }

    /**
     * A signed one-time link that opens the geckox.net admin as the staff member with this admin's e-mail.
     * GET {website}/license-sso?k=KEY_ID&e=EMAIL&to=PATH&t=TS&n=NONCE&s=SIG
     * s = hex HMAC-SHA256(API key secret, "site-sso\n" + e + "\n" + to + "\n" + t + "\n" + n), 60 seconds, usable once.
     * Signed with the API key the website uses (the active key it called with most recently).
     */
    public static function websiteSignInUrl(string $email, string $to = '/panel'): ?string
    {
        $site = self::websiteUrl();
        $c = $site ? Db::one("SELECT * FROM api_clients WHERE status = 'active' ORDER BY last_used_at DESC, id DESC LIMIT 1") : null;
        $secret = $c ? Crypto::open($c['secret_enc'], 'api-client') : null;
        if ($secret === null) {
            return null;
        }
        $email = strtolower(trim($email));
        $ts = (string) Util::now();
        $nonce = Crypto::b64u(random_bytes(18));
        $sig = hash_hmac('sha256', "site-sso\n" . $email . "\n" . $to . "\n" . $ts . "\n" . $nonce, $secret);

        return $site . '/license-sso?' . http_build_query(['k' => $c['key_id'], 'e' => $email, 'to' => $to, 't' => $ts, 'n' => $nonce, 's' => $sig], '', '&', PHP_QUERY_RFC3986);
    }

    // ================================================================== webhooks

    public static function webhookSecret(): ?string
    {
        return Crypto::open(Util::setting('store_webhook_secret_enc', '') ?: null, 'store-webhook');
    }

    public static function newWebhookSecret(int $adminId): string
    {
        $s = 'whsec_' . Crypto::b64u(random_bytes(32));
        Util::saveSetting('store_webhook_secret_enc', Crypto::seal($s, 'store-webhook'));
        Util::saveSetting('store_webhook_secret_hint', substr($s, -4));
        Util::security('warning', 'store.webhook_secret_generated', [], $adminId);

        return $s;
    }

    /** Called by Util::event for every recorded event: queue the ones the store needs. Never throws. */
    public static function onEvent(string $action, ?int $licenseId, ?int $customerId): void
    {
        if (!in_array($action, self::WEBHOOK_EVENTS, true) || $customerId === null || Util::setting('store_webhook_url', '') === '') {
            return;
        }
        try {
            if (!self::ready()) {
                return;
            }
            $c = Db::one('SELECT external_ref FROM customers WHERE id = ?', [$customerId]);
            if (!$c || !str_starts_with((string) $c['external_ref'], self::SOURCE . ':')) {
                return;                                                   // not a geckox.net customer
            }
            $lic = $licenseId ? Db::one('SELECT * FROM licenses WHERE id = ?', [$licenseId]) : null;
            self::enqueue($action, ['customer' => ['external_id' => substr((string) $c['external_ref'], strlen(self::SOURCE) + 1)],
                'license' => $lic ? self::licenseOut($lic) : null]);
        } catch (\Throwable $e) {
            error_log('[store webhook enqueue] ' . $e->getMessage());
        }
    }

    public static function enqueue(string $type, array $data): void
    {
        $id = 'evt_' . strtolower(Crypto::randomCode(16));
        $now = Util::now();
        $payload = json_encode(['id' => $id, 'type' => $type, 'created_at' => $now, 'data' => $data], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        Db::insert('webhook_outbox', ['event_id' => $id, 'event' => $type, 'payload' => $payload, 'status' => 'queued', 'attempts' => 0, 'next_attempt_at' => $now, 'created_at' => $now]);
        if (!self::$queued) {
            self::$queued = true;
            register_shutdown_function([self::class, 'deliverAfterResponse']);
        }
    }

    /** After the response is sent, try the new deliveries right away (cron retries anything that fails). */
    public static function deliverAfterResponse(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        if (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        } elseif (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        try {
            self::deliver(5, 4);
        } catch (\Throwable $e) {
            error_log('[store webhook] ' . $e->getMessage());
        }
    }

    /** Send due webhooks. Returns [sent, failed]. */
    public static function deliver(int $limit = 50, int $timeout = 8): array
    {
        $url = Util::setting('store_webhook_url', '');
        $secret = self::webhookSecret();
        if ($url === '' || $secret === null || !self::ready()) {
            return [0, 0];
        }
        $sent = $failed = 0;
        $now = Util::now();
        foreach (Db::all("SELECT * FROM webhook_outbox WHERE status = 'queued' AND next_attempt_at <= ? ORDER BY id LIMIT " . max(1, min(200, $limit)), [$now]) as $w) {
            // claim the row so a parallel cron/request does not send it twice
            if (Db::update('webhook_outbox', ['next_attempt_at' => $now + 120], 'id = ? AND next_attempt_at = ?', [(int) $w['id'], (int) $w['next_attempt_at']]) !== 1) {
                continue;
            }
            [$ok, $err] = self::post($url, $secret, $w, $timeout);
            $attempts = (int) $w['attempts'] + 1;
            if ($ok) {
                Db::update('webhook_outbox', ['status' => 'sent', 'attempts' => $attempts, 'sent_at' => Util::now(), 'last_error' => null], 'id = ?', [(int) $w['id']]);
                $sent++;
            } else {
                $delay = self::BACKOFF[$attempts - 1] ?? null;
                Db::update('webhook_outbox', ['status' => $delay === null ? 'failed' : 'queued', 'attempts' => $attempts, 'next_attempt_at' => Util::now() + ($delay ?? 0),
                    'last_error' => mb_substr($err, 0, 250)], 'id = ?', [(int) $w['id']]);
                $failed++;
            }
        }

        return [$sent, $failed];
    }

    /** @return array{0: bool, 1: string} */
    private static function post(string $url, string $secret, array $w, int $timeout): array
    {
        if (!function_exists('curl_init')) {
            return [false, 'PHP curl extension missing'];
        }
        $ts = (string) Util::now();
        $body = (string) $w['payload'];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => Config::get('require_https', true) ? CURLPROTO_HTTPS : (CURLPROTO_HTTPS | CURLPROTO_HTTP),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'User-Agent: GeckoX-License-Panel/2.0', 'X-GX-Event: ' . $w['event'], 'X-GX-Delivery: ' . $w['event_id'],
                'X-GX-Timestamp: ' . $ts, 'X-GX-Signature: ' . hash_hmac('sha256', $ts . '.' . $body, $secret)],
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($resp !== false && $code >= 200 && $code < 300) {
            return [true, ''];
        }

        return [false, $resp === false ? 'Network: ' . $err : 'HTTP ' . $code . ': ' . mb_substr(trim(strip_tags((string) $resp)), 0, 180)];
    }

    // ================================================================== expiry reminders (cron)

    /** Days before the end at which "license.expiring" is sent, for fixed-period licenses and subscriptions. */
    public const REMINDER_DAYS = '14,7,3,1';
    /** The same for trials (only when the trial is longer than that many days). */
    public const TRIAL_REMINDER_DAYS = '3,1';

    public static function remindersReady(): bool
    {
        try {
            return self::ready() && !in_array('2026_12_17_012_expiry_reminders', Migrator::pending(), true);
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return list<int> reminder days from a setting such as "14,7,3,1", largest first */
    public static function reminderDays(string $setting, string $default): array
    {
        $days = array_values(array_unique(array_filter(array_map('intval', explode(',', Util::setting($setting, $default))), fn ($d) => $d >= 1 && $d <= 60)));
        rsort($days);

        return $days;
    }

    /**
     * Cron: queue "license.expiring" for geckox.net customers whose fixed-period license, subscription period or trial ends
     * within one of the reminder days (only the nearest one is sent, once per license + end date + days), and
     * "license.expired" when a subscription's paid period has ended (fixed-period licenses and trials already send
     * license.expired / trial.expired when the cron marks them). A renewal moves the end date, so reminders start over.
     * Only while the webhook URL is set. Returns the number of events queued.
     */
    public static function expiryReminders(int $limit = 500): int
    {
        if (!self::remindersReady() || Util::setting('store_webhook_url', '') === '') {
            return 0;
        }
        $now = Util::now();
        $days = self::reminderDays('expiry_reminder_days', self::REMINDER_DAYS);
        $tdays = self::reminderDays('trial_reminder_days', self::TRIAL_REMINDER_DAYS);
        $limit = max(1, min(2000, $limit));
        $store = "JOIN customers c ON c.id = l.customer_id WHERE c.external_ref LIKE 'geckox:%'";
        $cands = [];
        $until = $now + ($days ? $days[0] : 0) * 86400;
        if ($days) {
            foreach (Db::all("SELECT l.*, l.expires_at AS end_at FROM licenses l $store AND l.type = 'term' AND l.status = 'active' AND l.expires_at > ? AND l.expires_at <= ?
                ORDER BY l.expires_at LIMIT $limit", [$now, $until]) as $l) {
                $cands[] = [$l, 'term', $days];
            }
        }
        // subscriptions: the end of the latest paid period; also the ones that ended in the last 2 days (license.expired)
        foreach (Db::all("SELECT l.*, x.end_at, x.grace_at FROM licenses l JOIN (SELECT license_id, MAX(period_end) AS end_at, MAX(grace_until) AS grace_at FROM subscriptions
            WHERE status = 'active' GROUP BY license_id) x ON x.license_id = l.id $store AND l.type = 'subscription' AND l.status = 'active'
            AND x.end_at > " . ($now - 2 * 86400) . ' AND x.end_at <= ' . max($until, $now) . " ORDER BY x.end_at LIMIT $limit") as $l) {   // integers inline: SQLite compares a bound value with MAX() as text
            $cands[] = [$l, 'subscription', $days];
        }
        if ($tdays) {
            foreach (Db::all("SELECT l.*, l.trial_expires_at AS end_at FROM licenses l $store AND l.type = 'trial' AND l.status = 'active' AND l.trial_expires_at > ? AND l.trial_expires_at <= ?
                ORDER BY l.trial_expires_at LIMIT $limit", [$now, $now + $tdays[0] * 86400]) as $l) {
                $cands[] = [$l, 'trial', array_values(array_filter($tdays, fn ($d) => (int) $l['trial_minutes'] > $d * 1440))];   // a 1-day trial gets no "1 day left"
            }
        }
        $queued = 0;
        foreach ($cands as [$l, $kind, $stages]) {
            $end = (int) $l['end_at'];
            $left = $end - $now;
            $stage = null;
            if ($left <= 0) {
                $stage = $kind === 'subscription' ? 0 : null;
            } else {
                foreach (array_reverse($stages) as $d) {                            // the nearest reminder day we are inside
                    if ($left <= $d * 86400) {
                        $stage = $d;
                        break;
                    }
                }
            }
            if ($stage === null || (int) Db::val('SELECT COUNT(*) FROM expiry_reminders WHERE license_id = ? AND period_end = ? AND stage <= ?', [(int) $l['id'], $end, $stage]) > 0) {
                continue;
            }
            try {
                Db::insert('expiry_reminders', ['license_id' => (int) $l['id'], 'period_end' => $end, 'stage' => $stage, 'kind' => $kind, 'sent_at' => $now]);
            } catch (\PDOException) {
                continue;                                                           // a parallel cron run took it
            }
            $type = $stage === 0 ? 'license.expired' : 'license.expiring';
            self::enqueue($type, self::reminderData($l, $kind, $stage, $end, $now));
            Util::event('system', 'cron', (int) $l['id'], (int) $l['customer_id'], 'license.expiry_reminder', ['kind' => $kind, 'days_left' => $stage, 'expires_at' => $end, 'webhook' => $type]);
            $queued++;
        }

        return $queued;
    }

    /** data of license.expiring / license.expired (subscription): what the website needs for a one-click renewal or upgrade link. */
    public static function reminderData(array $l, string $kind, int $daysLeft, int $end, int $now): array
    {
        $ext = (string) Db::val('SELECT external_ref FROM customers WHERE id = ?', [(int) $l['customer_id']]);
        $p = Catalog::find((int) $l['product_id']) ?? [];
        $plan = !empty($l['plan_id']) ? Db::one('SELECT code, name, billing_months FROM plans WHERE id = ?', [(int) $l['plan_id']]) : null;
        $data = ['customer' => ['external_id' => substr($ext, strlen(self::SOURCE) + 1)], 'license' => self::licenseOut($l),
            'days_left' => $daysLeft, 'expires_at' => $end, 'kind' => $kind, 'expired' => $end <= $now];
        if ($kind === 'subscription') {
            $data['grace_until'] = isset($l['grace_at']) ? (int) $l['grace_at'] : null;
            $months = (int) ($plan['billing_months'] ?? 12) ?: 12;
            $data['renew'] = ['action' => 'renew', 'product' => $p['code'] ?? null, 'plan' => $plan['code'] ?? null, 'months' => $months,
                'order_item' => ['renew' => $l['public_id'], 'months' => $months]];
        } elseif ($kind === 'term') {
            $months = self::lastPeriodMonths($l);
            $data['renew'] = ['action' => 'renew', 'product' => $p['code'] ?? null, 'plan' => null, 'months' => $months,
                'order_item' => ['renew' => $l['public_id'], 'months' => $months]];
        } else {                                                                     // trial: offer the paid upgrade
            $item = Catalog::isServer($p) ? ['product' => $p['code'] ?? null, 'plan' => $plan['code'] ?? (Subscriptions::planForLicense($l)['code'] ?? null), 'convert_trial' => $l['public_id']]
                : ['product' => $p['code'] ?? null, 'license' => 'lifetime', 'convert_trial' => $l['public_id']];
            $data['renew'] = ['action' => 'upgrade', 'product' => $p['code'] ?? null, 'plan' => $item['plan'] ?? null, 'months' => null, 'order_item' => $item];
        }

        return $data;
    }

    /** How many months the customer bought last time (latest renewal, else the original period), to pre-fill the renewal. */
    private static function lastPeriodMonths(array $l): int
    {
        foreach (Db::all("SELECT action, detail FROM events WHERE license_id = ? AND action IN ('license.created','license.renewed') ORDER BY id DESC LIMIT 5", [(int) $l['id']]) as $e) {
            $d = json_decode((string) $e['detail'], true) ?: [];
            $m = (int) ($e['action'] === 'license.renewed' ? ($d['added_months'] ?? 0) : ($d['term_months'] ?? 0));
            if (LicenseService::validTermMonths($m)) {
                return $m;
            }
        }

        return LicenseService::validTermMonths((int) $l['term_months']) ? min((int) $l['term_months'], 12) : 12;
    }

    /**
     * Ask geckox.net to send these customers' profiles again (PUT /customers/{external_id}), e.g. after names were
     * stored the wrong way round. Queues "customer.sync_requested" with up to 100 customers per event. Returns how many.
     */
    public static function requestCustomerSync(array $customerIds, int $adminId): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $customerIds))));
        if (!$ids || !self::ready() || Util::setting('store_webhook_url', '') === '') {
            return 0;
        }
        $ext = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (Db::all("SELECT external_ref FROM customers WHERE id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ") AND external_ref LIKE 'geckox:%'", $chunk) as $r) {
                $ext[] = ['external_id' => substr((string) $r['external_ref'], strlen(self::SOURCE) + 1)];
            }
        }
        foreach (array_chunk($ext, 100) as $part) {
            self::enqueue('customer.sync_requested', ['customers' => $part, 'reason' => 'Send name (person) and business (company) again; the panel shows them as stored.']);
        }
        if ($ext) {
            Util::security('info', 'store.customer_sync_requested', ['customers' => count($ext)], $adminId);
        }

        return count($ext);
    }

    /** Cron housekeeping: forget delivered webhooks after 30 days, used nonces after they expire, old keys after 30 days. */
    public static function housekeeping(): void
    {
        if (!self::ready()) {
            return;
        }
        $now = Util::now();
        Db::q('DELETE FROM api_nonces WHERE expires_at < ?', [$now]);
        Db::q("DELETE FROM webhook_outbox WHERE status = 'sent' AND created_at < ?", [$now - 30 * 86400]);
        Db::q('UPDATE shop_orders SET key_enc = NULL WHERE key_enc IS NOT NULL AND created_at < ?', [$now - self::KEEP_KEYS_DAYS * 86400]);
        if (self::remindersReady()) {
            Db::q('DELETE FROM expiry_reminders WHERE sent_at < ?', [$now - 400 * 86400]);
        }
    }
}
