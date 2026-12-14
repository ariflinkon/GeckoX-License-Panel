<?php
/**
 * Dev-only router for tests/gdrive_broker_check.php (not reachable from the web; the folder is web-denied).
 * Same dispatch as public/index.php, with Google's endpoints replaced by a fake that the check script controls
 * through files in GX_TEST_DIR.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';
GeckoX\Migrate::ensure();

$dir = (string) getenv('GX_TEST_DIR');
if (is_file("$dir/no-google-config")) {
    GeckoX\Config::set('google_client_id', '');
}
GeckoX\GDriveBroker::$transport = static function (string $method, string $url, array $form, array $headers) use ($dir): array {
    $mode = is_file("$dir/google-mode") ? trim((string) file_get_contents("$dir/google-mode")) : 'ok';
    file_put_contents("$dir/google-calls.log", json_encode(['method' => $method, 'url' => $url, 'form' => $form, 'headers' => $headers]) . "\n", FILE_APPEND);
    $json = static fn (int $s, array $b): array => [$s, json_encode($b)];
    if ($mode === 'down') {
        return [0, ''];
    }
    if ($url === 'https://oauth2.googleapis.com/token' && ($form['grant_type'] ?? '') === 'authorization_code') {
        $challenge = trim((string) @file_get_contents("$dir/challenge"));
        if ($form['code'] !== 'good-code' || rtrim(strtr(base64_encode(hash('sha256', (string) $form['code_verifier'], true)), '+/', '-_'), '=') !== $challenge
            || $form['client_secret'] !== 'test-secret' || $form['redirect_uri'] !== 'http://127.0.0.1:' . getenv('GX_TEST_PORT') . '/portal/gdrive/callback') {
            return $json(400, ['error' => 'invalid_grant']);
        }
        $scope = $mode === 'no-drive-scope' ? 'openid https://www.googleapis.com/auth/userinfo.email' : 'openid https://www.googleapis.com/auth/userinfo.email https://www.googleapis.com/auth/drive.file';
        $idt = 'e30.' . rtrim(strtr(base64_encode(json_encode(['email' => 'owner.samity@gmail.com', 'email_verified' => true])), '+/', '-_'), '=') . '.sig';
        return $json(200, ['access_token' => 'ya29.first', 'refresh_token' => '1//refresh-secret-XYZ', 'expires_in' => 3599, 'scope' => $scope, 'token_type' => 'Bearer', 'id_token' => $idt]);
    }
    if ($url === 'https://oauth2.googleapis.com/token' && ($form['grant_type'] ?? '') === 'refresh_token') {
        if ($mode === 'invalid-grant' || $form['refresh_token'] !== '1//refresh-secret-XYZ') {
            return $json(400, ['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.']);
        }
        if ($mode === 'google-500') {
            return $json(500, ['error' => 'internal_failure']);
        }
        return $json(200, ['access_token' => 'ya29.fresh', 'expires_in' => 3599, 'scope' => 'https://www.googleapis.com/auth/drive.file openid', 'token_type' => 'Bearer']);
    }
    if ($url === 'https://oauth2.googleapis.com/revoke') {
        return $json(200, []);
    }
    return $json(404, ['error' => 'unknown fake endpoint']);
};

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
if (str_starts_with($path, '/assets/')) {
    return false;                                   // static files from public/ when started with -t public (page previews)
}
if (str_starts_with($path, '/api/v2/')) {
    GeckoX\LicenseV2::handle($method, $path);
} elseif (str_starts_with($path, '/api/')) {
    GeckoX\Api::handle($method, $path);
} elseif (str_starts_with($path, '/portal/')) {
    GeckoX\Portal::handle($method, $path);
} else {
    http_response_code(404);
}
