<?php
/**
 * Public license API v1. JSON over HTTPS. No shared secrets: devices authenticate with their own
 * non-exportable key (challenge-response); activation additionally requires the license key.
 */
declare(strict_types=1);

namespace GeckoX;

final class Api
{
    private const ROUTES = [
        'POST /api/v1/auth/challenge' => ['challenge', 'challenge'],
        'POST /api/v1/license/activate' => ['activate', 'activate'],
        'POST /api/v1/license/verify' => ['verify', 'verify'],
        'POST /api/v1/license/refresh' => ['refresh', 'verify'],
        'POST /api/v1/license/deactivate' => ['deactivate', 'deactivate'],
        'GET /api/v1/license/status' => ['status', 'verify'],
        'POST /api/v1/device/reset-request' => ['reset_request', 'reset'],
        'POST /api/v1/device/replace' => ['replace', 'activate'],
        'GET /api/v1/health' => ['health', 'health'],
        // Google Drive backup broker (2.1.0, additive): docs/gdrive-backup-api.md
        'POST /api/v1/backup/gdrive/init' => ['gdrive_init', 'gdrive'],
        'POST /api/v1/backup/gdrive/token' => ['gdrive_token', 'gdrive'],
        'POST /api/v1/backup/gdrive/disconnect' => ['gdrive_disconnect', 'gdrive'],
    ];

    public static function handle(string $method, string $path): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Request-Id: ' . Util::requestId());
        header('X-Content-Type-Options: nosniff');
        $route = self::ROUTES[$method . ' ' . rtrim($path, '/')] ?? null;
        $endpoint = $route[0] ?? 'unknown';
        $in = [];
        $licenseId = null;
        try {
            if (!$route) {
                throw new ApiError('NOT_FOUND', 'Unknown endpoint.', 404);
            }
            if (Config::get('require_https', true) && !self::isHttps()) {
                throw new ApiError('HTTPS_REQUIRED', 'HTTPS is required.', 403);
            }
            [$name, $limitClass] = $route;
            if (!self::allowed($limitClass)) {
                Util::security('warning', 'api.rate_limited', ['endpoint' => $name]);
                throw new ApiError('RATE_LIMITED', 'Too many requests. Please wait and try again.', 429);
            }
            $in = $method === 'GET' ? self::headersInput() : self::jsonInput();
            $out = match ($name) {
                'health' => ['ok' => true, 'server_time' => Util::now(), 'api' => 'v1'],
                'challenge' => LicenseService::challenge((string) ($in['product'] ?? ''), (string) ($in['device_id'] ?? '')),
                'activate' => LicenseService::activate($in),
                'verify', 'refresh' => LicenseService::verify($in, 'verify', true),
                'status' => LicenseService::verify($in, 'status', false),
                'deactivate' => LicenseService::deactivate($in),
                'reset_request' => LicenseService::resetRequest($in),
                'replace' => LicenseService::replace($in),
                'gdrive_init' => GDriveBroker::init($in),
                'gdrive_token' => GDriveBroker::token($in),
                'gdrive_disconnect' => GDriveBroker::disconnect($in),
            };
            $licenseId = isset($out['license']['license_id']) ? (int) Db::val('SELECT id FROM licenses WHERE public_id = ?', [$out['license']['license_id']]) : null;
            if (str_starts_with($name, 'gdrive_') && isset($out['license_id'])) {
                $licenseId = (int) Db::val('SELECT id FROM licenses WHERE public_id = ?', [$out['license_id']]) ?: null;
            }
            self::log($endpoint, 'ok', $licenseId, $in);
            http_response_code(200);
            echo json_encode(['ok' => true, 'request_id' => Util::requestId()] + $out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (ApiError $e) {
            self::log($endpoint, $e->codeName, $licenseId, $in);
            http_response_code($e->http);
            echo json_encode(['ok' => false, 'error' => ['code' => $e->codeName, 'message' => $e->getMessage()] + $e->extra,
                'request_id' => Util::requestId(), 'server_time' => Util::now()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            error_log('[license-api ' . Util::requestId() . '] ' . $e);           // details stay in the server log, never in the response
            try {
                self::log($endpoint, 'SERVER_ERROR', $licenseId, $in);
            } catch (\Throwable) {
            }
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => ['code' => 'SERVER_ERROR', 'message' => 'The license server had a problem. Please try again later.'],
                'request_id' => Util::requestId()], JSON_UNESCAPED_SLASHES);
        }
    }

    private static function isHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443
            || (Config::get('trust_proxy_https', false) && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
    }

    private static function jsonInput(): array
    {
        $raw = (string) file_get_contents('php://input', false, null, 0, 16385);
        if (strlen($raw) > 16384) {
            throw new ApiError('VALIDATION', 'Request too large.', 413);
        }
        $in = json_decode($raw, true);
        if (!is_array($in)) {
            throw new ApiError('VALIDATION', 'Request body must be a JSON object.');
        }
        foreach ($in as $k => $v) {
            if (!is_string($k) || (!is_scalar($v) && $v !== null) || (is_string($v) && strlen($v) > 2000)) {
                throw new ApiError('VALIDATION', 'Invalid field: ' . (is_string($k) ? $k : '?'));
            }
        }
        return $in;
    }

    private static function headersInput(): array
    {
        return [
            'product' => (string) ($_SERVER['HTTP_X_PRODUCT'] ?? ''), 'device_id' => (string) ($_SERVER['HTTP_X_DEVICE_ID'] ?? ''),
            'nonce' => (string) ($_SERVER['HTTP_X_NONCE'] ?? ''), 'signature' => (string) ($_SERVER['HTTP_X_SIGNATURE'] ?? ''),
            'app_version' => (string) ($_SERVER['HTTP_X_APP_VERSION'] ?? ''),
        ];
    }

    private static function allowed(string $class): bool
    {
        $limits = ['challenge' => 120, 'activate' => (int) Util::setting('rl_activate_per_hour', '20'), 'verify' => 240,
            'deactivate' => 30, 'reset' => 10, 'health' => 600, 'gdrive' => 60];
        return Util::rateLimit('api:' . $class . ':' . Util::ip(), $limits[$class] ?? 60, 3600);
    }

    private static function log(string $endpoint, string $result, ?int $licenseId, array $in): void
    {
        Db::insert('api_log', ['at' => Util::now(), 'endpoint' => $endpoint, 'result' => substr($result, 0, 40), 'license_id' => $licenseId ?: null,
            'device_id' => isset($in['device_id']) ? substr((string) $in['device_id'], 0, 40) : null, 'ip' => Util::ip(),
            'request_id' => Util::requestId(), 'app_version' => isset($in['app_version']) ? substr((string) $in['app_version'], 0, 20) : null]);
    }
}
