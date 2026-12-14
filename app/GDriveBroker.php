<?php
/**
 * Google Drive backup broker for device products (SamityX Pro first).
 *
 * The app never holds a Google client secret. This server keeps the OAuth client and the customer's refresh
 * token (encrypted) and hands the app a short-lived access token on request; the app then uploads its backup
 * file straight to the customer's own Google Drive. No backup data passes through or is stored on this server.
 *
 *   POST /api/v1/backup/gdrive/init        device-signed (action gdrive_init)       → connect_url, poll_code
 *   GET  /portal/gdrive/connect?state=…    customer's browser                         → Google consent screen
 *   GET  /portal/gdrive/callback           Google redirect                            → stores the link, success page
 *   POST /api/v1/backup/gdrive/token       device-signed (action gdrive_token)      → access_token (≈1 hour)
 *   POST /api/v1/backup/gdrive/disconnect  device-signed (action gdrive_disconnect) → revokes at Google, forgets the token
 *
 * Scope is drive.file only: the app can see and change only the files and folders it created itself.
 * Contract for app developers: docs/gdrive-backup-api.md.
 */
declare(strict_types=1);

namespace GeckoX;

use GeckoX\View as V;

final class GDriveBroker
{
    public const MIGRATION = '2026_12_14_011_gdrive_backup';
    public const SCOPE_DRIVE = 'https://www.googleapis.com/auth/drive.file';
    private const SCOPES = 'openid email ' . self::SCOPE_DRIVE;
    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';
    private const USERINFO_URL = 'https://openidconnect.googleapis.com/v1/userinfo';
    private const STATE_TTL = 600;
    private const COOKIE = 'gx_gdrive';

    /**
     * Test hook: replaces the HTTPS calls to Google. fn(string $method, string $url, array $form, array $headers): array{0: int, 1: string}
     * (HTTP status, 0 for a network failure; response body). Never set in production.
     */
    public static ?\Closure $transport = null;

    private static ?bool $ready = null;

    // ================================================================== API (device-signed)

    /** @return array{connect_url: string, poll_code: string, expires_in: int, license_id: string} */
    public static function init(array $in): array
    {
        self::assertReady();
        [$product, $dev, $lic] = LicenseService::authenticateDevice($in, 'gdrive_init', true);
        if (!Util::rateLimit('gdrive:init:' . $dev['device_id'], 20, 3600)) {
            throw self::error('RATE_LIMITED', 'Too many connect attempts. Please wait an hour and try again.',
                'অনেকবার চেষ্টা করা হয়েছে। এক ঘণ্টা পরে আবার চেষ্টা করুন।', 429);
        }
        $state = Crypto::b64u(random_bytes(32));
        $poll = Crypto::b64u(random_bytes(24));
        $verifier = Crypto::b64u(random_bytes(48));
        $stateHash = self::hash('state', $state);
        $now = Util::now();
        Db::insert('gdrive_connect_states', [
            'state_hash' => $stateHash, 'poll_hash' => self::hash('poll', $poll), 'license_id' => (int) $lic['id'],
            'device_id' => (string) $dev['device_id'], 'product_code' => (string) $product['code'],
            'verifier_enc' => self::encrypt($verifier, 'pkce|' . $stateHash), 'result' => 'pending',
            'created_at' => $now, 'expires_at' => $now + self::STATE_TTL, 'used_at' => 0,
        ]);
        Util::event('device', (string) $dev['device_id'], (int) $lic['id'], (int) $lic['customer_id'], 'gdrive.connect_started', []);

        return ['connect_url' => self::absUrl('/portal/gdrive/connect', ['state' => $state]), 'poll_code' => $poll,
            'expires_in' => self::STATE_TTL, 'license_id' => (string) $lic['public_id']];
    }

    public static function token(array $in): array
    {
        self::assertReady();
        [$product, $dev, $lic] = LicenseService::authenticateDevice($in, 'gdrive_token', true);
        $link = self::link((string) $product['code'], (string) $dev['device_id']);
        $out = ['license_id' => (string) $lic['public_id']];

        if (!$link || (int) $link['revoked_at'] > 0 || $link['refresh_token_enc'] === null || (int) $link['license_id'] !== (int) $lic['id']) {
            $reason = $link && (int) $link['revoked_at'] > 0 && (int) $link['license_id'] === (int) $lic['id'] ? 'revoked' : 'not_connected';
            $poll = (string) ($in['poll_code'] ?? '');
            if ($poll !== '' && ($st = Db::one('SELECT * FROM gdrive_connect_states WHERE poll_hash = ? AND product_code = ? AND device_id = ?',
                    [self::hash('poll', $poll), (string) $product['code'], (string) $dev['device_id']]))) {
                $reason = $st['result'] === 'pending' && (int) $st['expires_at'] < Util::now() ? 'expired' : (string) $st['result'];
                $reason = $reason === 'connected' ? 'not_connected' : $reason;        // connected, then disconnected again
            }

            return ['connected' => false, 'reason' => $reason] + $out;
        }

        $refresh = self::decrypt((string) $link['refresh_token_enc'], self::aad($link));
        if ($refresh === null) {                                            // encryption key changed: the customer connects again
            self::markRevoked($link, 'key_changed');

            return ['connected' => false, 'reason' => 'revoked'] + $out;
        }

        [$status, $tok] = self::google('POST', self::TOKEN_URL, ['client_id' => self::clientId(), 'client_secret' => self::clientSecret(),
            'grant_type' => 'refresh_token', 'refresh_token' => $refresh]);
        if ($status !== 200 || !is_string($tok['access_token'] ?? null)) {
            if (in_array($tok['error'] ?? '', ['invalid_grant', 'unauthorized_client'], true)) {
                self::markRevoked($link, 'google_' . $tok['error']);
                Util::event('device', (string) $dev['device_id'], (int) $lic['id'], (int) $lic['customer_id'], 'gdrive.revoked_by_google', []);
                throw self::error('GDRIVE_REVOKED', 'Google Drive access was removed or has expired. Connect Google Drive again.',
                    'গুগল ড্রাইভের অনুমতি বাতিল হয়েছে বা মেয়াদ শেষ। আবার গুগল ড্রাইভ যুক্ত করুন।', 409);
            }
            error_log('[gdrive token ' . Util::requestId() . '] Google answered HTTP ' . $status . ' ' . ($tok['error'] ?? ''));
            throw self::unavailable();
        }

        $set = ['last_token_at' => Util::now(), 'updated_at' => Util::now()];
        if (is_string($tok['refresh_token'] ?? null) && $tok['refresh_token'] !== '') {   // Google rotated it
            $set['refresh_token_enc'] = self::encrypt($tok['refresh_token'], self::aad($link));
        }
        $folder = trim((string) ($in['folder_id'] ?? ''));
        if ($folder !== '' && preg_match('/^[A-Za-z0-9_-]{10,128}$/', $folder)) {
            $set['drive_folder_id'] = $folder;
            $link['drive_folder_id'] = $folder;
        }
        Db::update('device_gdrive_links', $set, 'id = ?', [(int) $link['id']]);

        return ['connected' => true, 'email' => (string) $link['google_email'], 'access_token' => $tok['access_token'],
            'expires_in' => (int) ($tok['expires_in'] ?? 3600), 'folder_id' => (string) ($link['drive_folder_id'] ?? ''),
            'scope' => (string) ($tok['scope'] ?? $link['scope'] ?? '')] + $out;
    }

    public static function disconnect(array $in): array
    {
        self::assertReady();
        [$product, $dev, $lic] = LicenseService::authenticateDevice($in, 'gdrive_disconnect', false);
        $link = self::link((string) $product['code'], (string) $dev['device_id']);
        $revoked = false;
        if ($link && (int) $link['revoked_at'] === 0 && $link['refresh_token_enc'] !== null) {
            $refresh = self::decrypt((string) $link['refresh_token_enc'], self::aad($link));
            if ($refresh !== null) {
                [$status] = self::google('POST', self::REVOKE_URL, ['token' => $refresh]);
                $revoked = $status === 200;
            }
            self::markRevoked($link, 'device_disconnect');
            Util::event('device', (string) $dev['device_id'], (int) $lic['id'], (int) $lic['customer_id'], 'gdrive.disconnected', ['google_revoked' => $revoked]);
        }

        return ['disconnected' => true, 'google_revoked' => $revoked, 'license_id' => (string) $lic['public_id']];
    }

    // ================================================================== portal (customer's browser)

    public static function connect(): void
    {
        $st = self::stateRow(Http::get('state'));
        if (is_string($st)) {
            self::page(false, ...self::MESSAGES[$st]);

            return;
        }
        $state = Http::get('state');
        $verifier = self::decrypt((string) $st['verifier_enc'], 'pkce|' . $st['state_hash']);
        if ($verifier === null) {
            self::page(false, ...self::MESSAGES['invalid']);

            return;
        }
        setcookie(self::COOKIE, self::browserProof((string) $st['state_hash']), ['expires' => (int) $st['expires_at'] + 300,
            'path' => Http::url('/portal/gdrive/'), 'secure' => (bool) Config::get('require_https', true), 'httponly' => true, 'samesite' => 'Lax']);
        $q = [
            'client_id' => self::clientId(), 'redirect_uri' => self::redirectUri(), 'response_type' => 'code', 'scope' => self::SCOPES,
            'access_type' => 'offline', 'prompt' => 'consent', 'include_granted_scopes' => 'false', 'state' => $state,
            'code_challenge' => Crypto::b64u(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256',
        ];
        header('Location: ' . self::AUTH_URL . '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986), true, 302);
    }

    public static function callback(): void
    {
        $state = Http::get('state');
        $st = self::stateRow($state);
        if (is_string($st)) {
            self::page(false, ...self::MESSAGES[$st]);

            return;
        }
        if (!hash_equals(self::browserProof((string) $st['state_hash']), (string) ($_COOKIE[self::COOKIE] ?? ''))) {
            Util::security('warning', 'gdrive.browser_mismatch', ['device_id' => $st['device_id']]);
            self::page(false, ...self::MESSAGES['browser']);

            return;
        }
        if (Db::update('gdrive_connect_states', ['used_at' => Util::now()], 'id = ? AND used_at = 0', [(int) $st['id']]) !== 1) {
            self::page(false, ...self::MESSAGES['used']);

            return;
        }
        setcookie(self::COOKIE, '', ['expires' => time() - 3600, 'path' => Http::url('/portal/gdrive/'),
            'secure' => (bool) Config::get('require_https', true), 'httponly' => true, 'samesite' => 'Lax']);

        $result = self::finish($st, Http::get('code'), Http::get('error'));
        Db::update('gdrive_connect_states', ['result' => $result[0]], 'id = ?', [(int) $st['id']]);
        if ($result[0] === 'connected') {
            self::page(true, ...self::MESSAGES['connected'], email: $result[1]);
        } else {
            self::page(false, ...self::MESSAGES[$result[0]]);
        }
    }

    /**
     * Exchange the code, check the scope, store the link.
     *
     * @return array{0: string, 1: string} result (connected | denied | scope_missing | error), Google e-mail
     */
    private static function finish(array $st, string $code, string $googleError): array
    {
        $lic = Db::one('SELECT * FROM licenses WHERE id = ?', [(int) $st['license_id']]);
        $event = static fn (string $action, array $detail = []) => Util::event('device', (string) $st['device_id'], (int) $st['license_id'],
            $lic ? (int) $lic['customer_id'] : null, $action, $detail);
        if ($googleError !== '' || $code === '') {
            $event('gdrive.connect_cancelled', ['google_error' => mb_substr($googleError, 0, 40)]);

            return [$googleError === 'access_denied' ? 'denied' : 'error', ''];
        }
        $verifier = (string) self::decrypt((string) $st['verifier_enc'], 'pkce|' . $st['state_hash']);
        [$status, $tok] = self::google('POST', self::TOKEN_URL, ['code' => $code, 'client_id' => self::clientId(), 'client_secret' => self::clientSecret(),
            'redirect_uri' => self::redirectUri(), 'grant_type' => 'authorization_code', 'code_verifier' => $verifier]);
        $access = $tok['access_token'] ?? null;
        $refresh = $tok['refresh_token'] ?? null;
        if ($status !== 200 || !is_string($access) || $access === '') {
            error_log('[gdrive callback ' . Util::requestId() . '] code exchange failed: HTTP ' . $status . ' ' . ($tok['error'] ?? ''));
            $event('gdrive.connect_failed', ['step' => 'code_exchange', 'http' => $status]);

            return ['error', ''];
        }
        $scopes = preg_split('/\s+/', trim((string) ($tok['scope'] ?? ''))) ?: [];
        if (!in_array(self::SCOPE_DRIVE, $scopes, true) || !is_string($refresh) || $refresh === '') {
            self::google('POST', self::REVOKE_URL, ['token' => is_string($refresh) && $refresh !== '' ? $refresh : $access]);
            $event('gdrive.connect_failed', ['step' => in_array(self::SCOPE_DRIVE, $scopes, true) ? 'no_refresh_token' : 'scope_missing']);

            return [in_array(self::SCOPE_DRIVE, $scopes, true) ? 'error' : 'scope_missing', ''];
        }
        $email = self::emailFrom($tok, $access);

        $now = Util::now();
        $old = self::link((string) $st['product_code'], (string) $st['device_id']);
        $row = ['license_id' => (int) $st['license_id'], 'google_email' => $email !== '' ? mb_substr($email, 0, 190) : null,
            'scope' => mb_substr(implode(' ', $scopes), 0, 255), 'connected_at' => $now, 'last_token_at' => $now,
            'revoked_at' => 0, 'revoked_reason' => null, 'updated_at' => $now];
        $aad = self::aad(['product_code' => $st['product_code'], 'device_id' => $st['device_id']]);
        $row['refresh_token_enc'] = self::encrypt($refresh, $aad);
        if ($old) {
            if (strcasecmp((string) $old['google_email'], $email) !== 0) {
                $row['drive_folder_id'] = null;                              // another Google account: the old folder is not visible to it
            }
            Db::update('device_gdrive_links', $row, 'id = ?', [(int) $old['id']]);
        } else {
            Db::insert('device_gdrive_links', $row + ['device_id' => (string) $st['device_id'], 'product_code' => (string) $st['product_code']]);
        }
        $event('gdrive.connected', ['email' => $email]);

        return ['connected', $email];
    }

    private static function emailFrom(array $tok, string $access): string
    {
        // The ID token came straight from Google's token endpoint over TLS, so its claims can be read without
        // checking its signature (OpenID Connect Core 3.1.3.7). Fall back to the userinfo endpoint.
        $parts = explode('.', (string) ($tok['id_token'] ?? ''));
        if (count($parts) === 3) {
            $claims = json_decode((string) Crypto::b64uDecode($parts[1]), true);
            if (is_array($claims) && is_string($claims['email'] ?? null)) {
                return $claims['email'];
            }
        }
        [$status, $info] = self::google('GET', self::USERINFO_URL, [], ['Authorization: Bearer ' . $access]);

        return $status === 200 && is_string($info['email'] ?? null) ? $info['email'] : '';
    }

    /** @return array|string the pending state row, or a MESSAGES key */
    private static function stateRow(string $state): array|string
    {
        if (!self::configured() || !self::migrated()) {
            return 'not_configured';
        }
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $state)) {
            return 'invalid';
        }
        $st = Db::one('SELECT * FROM gdrive_connect_states WHERE state_hash = ?', [self::hash('state', $state)]);
        if (!$st) {
            return 'invalid';
        }
        if ((int) $st['used_at'] > 0) {
            return 'used';
        }
        if ((int) $st['expires_at'] < Util::now()) {
            return 'expired';
        }

        return $st;
    }

    // [title en, title bn, text en, text bn]
    private const MESSAGES = [
        'connected' => ['Google Drive connected!', 'গুগল ড্রাইভ যুক্ত হয়েছে!',
            'You can close this window and return to the app. Click "Verify connection" there if it does not update by itself.',
            'এই উইন্ডোটি বন্ধ করে অ্যাপে ফিরে যান। নিজে থেকে না বদলালে সেখানে "সংযোগ যাচাই করুন" চাপুন।'],
        'denied' => ['Connection cancelled', 'সংযোগ বাতিল করা হয়েছে',
            'Google Drive was not connected. To try again, click "Connect Google Drive" in the app.',
            'গুগল ড্রাইভ যুক্ত হয়নি। আবার চেষ্টা করতে অ্যাপে "গুগল ড্রাইভ যুক্ত করুন" চাপুন।'],
        'scope_missing' => ['Drive permission not given', 'ড্রাইভের অনুমতি দেওয়া হয়নি',
            'Backups need the Google Drive permission. Click "Connect Google Drive" in the app again and tick the Google Drive box on the Google screen.',
            'ব্যাকআপের জন্য গুগল ড্রাইভের অনুমতি লাগবে। অ্যাপে আবার "গুগল ড্রাইভ যুক্ত করুন" চাপুন এবং গুগলের পেজে Google Drive-এর টিক দিন।'],
        'error' => ['Could not connect', 'যুক্ত করা যায়নি',
            'Google did not finish the connection. Please click "Connect Google Drive" in the app and try again.',
            'গুগল সংযোগ সম্পন্ন করেনি। অ্যাপে আবার "গুগল ড্রাইভ যুক্ত করুন" চাপুন।'],
        'expired' => ['This link has expired', 'লিংকের মেয়াদ শেষ',
            'Connect links work for 10 minutes. Click "Connect Google Drive" in the app to get a new one.',
            'লিংকটি ১০ মিনিট কাজ করে। নতুন লিংকের জন্য অ্যাপে "গুগল ড্রাইভ যুক্ত করুন" চাপুন।'],
        'used' => ['This link was already used', 'লিংকটি আগেই ব্যবহার হয়েছে',
            'Each connect link works once. Check the app; if Drive is not connected, click "Connect Google Drive" again.',
            'প্রতিটি লিংক একবারই কাজ করে। অ্যাপে দেখুন; যুক্ত না হলে আবার "গুগল ড্রাইভ যুক্ত করুন" চাপুন।'],
        'invalid' => ['Link not valid', 'লিংকটি সঠিক নয়',
            'Open the link from the app again. Do not edit or shorten it.',
            'অ্যাপ থেকে লিংকটি আবার খুলুন। লিংকে কোনো পরিবর্তন করবেন না।'],
        'browser' => ['Please use the same browser', 'একই ব্রাউজার ব্যবহার করুন',
            'The connection must finish in the browser where it started. Click "Connect Google Drive" in the app again.',
            'যে ব্রাউজারে শুরু হয়েছিল সেখানেই শেষ করতে হবে। অ্যাপে আবার "গুগল ড্রাইভ যুক্ত করুন" চাপুন।'],
        'not_configured' => ['Google Drive backup is not available', 'গুগল ড্রাইভ ব্যাকআপ এখন চালু নেই',
            'This server is not set up for Google Drive yet. Please contact GeckoX Technology support.',
            'এই সার্ভারে গুগল ড্রাইভ এখনো চালু করা হয়নি। GeckoX Technology সাপোর্টে যোগাযোগ করুন।'],
    ];

    private static function page(bool $ok, string $titleEn, string $titleBn, string $textEn, string $textBn, string $email = ''): void
    {
        http_response_code($ok ? 200 : 400);
        $box = $ok ? 'border-emerald-200 bg-emerald-50 text-emerald-900' : 'border-red-200 bg-red-50 text-red-800';
        $body = V::card('<div class="rounded-lg border px-4 py-3 text-sm ' . $box . '">' .
            '<p class="text-base font-semibold">' . V::e($titleEn) . '</p><p class="mt-2 text-base font-semibold" lang="bn">' . V::e($titleBn) . '</p>' .
            ($email !== '' ? '<p class="mt-3 break-all">Google account / গুগল অ্যাকাউন্ট: <b>' . V::e($email) . '</b></p>' : '') . '</div>' .
            '<p class="mt-3 text-sm text-gx-muted">' . V::e($textEn) . '</p><p class="mt-2 text-sm text-gx-muted" lang="bn">' . V::e($textBn) . '</p>');
        echo V::page('Google Drive backup', $body, null);
    }

    // ================================================================== helpers

    public static function configured(): bool
    {
        return self::clientId() !== '' && self::clientSecret() !== '';
    }

    public static function migrated(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = !in_array(self::MIGRATION, Migrator::pending(), true);
            } catch (\Throwable) {
                self::$ready = false;
            }
        }

        return self::$ready;
    }

    private static function assertReady(): void
    {
        if (!self::configured() || !self::migrated()) {
            throw self::error('GDRIVE_NOT_CONFIGURED', 'Google Drive backup is not set up on the license server yet.',
                'লাইসেন্স সার্ভারে গুগল ড্রাইভ ব্যাকআপ এখনো চালু করা হয়নি।', 503);
        }
    }

    private static function error(string $code, string $en, string $bn, int $http): ApiError
    {
        return new ApiError($code, $en, $http, ['message_bn' => $bn]);
    }

    private static function unavailable(): ApiError
    {
        return self::error('GDRIVE_UNAVAILABLE', 'Google could not be reached. The backup will be tried again later.',
            'গুগলের সাথে যোগাযোগ করা যায়নি। পরে আবার চেষ্টা করা হবে।', 502);
    }

    private static function clientId(): string
    {
        return trim((string) Config::get('google_client_id', ''));
    }

    private static function clientSecret(): string
    {
        return trim((string) Config::get('google_client_secret', ''));
    }

    private static function redirectUri(): string
    {
        $uri = trim((string) Config::get('google_redirect_uri', ''));

        return $uri !== '' ? $uri : self::absUrl('/portal/gdrive/callback');
    }

    private static function absUrl(string $path, array $q = []): string
    {
        return rtrim((string) Config::get('app_url', ''), '/') . Http::url($path, $q);
    }

    private static function link(string $productCode, string $deviceId): ?array
    {
        return Db::one('SELECT * FROM device_gdrive_links WHERE product_code = ? AND device_id = ?', [$productCode, $deviceId]);
    }

    private static function markRevoked(array $link, string $reason): void
    {
        Db::update('device_gdrive_links', ['revoked_at' => Util::now(), 'revoked_reason' => $reason, 'refresh_token_enc' => null, 'updated_at' => Util::now()],
            'id = ?', [(int) $link['id']]);
    }

    private static function hash(string $kind, string $value): string
    {
        return Crypto::secretHash('gdrive-' . $kind . '|' . $value);
    }

    private static function browserProof(string $stateHash): string
    {
        return Crypto::secretHash('gdrive-browser|' . $stateHash);
    }

    private static function aad(array $link): string
    {
        return 'gdrive-refresh|' . $link['product_code'] . '|' . $link['device_id'];
    }

    /**
     * AES-256-GCM key: from config gdrive_token_encryption_key (64 hex characters) when set, otherwise derived
     * from the server pepper. Either way through HKDF-SHA256 with its own label, so it is never the pepper itself.
     */
    private static function key(): string
    {
        $cfg = trim((string) Config::get('gdrive_token_encryption_key', ''));
        if ($cfg !== '') {
            if (!preg_match('/^[0-9a-fA-F]{64}$/', $cfg)) {
                throw new \RuntimeException('gdrive_token_encryption_key must be 64 hex characters.');
            }
            $ikm = (string) hex2bin($cfg);
        } else {
            $ikm = (string) hex2bin(Crypto::secretHash('gdrive-token-encryption'));
        }

        return hash_hkdf('sha256', $ikm, 32, 'geckox-gdrive-refresh-token-v1');
    }

    private static function encrypt(string $plain, string $aad): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag, $aad);

        return 'g1.' . Crypto::b64u($iv . $tag . $ct);
    }

    private static function decrypt(string $sealed, string $aad): ?string
    {
        $raw = str_starts_with($sealed, 'g1.') ? Crypto::b64uDecode(substr($sealed, 3)) : false;
        if ($raw === false || strlen($raw) < 29) {
            return null;
        }
        $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), $aad);

        return $pt === false ? null : $pt;
    }

    /** @return array{0: int, 1: array} HTTP status (0 = network failure) and the decoded JSON body ([] if none) */
    private static function google(string $method, string $url, array $form = [], array $headers = []): array
    {
        if (self::$transport !== null) {
            [$status, $body] = (self::$transport)($method, $url, $form, $headers);
        } elseif (!function_exists('curl_init')) {
            error_log('[gdrive] PHP curl extension missing');
            [$status, $body] = [0, ''];
        } else {
            $ch = curl_init($url);
            $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'User-Agent: GeckoX-License-Panel/2.1'], $headers)];
            if ($method === 'POST') {
                $opt[CURLOPT_POST] = true;
                $opt[CURLOPT_POSTFIELDS] = http_build_query($form, '', '&');
            }
            curl_setopt_array($ch, $opt);
            $resp = curl_exec($ch);
            $status = $resp === false ? 0 : (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($resp === false) {
                error_log('[gdrive] network: ' . curl_error($ch));
            }
            curl_close($ch);
            $body = is_string($resp) ? $resp : '';
        }
        $json = json_decode((string) $body, true);

        return [(int) $status, is_array($json) ? $json : []];
    }

    /** Cron: forget connect attempts a day after they expired. */
    public static function housekeeping(): void
    {
        if (!self::migrated()) {
            return;
        }
        Db::q('DELETE FROM gdrive_connect_states WHERE expires_at < ?', [Util::now() - 86400]);
    }
}
