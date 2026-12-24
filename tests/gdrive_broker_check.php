<?php
/**
 * Dev-only end-to-end check of the Google Drive backup broker (not reachable from the web; the folder is web-denied).
 *
 *   php tests/gdrive_broker_check.php
 *
 * Builds a throw-away SQLite database from database/schema.sql + every migration, starts PHP's built-in server
 * with tests/gdrive_router.php (Google replaced by a fake), activates a device over the real v1 API and then
 * drives every Google Drive route the way the SamityX Pro workbook will: challenge → sign → call.
 * Needs: php-cli 8.2+ with pdo_sqlite, openssl and curl. Exit code 0 = every check passed.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/gx-gdrive-' . bin2hex(random_bytes(4));
mkdir("$tmp/keys", 0700, true);
$port = 18000 + random_int(0, 999);
$base = "http://127.0.0.1:$port";
file_put_contents("$tmp/config.php", '<?php return ' . var_export([
    'db_dsn' => "sqlite:$tmp/db.sqlite", 'db_user' => '', 'db_pass' => '', 'app_url' => $base, 'base_path' => '',
    'pepper' => bin2hex(random_bytes(32)), 'key_dir' => "$tmp/keys", 'signing_kid' => 'k1', 'require_https' => false,
    'trust_proxy_https' => false, 'display_timezone' => 'Asia/Dhaka', 'mail_from' => '',
    'google_client_id' => 'test-client.apps.googleusercontent.com', 'google_client_secret' => 'test-secret', 'google_redirect_uri' => '',
    'gdrive_token_encryption_key' => '',
], true) . ';');
putenv("GECKOX_CONFIG=$tmp/config.php");
require $root . '/app/bootstrap.php';
ini_set('display_errors', '1');

use GeckoX\Crypto;
use GeckoX\Db;

// ---------------------------------------------------------------- database, product, license
Db::installSchema($root . '/database/schema.sql');
GeckoX\Migrator::run();
GeckoX\Migrate::ensure();
Crypto::generateSigningKey('k1');
$now = time();
$pid = Db::insert('products', ['code' => 'SAMITIPRO', 'key_prefix' => 'SMT', 'name' => 'SamityX Pro', 'version' => '1.13.0', 'status' => 'active',
    'created_at' => $now, 'updated_at' => $now]);
$cid = Db::insert('customers', ['name' => 'Test Samity', 'pharmacy_name' => 'Test Samity', 'created_at' => $now, 'updated_at' => $now]);
[$lic, $key] = GeckoX\LicenseService::create($cid, $pid, 'lifetime', [], 0);

// ---------------------------------------------------------------- server
$cmd = sprintf('GECKOX_CONFIG=%s GX_TEST_DIR=%s GX_TEST_PORT=%d exec php -S 127.0.0.1:%d %s',
    escapeshellarg("$tmp/config.php"), escapeshellarg($tmp), $port, $port, escapeshellarg(__DIR__ . '/gdrive_router.php'));
$server = proc_open($cmd, [1 => ['file', "$tmp/server.log", 'a'], 2 => ['file', "$tmp/server.log", 'a']], $pipes);
register_shutdown_function(static function () use ($server, $tmp) {
    proc_terminate($server);
    exec('rm -rf ' . escapeshellarg($tmp));
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}

/** A fresh connection for every look at the database: the server process writes it meanwhile (SQLite WAL snapshots). */
function db(): string
{
    (new ReflectionProperty(Db::class, 'pdo'))->setValue(null, null);

    return Db::class;
}

$fails = 0;
$check = static function (string $name, bool $ok, mixed $detail = null) use (&$fails): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . ($ok || $detail === null ? '' : '  → ' . json_encode($detail, JSON_UNESCAPED_SLASHES)) . PHP_EOL;
    $fails += $ok ? 0 : 1;
};
$http = static function (string $method, string $url, ?array $json = null, array $headers = []) : array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => array_merge($json !== null ? ['Content-Type: application/json'] : [], $headers)]);
    if ($json !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json));
    }
    $resp = (string) curl_exec($ch);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $head = substr($resp, 0, $hs);
    $body = substr($resp, $hs);

    return ['status' => $status, 'head' => $head, 'body' => $body, 'json' => json_decode($body, true)];
};

// ---------------------------------------------------------------- device key (what modGxCrypto does with CNG)
$pk = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$ec = openssl_pkey_get_details($pk)['ec'];
$pub = str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
$deviceId = Crypto::deviceIdFromKey($pub);
$sign = static function (string $msg) use ($pk): string {
    openssl_sign($msg, $der, $pk, OPENSSL_ALGO_SHA256);

    return Crypto::b64u(Crypto::derToRaw($der));
};
$nonce = static function () use ($http, $base, $deviceId): string {
    return (string) $http('POST', "$base/api/v1/auth/challenge", ['product' => 'SAMITIPRO', 'device_id' => $deviceId])['json']['nonce'];
};
/** Exactly what the workbook's SignedCall sends. */
$signed = static function (string $action, string $path, array $extra = [], ?string $useNonce = null, ?string $signAs = null) use ($http, $base, $deviceId, $nonce, $sign): array {
    $n = $useNonce ?? $nonce();
    $body = ['product' => 'SAMITIPRO', 'device_id' => $deviceId, 'nonce' => $n,
        'signature' => $sign('PSEM-DEVICE-V1|' . ($signAs ?? $action) . '|' . $n . '|' . $deviceId), 'app_version' => '1.13.0',
        'fingerprint_hash' => hash('sha256', 'pc')] + $extra;
    $r = $http('POST', $base . $path, $body);
    $r['nonce'] = $n;

    return $r;
};
$mode = static fn (string $m) => file_put_contents("$tmp/google-mode", $m);
$cookieFrom = static function (string $head): string {
    return preg_match('/^Set-Cookie: (gx_gdrive=[^;]+)/mi', $head, $m) ? $m[1] : '';
};
/** init → open connect_url → returns [init json, state, cookie, location] */
$start = static function () use ($signed, $http, $tmp, $cookieFrom): array {
    $init = $signed('gdrive_init', '/api/v1/backup/gdrive/init')['json'];
    $c = $http('GET', (string) $init['connect_url']);
    preg_match('/^Location: (\S+)/mi', $c['head'], $m);
    $loc = $m[1] ?? '';
    parse_str((string) parse_url($loc, PHP_URL_QUERY), $q);
    file_put_contents("$tmp/challenge", $q['code_challenge'] ?? '');

    return [$init, $q['state'] ?? '', $cookieFrom($c['head']), $loc, $q, $c];
};

echo "Google Drive broker checks ($base)\n";

// ---------------------------------------------------------------- v1 unchanged
$n = $nonce();
$act = $http('POST', "$base/api/v1/license/activate", ['product' => 'SAMITIPRO', 'license_key' => $key, 'device_id' => $deviceId,
    'device_public_key' => Crypto::b64u($pub), 'nonce' => $n, 'signature' => $sign("PSEM-DEVICE-V1|activate|$n|$deviceId"), 'device_name' => 'Office PC']);
$check('v1 activate still works', $act['status'] === 200 && isset($act['json']['token']), $act['json']);
$ver = $signed('verify', '/api/v1/license/verify');
$check('v1 verify still works', $ver['status'] === 200 && ($ver['json']['status'] ?? '') === 'active', $ver['json']);
$check('v1 health unchanged', $http('GET', "$base/api/v1/health")['json']['api'] === 'v1');
$check('unknown v1 path still 404', $http('POST', "$base/api/v1/backup/gdrive/nothing", [])['status'] === 404);

// ---------------------------------------------------------------- not configured
touch("$tmp/no-google-config");
$r = $signed('gdrive_init', '/api/v1/backup/gdrive/init');
$check('init without Google keys → 503 GDRIVE_NOT_CONFIGURED with message_bn', $r['status'] === 503 && $r['json']['error']['code'] === 'GDRIVE_NOT_CONFIGURED'
    && ($r['json']['error']['message_bn'] ?? '') !== '', $r['json']);
unlink("$tmp/no-google-config");

// ---------------------------------------------------------------- signing rules
$r = $signed('gdrive_token', '/api/v1/backup/gdrive/token', [], null, 'verify');
$check('signature made for another action → 403 SIGNATURE_INVALID', $r['status'] === 403 && $r['json']['error']['code'] === 'SIGNATURE_INVALID', $r['json']);
$r1 = $signed('gdrive_token', '/api/v1/backup/gdrive/token');
$r2 = $signed('gdrive_token', '/api/v1/backup/gdrive/token', [], $r1['nonce']);
$check('nonce replay → 403 NONCE_INVALID', $r2['status'] === 403 && $r2['json']['error']['code'] === 'NONCE_INVALID', $r2['json']);
$check('token before connecting → connected:false reason not_connected', $r1['status'] === 200 && $r1['json']['connected'] === false
    && $r1['json']['reason'] === 'not_connected', $r1['json']);
$other = $http('POST', "$base/api/v1/backup/gdrive/token", ['product' => 'SAMITIPRO', 'device_id' => str_repeat('A', 26), 'nonce' => str_repeat('a', 43), 'signature' => 'AA']);
$check('unknown device → 403 DEVICE_NOT_ACTIVE', $other['status'] === 403 && $other['json']['error']['code'] === 'DEVICE_NOT_ACTIVE', $other['json']);

// ---------------------------------------------------------------- init + connect redirect
[$init, $state, $cookie, $loc, $q] = $start();
$check('init → connect_url, poll_code, expires_in 600, license_id', str_starts_with((string) $init['connect_url'], "$base/portal/gdrive/connect?state=")
    && strlen((string) $init['poll_code']) === 32 && $init['expires_in'] === 600 && $init['license_id'] === $lic['public_id'], $init);
$check('connect → 302 to Google consent', str_starts_with($loc, 'https://accounts.google.com/o/oauth2/v2/auth?'), $loc);
$check('consent asks drive.file + email, offline, prompt=consent, PKCE S256', ($q['scope'] ?? '') === 'openid email https://www.googleapis.com/auth/drive.file'
    && $q['access_type'] === 'offline' && $q['prompt'] === 'consent' && $q['code_challenge_method'] === 'S256' && strlen($q['code_challenge']) === 43
    && $q['redirect_uri'] === "$base/portal/gdrive/callback" && $q['client_id'] === 'test-client.apps.googleusercontent.com' && !isset($q['client_secret']), $q);
$check('connect sets the browser cookie', $cookie !== '');
$p = $signed('gdrive_token', '/api/v1/backup/gdrive/token', ['poll_code' => $init['poll_code']])['json'];
$check('poll while the browser step is open → reason pending', $p['connected'] === false && $p['reason'] === 'pending', $p);

// ---------------------------------------------------------------- callback guards
$cb = static fn (array $q, string $cookie = '') => $http('GET', "$base/portal/gdrive/callback?" . http_build_query($q), null, $cookie !== '' ? ["Cookie: $cookie"] : []);
$r = $cb(['state' => $state, 'code' => 'good-code']);
$check('callback without the browser cookie → refused, link not stored', $r['status'] === 400 && str_contains($r['body'], 'same browser')
    && !db()::one('SELECT id FROM device_gdrive_links'), $r['status']);
$r = $cb(['state' => ($state[0] === 'x' ? 'y' : 'x') . substr($state, 1), 'code' => 'good-code'], $cookie);
$check('callback with a changed state → "Link not valid"', $r['status'] === 400 && str_contains($r['body'], 'Link not valid'));

// ---------------------------------------------------------------- denied at Google
$r = $cb(['state' => $state, 'error' => 'access_denied'], $cookie);
$check('Cancel at Google → bilingual "cancelled" page', $r['status'] === 400 && str_contains($r['body'], 'Connection cancelled') && str_contains($r['body'], 'সংযোগ বাতিল'));
$p = $signed('gdrive_token', '/api/v1/backup/gdrive/token', ['poll_code' => $init['poll_code']])['json'];
$check('poll after Cancel → reason denied', $p['connected'] === false && $p['reason'] === 'denied', $p);

// ---------------------------------------------------------------- Drive box unticked
[$init, $state, $cookie] = $start();
$mode('no-drive-scope');
$r = $cb(['state' => $state, 'code' => 'good-code'], $cookie);
$mode('ok');
$p = $signed('gdrive_token', '/api/v1/backup/gdrive/token', ['poll_code' => $init['poll_code']])['json'];
$check('Drive permission unticked → page asks to tick it, poll says scope_missing, nothing stored', str_contains($r['body'], 'Drive permission not given')
    && $p['reason'] === 'scope_missing' && !db()::one('SELECT id FROM device_gdrive_links'), $p);

// ---------------------------------------------------------------- expired link
[$init, $state, $cookie] = $start();
db()::q('UPDATE gdrive_connect_states SET expires_at = ? WHERE poll_hash = ?', [time() - 1, Crypto::secretHash('gdrive-poll|' . $init['poll_code'])]);
$r = $http('GET', (string) $init['connect_url']);
$p = $signed('gdrive_token', '/api/v1/backup/gdrive/token', ['poll_code' => $init['poll_code']])['json'];
$check('link older than 10 minutes → "expired" page and poll reason expired', $r['status'] === 400 && str_contains($r['body'], 'expired') && $p['reason'] === 'expired', $p);

// ---------------------------------------------------------------- the happy path
[$init, $state, $cookie] = $start();
$r = $cb(['state' => $state, 'code' => 'good-code'], $cookie);
$check('callback → success page in English and Bengali with the Gmail address', $r['status'] === 200 && str_contains($r['body'], 'Google Drive connected!')
    && str_contains($r['body'], 'গুগল ড্রাইভ যুক্ত হয়েছে') && str_contains($r['body'], 'owner.samity@gmail.com'), $r['status']);
$check('callback clears the browser cookie', str_contains($r['head'], 'gx_gdrive=deleted') || preg_match('/gx_gdrive=;/', $r['head']) === 1, $r['head']);
$calls = array_map('json_decode', file("$tmp/google-calls.log", FILE_IGNORE_NEW_LINES));
$ex = end($calls);
$check('code exchange sent client_secret + code_verifier from the server only', $ex->form->client_secret === 'test-secret' && strlen($ex->form->code_verifier) === 64);
$r = $cb(['state' => $state, 'code' => 'good-code'], $cookie);
$check('same callback again → "already used"', $r['status'] === 400 && str_contains($r['body'], 'already used'));
$row = db()::one('SELECT * FROM device_gdrive_links');
$check('link stored: email, device, license, drive scope', $row && $row['google_email'] === 'owner.samity@gmail.com' && $row['device_id'] === $deviceId
    && (int) $row['license_id'] === (int) $lic['id'] && str_contains((string) $row['scope'], 'drive.file') && (int) $row['revoked_at'] === 0, $row);
$check('refresh token is encrypted at rest (AES-256-GCM)', str_starts_with((string) $row['refresh_token_enc'], 'g1.') && !str_contains((string) $row['refresh_token_enc'], 'refresh-secret'));
$dump = (string) file_get_contents("$tmp/db.sqlite") . (string) @file_get_contents("$tmp/db.sqlite-wal");
$check('refresh token appears nowhere in the database file in plain text', !str_contains($dump, 'refresh-secret-XYZ'));

$t = $signed('gdrive_token', '/api/v1/backup/gdrive/token', ['poll_code' => $init['poll_code']])['json'];
$check('token → connected, email, fresh access_token, expires_in, folder_id ""', $t['connected'] === true && $t['email'] === 'owner.samity@gmail.com'
    && $t['access_token'] === 'ya29.fresh' && $t['expires_in'] === 3599 && $t['folder_id'] === '', $t);
$t = $signed('gdrive_token', '/api/v1/backup/gdrive/token', ['folder_id' => '1AbCdEfGhIjKlMnOpQrStUv'])['json'];
$check('token with folder_id stores it and returns it', $t['folder_id'] === '1AbCdEfGhIjKlMnOpQrStUv');
$t = $signed('gdrive_token', '/api/v1/backup/gdrive/token', ['folder_id' => '../bad id'])['json'];
$check('a malformed folder_id is ignored', $t['folder_id'] === '1AbCdEfGhIjKlMnOpQrStUv', $t);
$t = $signed('gdrive_token', '/api/v1/backup/gdrive/token')['json'];
$check('later token calls keep the folder_id', $t['folder_id'] === '1AbCdEfGhIjKlMnOpQrStUv', $t);
$logRow = db()::one("SELECT * FROM api_log WHERE endpoint = 'gdrive_token' AND result = 'ok' ORDER BY id DESC");
$check('api_log records the call with its license, and never a token', $logRow && (int) $logRow['license_id'] === (int) $lic['id']
    && !str_contains(json_encode(db()::all('SELECT * FROM api_log')), 'ya29'), $logRow);
$check('events record gdrive.connected', (bool) db()::one("SELECT id FROM events WHERE action = 'gdrive.connected' AND license_id = ?", [(int) $lic['id']]));

// ---------------------------------------------------------------- Google down
$mode('down');
$r = $signed('gdrive_token', '/api/v1/backup/gdrive/token');
$mode('ok');
$check('Google unreachable → 502 GDRIVE_UNAVAILABLE, link kept', $r['status'] === 502 && $r['json']['error']['code'] === 'GDRIVE_UNAVAILABLE'
    && (int) db()::val('SELECT revoked_at FROM device_gdrive_links') === 0, $r['json']);

// ---------------------------------------------------------------- license checks
db()::q("UPDATE licenses SET status = 'suspended' WHERE id = ?", [(int) $lic['id']]);
$r = $signed('gdrive_token', '/api/v1/backup/gdrive/token');
$check('suspended license → token refused (LICENSE_SUSPENDED)', $r['status'] === 403 && $r['json']['error']['code'] === 'LICENSE_SUSPENDED', $r['json']);
db()::q("UPDATE licenses SET status = 'active' WHERE id = ?", [(int) $lic['id']]);

// ---------------------------------------------------------------- revoked at Google (user removed access in their Google account)
$mode('invalid-grant');
$r = $signed('gdrive_token', '/api/v1/backup/gdrive/token');
$mode('ok');
$check('invalid_grant → 409 GDRIVE_REVOKED with message_bn', $r['status'] === 409 && $r['json']['error']['code'] === 'GDRIVE_REVOKED'
    && ($r['json']['error']['message_bn'] ?? '') !== '', $r['json']);
$t = $signed('gdrive_token', '/api/v1/backup/gdrive/token')['json'];
$check('afterwards → connected:false reason revoked, token forgotten', $t['connected'] === false && $t['reason'] === 'revoked'
    && db()::val('SELECT refresh_token_enc FROM device_gdrive_links') === null, $t);

// ---------------------------------------------------------------- reconnect (same account keeps the folder), then disconnect
[$init, $state, $cookie] = $start();
$cb(['state' => $state, 'code' => 'good-code'], $cookie);
$t = $signed('gdrive_token', '/api/v1/backup/gdrive/token')['json'];
$check('reconnect → connected again, same Google account keeps folder_id, one link row', $t['connected'] === true && $t['folder_id'] === '1AbCdEfGhIjKlMnOpQrStUv'
    && (int) db()::val('SELECT COUNT(*) FROM device_gdrive_links') === 1, $t);
db()::q("UPDATE licenses SET status = 'expired' WHERE id = ?", [(int) $lic['id']]);
$d = $signed('gdrive_disconnect', '/api/v1/backup/gdrive/disconnect');
$check('disconnect works even on an expired license, revokes at Google', $d['status'] === 200 && $d['json']['disconnected'] === true
    && $d['json']['google_revoked'] === true, $d['json']);
$calls = array_map('json_decode', file("$tmp/google-calls.log", FILE_IGNORE_NEW_LINES));
$check('revoke call sent the refresh token to Google', end($calls)->url === 'https://oauth2.googleapis.com/revoke' && end($calls)->form->token === '1//refresh-secret-XYZ');
db()::q("UPDATE licenses SET status = 'active' WHERE id = ?", [(int) $lic['id']]);
$t = $signed('gdrive_token', '/api/v1/backup/gdrive/token')['json'];
$check('after disconnect → connected:false', $t['connected'] === false && db()::val('SELECT refresh_token_enc FROM device_gdrive_links') === null, $t);
$d = $signed('gdrive_disconnect', '/api/v1/backup/gdrive/disconnect');
$check('disconnect again is harmless', $d['status'] === 200 && $d['json']['google_revoked'] === false, $d['json']);

// ---------------------------------------------------------------- housekeeping + migration re-run
db()::q('UPDATE gdrive_connect_states SET expires_at = ?', [time() - 2 * 86400]);
GeckoX\GDriveBroker::housekeeping();
$check('cron housekeeping deletes old connect attempts', (int) db()::val('SELECT COUNT(*) FROM gdrive_connect_states') === 0);
(require $root . '/database/migrations/2026_12_14_011_gdrive_backup.php')();
$check('migration is safe to run twice', true);

echo $fails === 0 ? "All checks passed.\n" : "$fails check(s) FAILED. Server log:\n" . @file_get_contents("$tmp/server.log");
exit($fails === 0 ? 0 : 1);
