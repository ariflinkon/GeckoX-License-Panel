<?php
/**
 * License API v2 — server-installed products (GeckoX Jobwork Pro first).
 * Contract: docs/license-api-contract.md.
 *
 * Reuses v1's building blocks unchanged: the challenge endpoint and nonces,
 * key hashing, the ES256 signing keys, rate limits and logs. Differences:
 * the installation's signature covers method, path, nonce and a hash of the
 * whole body; responses and tokens are product-neutral; errors carry a
 * Bangla message too. Nothing in v1 calls into this file.
 */
declare(strict_types=1);

namespace GeckoX;

final class LicenseV2
{
    public const MESSAGE_PREFIX = 'GX-INSTALL-V2';
    public const TOKEN_TYP = 'GX-LT2';

    private const ROUTES = [
        'POST /api/v2/licenses/activate' => ['activate', 'activate'],
        'POST /api/v2/licenses/refresh' => ['refresh', 'verify'],
        'POST /api/v2/licenses/deactivate' => ['deactivate', 'deactivate'],
    ];

    /** Bangla for every error a v2 client can receive. */
    private const MESSAGES_BN = [
        'NOT_FOUND' => 'এই ঠিকানাটি পাওয়া যায়নি।',
        'HTTPS_REQUIRED' => 'HTTPS প্রয়োজন।',
        'RATE_LIMITED' => 'অনেকবার চেষ্টা করা হয়েছে। একটু অপেক্ষা করে আবার চেষ্টা করুন।',
        'VALIDATION' => 'অনুরোধে ভুল তথ্য আছে।',
        'PRODUCT_INVALID' => 'অজানা পণ্য।',
        'LICENSE_KEY_FORMAT' => 'লাইসেন্স কী অসম্পূর্ণ বা টাইপে ভুল আছে। আবার দেখে নিন।',
        'LICENSE_INVALID' => 'এই লাইসেন্স কী সঠিক নয়।',
        'LICENSE_SUSPENDED' => 'এই লাইসেন্সটি স্থগিত। GeckoX Technology সাপোর্টে যোগাযোগ করুন।',
        'LICENSE_REVOKED' => 'এই লাইসেন্সটি বাতিল করা হয়েছে। GeckoX Technology সাপোর্টে যোগাযোগ করুন।',
        'TRIAL_EXPIRED' => 'আপনার ট্রায়াল শেষ হয়েছে।',
        'TRIAL_CONVERTED' => 'এই ট্রায়াল সাবস্ক্রিপশনে রূপান্তর হয়েছে। নতুন লাইসেন্স কী দিয়ে অ্যাক্টিভেট করুন।',
        'DEVICE_LIMIT_REACHED' => 'এই লাইসেন্সে অনুমোদিত সব ইনস্টলেশন ব্যবহৃত হয়েছে। পুরোনো একটি ইনস্টলেশন নিষ্ক্রিয় করুন বা সাপোর্টে যোগাযোগ করুন।',
        'INSTALLATION_NOT_ACTIVE' => 'এই ইনস্টলেশনটি অ্যাক্টিভেট করা নেই। লাইসেন্স কী দিয়ে অ্যাক্টিভেট করুন।',
        'SIGNATURE_INVALID' => 'ইনস্টলেশনের স্বাক্ষর যাচাই ব্যর্থ হয়েছে।',
        'NONCE_INVALID' => 'অনুরোধের মেয়াদ শেষ বা আগেই ব্যবহৃত হয়েছে। আবার চেষ্টা করুন।',
        'SERVER_ERROR' => 'লাইসেন্স সার্ভারে সমস্যা হয়েছে। পরে আবার চেষ্টা করুন।',
    ];

    public static function handle(string $method, string $path): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Request-Id: ' . Util::requestId());
        header('X-Content-Type-Options: nosniff');

        $path = rtrim($path, '/');
        $endpoint = 'v2.unknown';
        $licenseId = null;
        $installationId = substr((string) ($_SERVER['HTTP_X_GX_INSTALLATION'] ?? ''), 0, 40) ?: null;
        $in = [];

        try {
            if (Config::get('require_https', true) && !self::isHttps()) {
                throw new ApiError('HTTPS_REQUIRED', 'HTTPS is required.', 403);
            }

            if ($method === 'GET' && preg_match('#^/api/v2/products/([A-Za-z0-9_-]{1,16})/version$#', $path, $m)) {
                $endpoint = 'v2.version';
                self::limit('health');
                $out = self::version($m[1]);
            } elseif ($method === 'GET' && $path === '/api/v2/download') {
                self::limit('verify');
                self::download();                                         // streams the file and exits

                return;
            } else {
                $route = self::ROUTES[$method . ' ' . $path] ?? throw new ApiError('NOT_FOUND', 'Unknown endpoint.', 404);
                [$name, $class] = $route;
                $endpoint = 'v2.' . $name;
                self::limit($class);
                $raw = self::rawBody();
                $in = self::jsonInput($raw);
                $ctx = ['method' => $method, 'path' => $path, 'raw' => $raw, 'installation' => (string) $installationId,
                    'signature' => (string) ($_SERVER['HTTP_X_GX_SIGNATURE'] ?? '')];
                $out = match ($name) {
                    'activate' => self::activate($in, $ctx),
                    'refresh' => self::refresh($in, $ctx),
                    'deactivate' => self::deactivate($in, $ctx),
                };
                if (isset($out['license']['license_id'])) {
                    $licenseId = (int) Db::val('SELECT id FROM licenses WHERE public_id = ?', [$out['license']['license_id']]) ?: null;
                }
            }

            self::log($endpoint, 'ok', $licenseId, $installationId, $in);
            http_response_code(200);
            echo json_encode(['ok' => true, 'request_id' => Util::requestId(), 'server_time' => Util::now()] + $out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (ApiError $e) {
            self::log($endpoint, $e->codeName, $licenseId, $installationId, $in);
            self::error($e->codeName, $e->getMessage(), $e->http, $e->extra);
        } catch (\Throwable $e) {
            error_log('[license-api-v2 ' . Util::requestId() . '] ' . $e);
            try {
                self::log($endpoint, 'SERVER_ERROR', $licenseId, $installationId, $in);
            } catch (\Throwable) {
            }
            self::error('SERVER_ERROR', 'The license server had a problem. Please try again later.', 500);
        }
    }

    // ================================================================== endpoints

    private static function activate(array $in, array $ctx): array
    {
        $product = self::product((string) ($in['product'] ?? ''));
        $pub = Crypto::b64uDecode((string) ($in['installation_public_key'] ?? ''));
        if ($pub === false || strlen($pub) !== 64 || !openssl_pkey_get_public(Crypto::publicPemFromRaw($pub))) {
            throw new ApiError('VALIDATION', 'Invalid installation public key.');
        }
        if (!hash_equals(Crypto::deviceIdFromKey($pub), $ctx['installation'])) {
            throw new ApiError('VALIDATION', 'Installation identifier does not match the installation key.');
        }
        self::checkSignature($pub, $in, $ctx, (string) $product['code']);
        $info = self::installationInfo($in);
        $lic = self::findByKey((string) ($in['license_key'] ?? ''), $product);
        self::rateLimitLicense($lic);

        [$lic, $dev] = self::bind($lic, $product, $ctx['installation'], $pub, $info);
        Subscriptions::checkAbuse($lic);

        return self::response($lic, $product, $dev, false);
    }

    /**
     * Bind an installation to a license under a row lock (shared by online
     * activation and the offline portal). Same slot rules as v1 bindDevice.
     *
     * @return array{0: array, 1: array} license and installation rows
     */
    public static function bind(array $lic, array $product, string $installationId, string $pub, array $info): array
    {
        return Db::tx(function () use ($lic, $product, $installationId, $pub, $info) {
            $lic = Db::lockRow('licenses', (int) $lic['id']);
            self::assertActivatable($lic);
            $now = Util::now();

            $existing = Db::one('SELECT * FROM devices WHERE license_id = ? AND device_id = ?', [(int) $lic['id'], $installationId]);
            $reused = $existing && $existing['status'] === 'active';
            if (!$reused) {
                $elsewhere = Db::one('SELECT * FROM devices WHERE product_id = ? AND active_slot = ? AND license_id <> ?', [(int) $product['id'], $installationId, (int) $lic['id']]);
                if ($elsewhere) {                            // same installation moving to another license (e.g. after a trial)
                    Db::update('devices', ['status' => 'deactivated', 'active_slot' => null, 'deactivated_at' => $now, 'deactivated_reason' => 'Moved to ' . $lic['public_id']], 'id = ?', [(int) $elsewhere['id']]);
                    Util::event('device', $installationId, (int) $elsewhere['license_id'], null, 'installation.moved', ['to' => $lic['public_id']]);
                }
                $count = LicenseService::activeCount((int) $lic['id']);
                if ($count >= (int) $lic['max_devices']) {
                    Util::event('device', $installationId, (int) $lic['id'], (int) $lic['customer_id'], 'activation.blocked_limit', ['active' => $count, 'max' => (int) $lic['max_devices'], 'domain' => $info['domain']]);
                    throw new ApiError('DEVICE_LIMIT_REACHED', 'All installations allowed by this license are in use. Deactivate an existing installation or contact GeckoX Technology support.',
                        403, ['active_devices' => $count, 'max_devices' => (int) $lic['max_devices']]);
                }
            }

            $set = ['status' => 'active', 'active_slot' => $installationId, 'public_key' => Crypto::b64u($pub), 'device_name' => mb_substr($info['domain'], 0, 120),
                'app_version' => $info['app_version'], 'last_verified_at' => $now, 'domain' => $info['domain'], 'php_version' => $info['php_version'],
                'framework_version' => $info['framework_version'], 'usage_json' => $info['usage_json'], 'api_version' => 2];
            if ($existing) {
                if (!$reused) {
                    $set += ['registered_at' => $now, 'deactivated_at' => 0, 'deactivated_reason' => null];
                }
                Db::update('devices', $set, 'id = ?', [(int) $existing['id']]);
                $devId = (int) $existing['id'];
            } else {
                $devId = Db::insert('devices', $set + ['license_id' => (int) $lic['id'], 'product_id' => (int) $product['id'], 'device_id' => $installationId, 'registered_at' => $now]);
            }

            $licSet = ['last_verified_at' => $now, 'updated_at' => $now];
            if ((int) $lic['activated_at'] === 0) {
                $licSet['activated_at'] = $now;
            }
            if ($lic['type'] === 'trial' && (int) $lic['trial_started_at'] === 0) {
                $licSet['trial_started_at'] = $now;          // the trial clock starts at the first activation (server time)
                $licSet['trial_expires_at'] = $now + (int) $lic['trial_minutes'] * 60;
            }
            Db::update('licenses', $licSet, 'id = ?', [(int) $lic['id']]);
            Util::event('device', $installationId, (int) $lic['id'], (int) $lic['customer_id'], $reused ? 'installation.reactivated' : 'installation.activated',
                ['domain' => $info['domain'], 'app_version' => $info['app_version']]);

            return [Db::one('SELECT * FROM licenses WHERE id = ?', [(int) $lic['id']]), Db::one('SELECT * FROM devices WHERE id = ?', [$devId])];
        });
    }

    private static function refresh(array $in, array $ctx): array
    {
        $product = self::product((string) ($in['product'] ?? ''));
        $dev = self::activeInstallation($product, $ctx['installation']);
        self::checkSignature((string) Crypto::b64uDecode((string) $dev['public_key']), $in, $ctx, (string) $product['code']);
        $info = self::installationInfo($in);
        $lic = Db::one('SELECT * FROM licenses WHERE id = ?', [(int) $dev['license_id']]);
        self::rateLimitLicense($lic);

        if ($lic['status'] === 'converted') {
            throw new ApiError('TRIAL_CONVERTED', 'This trial was upgraded to a subscription. Activate with your new license key.', 403);
        }
        $now = Util::now();
        if ($lic['type'] === 'trial' && $lic['status'] === 'active' && (int) $lic['trial_expires_at'] > 0 && (int) $lic['trial_expires_at'] <= $now) {
            Db::update('licenses', ['status' => 'expired', 'updated_at' => $now], 'id = ? AND status = ?', [(int) $lic['id'], 'active']);
            Util::event('system', null, (int) $lic['id'], (int) $lic['customer_id'], 'trial.expired', []);
        }

        // Suspended, revoked and expired licenses still get a fresh signed
        // token: it carries the state the app must enforce (read-only).
        $set = ['last_verified_at' => $now, 'app_version' => $info['app_version'], 'php_version' => $info['php_version'],
            'framework_version' => $info['framework_version'], 'usage_json' => $info['usage_json']];
        if ($info['domain'] !== (string) $dev['domain']) {
            $set['domain'] = $info['domain'];
            $set['device_name'] = mb_substr($info['domain'], 0, 120);
            Util::event('device', $ctx['installation'], (int) $lic['id'], (int) $lic['customer_id'], 'installation.domain_changed', ['domain' => $info['domain'], 'previous' => $dev['domain']]);
        }
        Db::update('devices', $set, 'id = ?', [(int) $dev['id']]);
        Db::update('licenses', ['last_verified_at' => $now], 'id = ?', [(int) $lic['id']]);

        $lic = Db::one('SELECT * FROM licenses WHERE id = ?', [(int) $lic['id']]);
        Subscriptions::checkAbuse($lic);

        return self::response($lic, $product, Db::one('SELECT * FROM devices WHERE id = ?', [(int) $dev['id']]), true);
    }

    private static function deactivate(array $in, array $ctx): array
    {
        $product = self::product((string) ($in['product'] ?? ''));
        $dev = self::activeInstallation($product, $ctx['installation']);
        self::checkSignature((string) Crypto::b64uDecode((string) $dev['public_key']), $in, $ctx, (string) $product['code']);
        $reason = mb_substr(trim((string) ($in['reason'] ?? '')), 0, 190) ?: 'Deactivated from the installation';

        Db::update('devices', ['status' => 'deactivated', 'active_slot' => null, 'deactivated_at' => Util::now(), 'deactivated_reason' => $reason], 'id = ?', [(int) $dev['id']]);
        $lic = Db::one('SELECT * FROM licenses WHERE id = ?', [(int) $dev['license_id']]);
        Util::event('device', $ctx['installation'], (int) $lic['id'], (int) $lic['customer_id'], 'installation.deactivated', ['domain' => $dev['domain'], 'reason' => $reason]);

        return ['deactivated' => true, 'license_id' => $lic['public_id'], 'active_installations' => LicenseService::activeCount((int) $lic['id']), 'max_installations' => (int) $lic['max_devices']];
    }

    private static function version(string $code): array
    {
        $p = self::product($code);

        return ['product' => $p['code'], 'latest_version' => $p['version'], 'min_version' => $p['min_version'] ?? null, 'release_notes_url' => $p['release_notes_url'] ?? null];
    }

    /** Signed, short-lived link to the product's current release file. */
    private static function download(): never
    {
        $code = Http::get('p');
        $file = Http::get('f');
        $exp = (int) Http::get('e');
        $sig = Http::get('s');
        if ($exp < Util::now() || !hash_equals(Crypto::secretHash("download|$code|$file|$exp"), $sig)) {
            throw new ApiError('NOT_FOUND', 'This download link is not valid or has expired.', 404);
        }
        $p = Db::one('SELECT * FROM products WHERE code = ?', [$code]);
        $path = GECKOX_APP_ROOT . '/storage/releases/' . basename($code) . '/' . basename($file);
        if (!$p || ($p['download_path'] ?? '') !== $file || !is_file($path)) {
            throw new ApiError('NOT_FOUND', 'File not found.', 404);
        }
        header_remove('Content-Type');
        header('Content-Type: application/zip');
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: attachment; filename="' . basename($file) . '"');
        readfile($path);
        exit;
    }

    // ================================================================== token and response

    /** @param bool $withDownload include the signed download link (refresh only) */
    public static function response(array $lic, array $product, array $dev, bool $withDownload): array
    {
        $now = Util::now();
        $plan = Subscriptions::planForLicense($lic);
        $ent = $plan ? (json_decode((string) $plan['entitlements'], true) ?: []) : [];
        $ent['max_installations'] = (int) $lic['max_devices'];

        $isTrial = $lic['type'] === 'trial';
        $period = $isTrial ? null : Subscriptions::current((int) $lic['id']);
        $st = in_array($lic['status'], ['suspended', 'revoked'], true) ? $lic['status'] : ($isTrial ? 'trial' : 'active');
        $off = (int) $lic['offline_days'] > 0 ? (int) $lic['offline_days'] : (int) ($plan['offline_days'] ?? $product['default_offline_days']);

        $claims = [
            'ver' => 2, 'tid' => Crypto::b64u(random_bytes(12)), 'iss' => 'geckox-licensing', 'lic' => $lic['public_id'], 'prd' => $product['code'],
            'plan' => $plan['code'] ?? '', 'ent' => $ent, 'st' => $st,
            'trial_end' => $isTrial ? (int) $lic['trial_expires_at'] : 0,
            'period_end' => (int) ($period['period_end'] ?? 0), 'grace_until' => (int) ($period['grace_until'] ?? 0),
            'inst' => $dev['device_id'], 'dom' => (string) $dev['domain'], 'iat' => $now,
            'chk' => $now + max(1, (int) Util::setting('v2_check_hours', '24')) * 3600, 'off' => $off,
        ];

        $out = [
            'token' => self::sign($claims),
            'license' => [
                'license_id' => $lic['public_id'], 'type' => $lic['type'], 'status' => $st, 'plan' => $claims['plan'],
                'trial_end' => $claims['trial_end'], 'period_end' => $claims['period_end'], 'grace_until' => $claims['grace_until'],
                'max_installations' => (int) $lic['max_devices'], 'active_installations' => LicenseService::activeCount((int) $lic['id']),
            ],
            'latest_version' => $product['version'], 'min_version' => $product['min_version'] ?? null, 'release_notes_url' => $product['release_notes_url'] ?? null,
            'renew_url' => str_replace('{license_id}', rawurlencode((string) $lic['public_id']), (string) ($product['renew_url_template'] ?? '')),
            'support' => trim(Util::setting('support_phone') . ' ' . Util::setting('support_email')),
        ];

        $fullAccess = $st === 'trial' ? $now <= $claims['trial_end'] : ($st === 'active' && $now <= $claims['grace_until']);
        if ($withDownload && $fullAccess && !empty($product['download_path'])) {
            $exp = $now + 3600;
            $out['download_url'] = rtrim((string) Config::get('app_url'), '/') . '/api/v2/download?' . http_build_query([
                'p' => $product['code'], 'f' => $product['download_path'], 'e' => $exp, 's' => Crypto::secretHash("download|{$product['code']}|{$product['download_path']}|$exp"),
            ]);
        }

        return $out;
    }

    /** ES256 JWS with the server's active signing key (the same keys v1 uses). */
    public static function sign(array $claims): string
    {
        $kid = Crypto::signingKid();
        $priv = openssl_pkey_get_private((string) @file_get_contents(Crypto::keyDir() . '/signing-' . $kid . '.pem'));
        if ($priv === false) {
            throw new \RuntimeException('Signing key not readable');
        }
        $h = Crypto::b64u(json_encode(['alg' => 'ES256', 'typ' => self::TOKEN_TYP, 'kid' => $kid], JSON_UNESCAPED_SLASHES));
        $p = Crypto::b64u(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        if (!openssl_sign($h . '.' . $p, $der, $priv, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Signing failed');
        }

        return $h . '.' . $p . '.' . Crypto::b64u(Crypto::derToRaw($der));
    }

    public static function message(string $method, string $path, string $nonce, string $rawBody): string
    {
        return self::MESSAGE_PREFIX . "\n" . strtoupper($method) . "\n" . $path . "\n" . $nonce . "\n" . hash('sha256', $rawBody);
    }

    // ================================================================== internals

    private static function checkSignature(string $pub, array $in, array $ctx, string $productCode): void
    {
        $nonce = (string) ($in['nonce'] ?? '');
        $sig = Crypto::b64uDecode($ctx['signature']);
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $nonce) || $sig === false || $ctx['installation'] === '') {
            throw new ApiError('VALIDATION', 'Missing or malformed nonce, signature or installation header.');
        }
        if (!Crypto::verifyDevice($pub, self::message($ctx['method'], $ctx['path'], $nonce, $ctx['raw']), $sig)) {
            Util::security('warning', 'installation.bad_signature', ['installation' => $ctx['installation'], 'path' => $ctx['path']]);
            throw new ApiError('SIGNATURE_INVALID', 'Installation signature check failed.', 403);
        }
        $used = Db::update('nonces', ['used' => 1], 'nonce = ? AND device_id = ? AND product_code = ? AND used = 0 AND expires_at >= ?',
            [$nonce, $ctx['installation'], $productCode, Util::now()]);
        if ($used !== 1) {
            Util::security('warning', 'installation.nonce_rejected', ['installation' => $ctx['installation'], 'path' => $ctx['path']]);
            throw new ApiError('NONCE_INVALID', 'The request expired or was already used. Please try again.', 403);
        }
    }

    public static function product(string $code): array
    {
        $p = Db::one('SELECT * FROM products WHERE code = ?', [$code]);
        if (!$p || $p['status'] !== 'active' || ($p['kind'] ?? 'device') !== 'installation') {
            throw new ApiError('PRODUCT_INVALID', 'Unknown product.', 400);
        }

        return $p;
    }

    private static function activeInstallation(array $product, string $installationId): array
    {
        if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $installationId)) {
            throw new ApiError('VALIDATION', 'Invalid installation identifier.');
        }
        $dev = Db::one('SELECT * FROM devices WHERE product_id = ? AND active_slot = ?', [(int) $product['id'], $installationId]);
        if (!$dev) {
            throw new ApiError('INSTALLATION_NOT_ACTIVE', 'This installation is not activated. Enter your license key to activate it.', 403);
        }

        return $dev;
    }

    public static function findByKey(string $key, array $product): array
    {
        $body = Crypto::normaliseKey($key, (string) $product['key_prefix']);
        if ($body === null) {
            // A well-formed key for another GeckoX product is a valid key, just not
            // for this product: contract §4 says LICENSE_INVALID, not a typing mistake.
            foreach (Db::all('SELECT key_prefix FROM products WHERE id <> ?', [(int) $product['id']]) as $other) {
                $normalised = strtoupper((string) preg_replace('/[\s\-]+/', '', $key));
                if (str_starts_with($normalised, 'GXT' . strtoupper((string) $other['key_prefix'])) && Crypto::normaliseKey($key, (string) $other['key_prefix']) !== null) {
                    Util::security('warning', 'license.other_product_key', ['product' => $product['code'], 'api' => 'v2']);
                    throw new ApiError('LICENSE_INVALID', 'This license key is for a different GeckoX product.', 403);
                }
            }
            throw new ApiError('LICENSE_KEY_FORMAT', 'The license key is not complete or has a typing mistake. Please check it.', 400);
        }
        $lic = Db::one('SELECT * FROM licenses WHERE key_hash = ?', [Crypto::keyHash($body)]);
        if (!$lic || (int) $lic['product_id'] !== (int) $product['id']) {
            Util::security('warning', 'license.unknown_key', ['product' => $product['code'], 'api' => 'v2']);
            throw new ApiError('LICENSE_INVALID', 'This license key is not valid.', 403);
        }

        return $lic;
    }

    private static function assertActivatable(array $lic): void
    {
        match ($lic['status']) {
            'revoked' => throw new ApiError('LICENSE_REVOKED', 'This license has been revoked. Contact GeckoX Technology support.', 403),
            'suspended' => throw new ApiError('LICENSE_SUSPENDED', 'This license is suspended. Contact GeckoX Technology support.', 403),
            'converted' => throw new ApiError('TRIAL_CONVERTED', 'This trial was upgraded to a subscription. Activate with your new license key.', 403),
            'expired' => throw new ApiError('TRIAL_EXPIRED', 'Your trial has ended.', 403),
            default => null,
        };
        if ($lic['type'] === 'trial' && (int) $lic['trial_expires_at'] > 0 && (int) $lic['trial_expires_at'] <= Util::now()) {
            throw new ApiError('TRIAL_EXPIRED', 'Your trial has ended.', 403);
        }
        if (!in_array($lic['type'], ['trial', 'subscription'], true)) {
            throw new ApiError('LICENSE_INVALID', 'This license key is not valid for this product.', 403);
        }
    }

    /** @return array{domain: string, app_version: string, php_version: string, framework_version: string, usage_json: string} */
    public static function installationInfo(array $in): array
    {
        $domain = strtolower(trim((string) ($in['domain'] ?? '')));
        $domain = (string) preg_replace('#^[a-z]+://#', '', $domain);
        $domain = explode('/', $domain)[0];
        $domain = (string) preg_replace('/:\d+$/', '', $domain);
        if ($domain === '' || strlen($domain) > 190 || !preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $domain)) {
            throw new ApiError('VALIDATION', 'Invalid domain.');
        }
        // Any product's aggregate counts: usage_<name> fields with whole numbers,
        // at most 20 (Jobwork's three keep their names; nothing else is stored).
        $usage = [];
        foreach ($in as $k => $v) {
            if (count($usage) < 20 && preg_match('/^usage_([a-z0-9_]{1,40})$/', (string) $k, $m) && $v !== '' && $v !== null && is_numeric($v)) {
                $usage[$m[1]] = max(0, (int) $v);
            }
        }

        return [
            'domain' => $domain,
            'app_version' => substr((string) ($in['app_version'] ?? ''), 0, 20),
            'php_version' => substr((string) ($in['php_version'] ?? ''), 0, 20),
            'framework_version' => substr((string) ($in['framework_version'] ?? ''), 0, 20),
            'usage_json' => json_encode($usage),
        ];
    }

    private static function limit(string $class): void
    {
        $limits = ['activate' => (int) Util::setting('rl_activate_per_hour', '20'), 'verify' => 240, 'deactivate' => 30, 'health' => 600];
        if (!Util::rateLimit('api2:' . $class . ':' . Util::ip(), $limits[$class] ?? 60, 3600)) {
            Util::security('warning', 'api.rate_limited', ['endpoint' => 'v2.' . $class]);
            throw new ApiError('RATE_LIMITED', 'Too many requests. Please wait and try again.', 429);
        }
    }

    public static function rateLimitLicense(array $lic): void
    {
        if (!Util::rateLimit('api2:license:' . $lic['id'], (int) Util::setting('v2_rl_per_license_hour', '60'), 3600)) {
            Util::security('warning', 'api.rate_limited', ['endpoint' => 'v2.license', 'license' => $lic['public_id']]);
            throw new ApiError('RATE_LIMITED', 'Too many requests for this license. Please wait and try again.', 429);
        }
    }

    private static function rawBody(): string
    {
        $raw = (string) file_get_contents('php://input', false, null, 0, 16385);
        if (strlen($raw) > 16384) {
            throw new ApiError('VALIDATION', 'Request too large.', 413);
        }

        return $raw;
    }

    private static function jsonInput(string $raw): array
    {
        $in = json_decode($raw, true);
        if (!is_array($in) || array_is_list($in) && $in !== []) {
            throw new ApiError('VALIDATION', 'Request body must be a JSON object.');
        }
        foreach ($in as $k => $v) {
            if (!is_string($k) || (!is_scalar($v) && $v !== null) || (is_string($v) && strlen($v) > 2000)) {
                throw new ApiError('VALIDATION', 'Invalid field: ' . (is_string($k) ? $k : '?'));
            }
        }

        return $in;
    }

    private static function error(string $code, string $message, int $http, array $extra = []): void
    {
        http_response_code($http);
        echo json_encode(['ok' => false, 'error' => ['code' => $code, 'message' => $message, 'message_bn' => self::MESSAGES_BN[$code] ?? self::MESSAGES_BN['SERVER_ERROR']] + $extra,
            'request_id' => Util::requestId(), 'server_time' => Util::now()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function log(string $endpoint, string $result, ?int $licenseId, ?string $installationId, array $in): void
    {
        Db::insert('api_log', ['at' => Util::now(), 'endpoint' => substr($endpoint, 0, 48), 'result' => substr($result, 0, 40), 'license_id' => $licenseId ?: null,
            'device_id' => $installationId ? substr($installationId, 0, 40) : null, 'ip' => Util::ip(), 'request_id' => Util::requestId(),
            'app_version' => isset($in['app_version']) ? substr((string) $in['app_version'], 0, 20) : null]);
    }

    public static function isHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443
            || (Config::get('trust_proxy_https', false) && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
    }
}
