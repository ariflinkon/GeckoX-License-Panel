<?php
/**
 * Customer portal: offline activation for server-installed products.
 *
 * The app shows a request code (its installation key, domain and versions,
 * signed by the installation's own private key). The customer pastes it
 * here with the license key, from any device with internet, and downloads a
 * license file to upload into the app. Same activation rules and slot
 * limits as online activation (LicenseV2::bind).
 */
declare(strict_types=1);

namespace GeckoX;

use GeckoX\View as V;

final class Portal
{
    public const REQUEST_PREFIX = 'GX-OFFLINE-V2';

    public static function handle(string $method, string $path): void
    {
        Http::securityHeaders();
        if (Config::get('require_https', true) && !LicenseV2::isHttps()) {
            http_response_code(403);
            echo 'HTTPS is required.';

            return;
        }

        match ($method . ' ' . rtrim($path, '/')) {
            'GET /portal/offline-activation' => self::form(),
            'POST /portal/offline-activation' => self::submit(),
            'GET /portal/gdrive/connect' => GDriveBroker::connect(),
            'GET /portal/gdrive/callback' => GDriveBroker::callback(),
            default => self::notFound(),
        };
    }

    private static function form(?string $error = null, string $code = ''): void
    {
        $body = V::card(
            '<p class="mb-4 text-sm text-gx-muted">For a GeckoX app that cannot reach the internet. In the app, open <b>License → Offline activation</b>, copy the request code, paste it here with your license key, then upload the downloaded file into the app.<br>
            <span lang="bn">ইন্টারনেট ছাড়া চলা অ্যাপের জন্য। অ্যাপের লাইসেন্স পেজ থেকে রিকোয়েস্ট কোড কপি করে এখানে লাইসেন্স কী সহ দিন, তারপর ডাউনলোড করা ফাইলটি অ্যাপে আপলোড করুন।</span></p>' .
            ($error ? '<div class="mb-4 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">' . V::e($error) . '</div>' : '') .
            V::form('/portal/offline-activation',
                V::textarea('request_code', 'Request code / রিকোয়েস্ট কোড', $code, true) .
                V::input('license_key', 'License key / লাইসেন্স কী', '', 'text', ['required' => true, 'autocomplete' => 'off', 'placeholder' => 'GXT-…']) .
                V::button('Get license file / লাইসেন্স ফাইল নিন')),
            'Offline activation');
        echo V::page('GeckoX offline activation', $body, null);
    }

    private static function submit(): void
    {
        Auth::checkCsrf();
        $code = trim(Http::post('request_code'));
        try {
            if (!Util::rateLimit('portal:offline:' . Util::ip(), (int) Util::setting('portal_rl_per_hour', '10'), 3600)) {
                throw new ApiError('RATE_LIMITED', 'Too many attempts. Please wait an hour and try again.', 429);
            }
            $file = self::activate($code, Http::post('license_key'));
        } catch (ApiError $e) {
            Util::event('system', 'portal', null, null, 'portal.offline_refused', ['code' => $e->codeName]);
            self::form($e->getMessage(), $code);

            return;
        }

        header_remove('Content-Security-Policy');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="geckox-license-' . $file['license']['license_id'] . '.gxl"');
        echo json_encode($file, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    /**
     * Validate a request code and activate. Returns the license file contents.
     *
     * @return array{format: string, v: int, token: string, license: array, server_time: int}
     */
    public static function activate(string $requestCode, string $licenseKey): array
    {
        $parts = explode('.', $requestCode);
        $payloadRaw = count($parts) === 2 ? Crypto::b64uDecode($parts[0]) : false;
        $sig = count($parts) === 2 ? Crypto::b64uDecode($parts[1]) : false;
        $req = $payloadRaw !== false ? json_decode($payloadRaw, true) : null;
        if (!is_array($req) || $sig === false || ($req['v'] ?? null) !== 2) {
            throw new ApiError('VALIDATION', 'The request code is not complete. Copy it again from the app.');
        }

        $product = LicenseV2::product((string) ($req['product'] ?? ''));
        $pub = Crypto::b64uDecode((string) ($req['installation_public_key'] ?? ''));
        if ($pub === false || strlen($pub) !== 64 || !hash_equals(Crypto::deviceIdFromKey($pub), (string) ($req['installation_id'] ?? ''))) {
            throw new ApiError('VALIDATION', 'The request code is not valid.');
        }
        if (!Crypto::verifyDevice($pub, self::REQUEST_PREFIX . "\n" . $parts[0], $sig)) {
            throw new ApiError('SIGNATURE_INVALID', 'The request code was changed after the app created it. Copy it again from the app.', 403);
        }
        $age = Util::now() - (int) ($req['iat'] ?? 0);
        if ($age > 7 * 86400 || $age < -86400) {
            throw new ApiError('VALIDATION', 'This request code is older than 7 days. Create a new one in the app.');
        }

        $info = LicenseV2::installationInfo($req);
        $lic = LicenseV2::findByKey($licenseKey, $product);
        LicenseV2::rateLimitLicense($lic);
        [$lic, $dev] = LicenseV2::bind($lic, $product, (string) $req['installation_id'], $pub, $info);
        Util::event('device', (string) $req['installation_id'], (int) $lic['id'], (int) $lic['customer_id'], 'installation.offline_activated', ['domain' => $info['domain']]);
        Subscriptions::checkAbuse($lic);

        $out = LicenseV2::response($lic, $product, $dev, false);

        return ['format' => 'geckox-license-file', 'v' => 2, 'token' => $out['token'], 'license' => $out['license'], 'server_time' => Util::now()];
    }

    private static function notFound(): void
    {
        http_response_code(404);
        echo V::page('Not found', V::card('<p class="text-sm">This page does not exist.</p>'), null);
    }
}
