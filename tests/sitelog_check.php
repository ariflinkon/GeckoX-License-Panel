<?php
/**
 * Dev-only end-to-end check of GeckoX Site Log in the panel (not reachable from the web; the folder is web-denied).
 *
 *   php tests/sitelog_check.php
 *
 * Same set-up as store_check.php: a throw-away SQLite database, PHP's built-in server and signed Store API calls.
 * Checks the product, its plans and entitlements, app devices with their platform limits, sign-out, license states,
 * trial to paid, and the plan and subscription screens. Exit code 0 = every check passed.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/gx-sitelog-' . bin2hex(random_bytes(4));
mkdir("$tmp/keys", 0700, true);
$port = 20000 + random_int(0, 999);
$base = "http://127.0.0.1:$port";
file_put_contents("$tmp/config.php", '<?php return ' . var_export([
    'db_dsn' => "sqlite:$tmp/db.sqlite", 'db_user' => '', 'db_pass' => '', 'app_url' => $base, 'base_path' => '',
    'pepper' => bin2hex(random_bytes(32)), 'key_dir' => "$tmp/keys", 'signing_kid' => 'k1', 'require_https' => false,
    'trust_proxy_https' => false, 'display_timezone' => 'Asia/Dhaka', 'mail_from' => '',
], true) . ';');
putenv("GECKOX_CONFIG=$tmp/config.php");
require $root . '/app/bootstrap.php';
ini_set('display_errors', '1');

use GeckoX\Crypto;
use GeckoX\Db;
use GeckoX\Store;
use GeckoX\Util;

Db::installSchema($root . '/database/schema.sql');
GeckoX\Migrator::run();
GeckoX\Migrate::ensure();
Crypto::generateSigningKey('k1');
$now = time();
[$kid, $secret] = Store::createClient('geckox.net test', '', 0);
Util::saveSetting('store_webhook_url', "$base/hook");
$whsec = Store::newWebhookSecret(0);
Db::insert('admins', ['email' => 'boss@example.com', 'name' => 'Boss Admin', 'role' => 'super_admin', 'password_hash' => GeckoX\Auth::hash('Correct-Horse-9'),
    'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);

$cmd = sprintf('GECKOX_CONFIG=%s GX_TEST_DIR=%s PHP_CLI_SERVER_WORKERS=4 exec php -S 127.0.0.1:%d %s',
    escapeshellarg("$tmp/config.php"), escapeshellarg($tmp), $port, escapeshellarg(__DIR__ . '/store_router.php'));
$server = proc_open($cmd, [1 => ['file', "$tmp/server.log", 'a'], 2 => ['file', "$tmp/server.log", 'a']], $pipes);
register_shutdown_function(static function () use ($server, $tmp) {
    proc_terminate($server);
    if (!getenv('GX_KEEP')) {
        exec('rm -rf ' . escapeshellarg($tmp));
    } else {
        echo "kept $tmp\n";
    }
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}

/** A fresh connection for every look at the database: the server process writes it meanwhile. */
function db(): string
{
    (new ReflectionProperty(Db::class, 'pdo'))->setValue(null, null);

    return Db::class;
}

$fails = 0;
$check = static function (string $name, bool $ok, mixed $detail = null) use (&$fails): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . ($ok || $detail === null ? '' : '  → ' . substr(json_encode($detail, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 600)) . PHP_EOL;
    $fails += $ok ? 0 : 1;
};
$http = static function (string $method, string $url, ?string $body = null, array $headers = [], string $jar = '') : array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 30]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    if ($jar !== '') {
        curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    }
    $resp = (string) curl_exec($ch);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return ['status' => $status, 'head' => substr($resp, 0, $hs), 'body' => substr($resp, $hs), 'json' => json_decode(substr($resp, $hs), true)];
};
/** A signed Store API call, exactly as docs/store-api.md describes. */
$store = static function (string $method, string $pathQ, ?array $body = null) use ($http, $base, $kid, $secret): array {
    $raw = $body === null ? '' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $ts = (string) time();
    $nonce = bin2hex(random_bytes(16));
    $sig = hash_hmac('sha256', strtoupper($method) . "\n" . $pathQ . "\n" . $ts . "\n" . $nonce . "\n" . hash('sha256', $raw), $secret);

    return $http($method, $base . $pathQ, $raw === '' ? null : $raw, ['Content-Type: application/json', "X-GX-Key: $kid", "X-GX-Timestamp: $ts", "X-GX-Nonce: $nonce", "X-GX-Signature: $sig"]);
};
$order = static function (string $id, array $customer, array $items) use ($store): array {
    return $store('POST', '/api/store/v1/orders', ['order' => ['id' => $id, 'number' => 'GX-' . $id], 'customer' => $customer, 'items' => $items]);
};
$lic = static fn (string $publicId) => db()::one('SELECT * FROM licenses WHERE public_id = ?', [$publicId]);


echo "GeckoX Site Log checks ($base)\n";

$devKey = static function (): array {
    $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    $ec = openssl_pkey_get_details($k)['ec'];
    $xy = str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);

    return ['device_id' => Crypto::deviceIdFromKey($xy), 'public_key' => Crypto::b64u($xy)];
};
$reg = static fn (string $lic, string $customer, array $key, string $platform, array $more = []) => $store('POST', "/api/store/v1/licenses/$lic/devices",
    $more + ['customer' => $customer, 'platform' => $platform, 'name' => 'Phone', 'app_version' => '1.0.0'] + $key);
$code = static fn (array $r) => $r['json']['error']['code'] ?? (($r['json']['ok'] ?? false) ? 'OK' : 'NONE');
$buy = static function (string $customer, string $plan, string $orderId, array $more = []) use ($order): array {
    return $order($orderId, ['external_id' => $customer, 'name' => "Customer $customer", 'email' => "c$customer@example.com"],
        [['line_id' => '1', 'product' => 'geckox-sitelog', 'plan' => $plan, 'hosting' => 'cloud'] + $more])['json']['items'][0] ?? [];
};

// ---------------------------------------------------------------- product, plans, entitlements
$pid = (int) db()::val("SELECT id FROM products WHERE code = 'geckox-sitelog'");
$prod = db()::one('SELECT * FROM products WHERE id = ?', [$pid]);
$check('product with a 7-day trial option', $prod['key_prefix'] === 'GXSL' && $prod['kind'] === 'installation' && $prod['hosting'] === 'cloud' && $prod['trial_options'] === '10080', $prod);
$plans = array_column(db()::all('SELECT * FROM plans WHERE product_id = ? ORDER BY sort', [$pid]), null, 'code');
$check('three plans, trial only on Pro', array_map(fn ($p) => (int) $p['trial_days'], $plans) === ['starter' => 0, 'pro' => 7, 'business' => 0], $plans);
$ents = array_map(fn ($p) => json_decode($p['entitlements'], true), $plans);
$check('every plan has the same 13 entitlements', count(array_unique(array_map(fn ($e) => implode(',', array_keys($e)), $ents))) === 1 && count($ents['pro']) === 13, $ents);
$check('entitlement keys and values follow the panel rules', array_reduce($ents, fn ($ok, $e) => $ok && !array_filter($e, fn ($v, $k) => !preg_match('/^[a-z0-9_]{1,40}$/', $k)
    || !(is_int($v) || is_bool($v) || $v === null || (is_array($v) && array_is_list($v))), ARRAY_FILTER_USE_BOTH), true));
db()::q("UPDATE plans SET name = 'Pro edited' WHERE product_id = ? AND code = 'pro'", [$pid]);
$migration = require $root . '/database/migrations/2026_12_22_014_sitelog_product_and_plans.php';
$migration();
$migration();
$check('migration is safe to run again and keeps edits', db()::val("SELECT name FROM plans WHERE product_id = ? AND code = 'pro'", [$pid]) === 'Pro edited'
    && (int) db()::val('SELECT COUNT(*) FROM plans WHERE product_id = ?', [$pid]) === 3);
$cat = array_values(array_filter($store('GET', '/api/store/v1/catalog')['json']['products'], fn ($p) => $p['code'] === 'geckox-sitelog'))[0] ?? [];
$check('catalog sells the three plans', array_column($cat['plans'] ?? [], 'code') === ['starter', 'pro', 'business'], $cat);

// ---------------------------------------------------------------- license object
$trial = $buy('71', 'pro', '7001', ['trial' => true, 'start_now' => true]);
$check('Pro trial of 7 days starts with the order', $trial['status'] === 'issued' && abs($trial['license']['expires_at'] - time() - 7 * 86400) < 60, $trial);
$check('trial license carries the plan and its entitlements', ($trial['license']['plan']['code'] ?? '') === 'pro' && ($trial['license']['plan']['entitlements']['trial_ai_logs'] ?? null) === 15, $trial['license'] ?? null);
$check('Starter offers no trial', ($buy('72', 'starter', '7002', ['trial' => true])['status'] ?? '') === 'error');
$check('a second trial is refused', ($buy('71', 'pro', '7003', ['trial' => true])['status'] ?? '') === 'refused');
$sub = $buy('73', 'starter', '7004');
$check('subscription license carries the entitlements', ($sub['license']['plan']['entitlements']['platforms'] ?? null) === ['web', 'android', 'ios'] && ($sub['license']['plan']['entitlements']['summary_reports'] ?? null) === false, $sub);
$S = $sub['license']['license_id'];
$T = $trial['license']['license_id'];

// ---------------------------------------------------------------- devices: identity
$a = $devKey();
$r = $reg($S, '73', $a, 'android');
$check('phone registered', $code($r) === 'OK' && $r['json']['device']['platform'] === 'android' && $r['json']['license']['active_devices'] === 1, $r['json']);
$check('device list shows the platform', ($r['json']['license']['devices'][0]['platform'] ?? '') === 'android', $r['json']);
$aId = $r['json']['device']['id'];
$r = $reg($S, '73', $a, 'android', ['app_version' => '1.0.1']);
$check('same phone again keeps its slot', $code($r) === 'OK' && $r['json']['device']['id'] === $aId && $r['json']['license']['active_devices'] === 1 && $r['json']['license']['devices'][0]['app_version'] === '1.0.1', $r['json']);
$check('device_id must come from the key', $code($reg($S, '73', ['device_id' => $a['device_id']] + $devKey(), 'android')) === 'VALIDATION');
$check('a broken key is refused', $code($reg($S, '73', ['device_id' => $a['device_id'], 'public_key' => 'abc'], 'android')) === 'VALIDATION');
$check('an unknown platform is refused', $code($reg($S, '73', $devKey(), 'web')) === 'VALIDATION');
$check('another customer cannot use this license', $code($reg($S, '71', $devKey(), 'android')) === 'NOT_FOUND');
$check('a key active on another customer\'s license is refused', $code($reg($T, '71', $a, 'android')) === 'CONFLICT');

// ---------------------------------------------------------------- devices: limits
$check('Starter has no desktop app', $code($reg($S, '73', $devKey(), 'windows')) === 'PLATFORM_NOT_ALLOWED');
$r = $reg($S, '73', $b = $devKey(), 'ios');
$check('Android and iOS share the phone limit: second phone fits', $code($r) === 'OK', $r['json']);
$bId = $r['json']['device']['id'];
$r = $reg($S, '73', $devKey(), 'android');
$check('third phone is over the limit, with counts', $code($r) === 'DEVICE_LIMIT_REACHED' && $r['json']['error']['active_devices'] === 2 && $r['json']['error']['max_devices'] === 2, $r['json']);
$pro = $buy('74', 'pro', '7005')['license']['license_id'];
$codes = [];
foreach (['windows', 'macos', 'windows', 'macos'] as $p) {
    $codes[] = $code($reg($pro, '74', $devKey(), $p));
}
$check('Windows and macOS share the computer limit of 3', $codes === ['OK', 'OK', 'OK', 'DEVICE_LIMIT_REACHED'], $codes);
$check('computers do not use phone slots', $code($reg($pro, '74', $devKey(), 'ios')) === 'OK');
$setEnt = static function (string $plan, array $change) use ($pid): void {
    $e = json_decode(db()::val('SELECT entitlements FROM plans WHERE product_id = ? AND code = ?', [$pid, $plan]), true);
    db()::q('UPDATE plans SET entitlements = ? WHERE product_id = ? AND code = ?', [json_encode(array_filter($change + $e, fn ($v) => $v !== 'unset')), $pid, $plan]);
};
$setEnt('business', ['max_mobile_devices' => null, 'max_desktop_devices' => 'unset']);
$biz = $buy('75', 'business', '7006')['license']['license_id'];
$check('null means unlimited', $code($reg($biz, '75', $devKey(), 'android')) === 'OK');
$check('a missing limit means not allowed', $code($reg($biz, '75', $devKey(), 'macos')) === 'DEVICE_LIMIT_REACHED');

// ---------------------------------------------------------------- the last slot, asked for by many at once
$one = $buy('76', 'starter', '7007')['license']['license_id'];
$reg($one, '76', $devKey(), 'android');
$multi = curl_multi_init();
$handles = [];
for ($i = 0; $i < 12; $i++) {
    $uri = "/api/store/v1/licenses/$one/devices";
    $raw = json_encode(['customer' => '76', 'platform' => 'android', 'name' => "P$i"] + $devKey());
    $ts = (string) time();
    $nonce = bin2hex(random_bytes(16));
    $h = curl_init($base . $uri);
    curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $raw, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-GX-Key: $kid", "X-GX-Timestamp: $ts", "X-GX-Nonce: $nonce",
        'X-GX-Signature: ' . hash_hmac('sha256', "POST\n$uri\n$ts\n$nonce\n" . hash('sha256', $raw), $secret)]]);
    curl_multi_add_handle($multi, $h);
    $handles[] = $h;
}
do {
    curl_multi_exec($multi, $running);
    curl_multi_select($multi, 0.2);
} while ($running);
$ok = count(array_filter($handles, fn ($h) => (json_decode((string) curl_multi_getcontent($h), true)['ok'] ?? false) === true));
$check('12 phones at once: exactly one gets the last slot', $ok === 1 && (int) db()::val("SELECT COUNT(*) FROM devices WHERE license_id = ? AND status = 'active'", [$lic($one)['id']]) === 2, $ok);

// ---------------------------------------------------------------- sign-out and release
$r = $store('POST', "/api/store/v1/licenses/$S/devices/$bId/sign-out", ['customer' => '73']);
$check('sign-out frees the slot', $code($r) === 'OK' && $r['json']['license']['active_devices'] === 1, $r['json']);
$check('sign-out twice is harmless', $code($store('POST', "/api/store/v1/licenses/$S/devices/$bId/sign-out", ['customer' => '73'])) === 'OK');
$check('another customer cannot sign a device out', $code($store('POST', "/api/store/v1/licenses/$S/devices/$aId/sign-out", ['customer' => '71'])) === 'NOT_FOUND');
$r = $reg($S, '73', $b, 'ios');
$check('a signed-out phone can come back', $code($r) === 'OK' && $r['json']['device']['id'] === $bId, $r['json']);
$r = $store('POST', "/api/store/v1/licenses/$S/devices/$aId/release", ['customer' => '73']);
$check('sign-outs do not count toward the self-release limit', $code($r) === 'OK' && $r['json']['releases_left'] === 1, $r['json']);
$log = db()::one("SELECT * FROM events WHERE license_id = ? AND action = 'device.activated' ORDER BY id LIMIT 1", [$lic($S)['id']]);
$check('device.activated is recorded with the platform', (json_decode((string) ($log['detail'] ?? ''), true)['platform'] ?? '') === 'android', $log);
$check('device.activated reaches geckox.net', str_contains((string) @file_get_contents("$tmp/hooks.log"), 'device.activated'));

// ---------------------------------------------------------------- license states
$state = static function (string $id, array $set) use ($lic): void {
    db()::update('licenses', $set, 'public_id = ?', [$id]);
};
foreach (['suspended' => 'LICENSE_SUSPENDED', 'revoked' => 'LICENSE_REVOKED', 'expired' => 'LICENSE_EXPIRED'] as $status => $want) {
    $state($S, ['status' => $status]);
    $check("$status license: $want", $code($reg($S, '73', $b, 'ios')) === $want);
}
$check('a device can sign out of a stopped license', $code($store('POST', "/api/store/v1/licenses/$S/devices/$bId/sign-out", ['customer' => '73'])) === 'OK');
$state($S, ['status' => 'active']);
$period = static fn (int $end, int $grace) => db()::q('UPDATE subscriptions SET period_end = ?, grace_until = ? WHERE license_id = ?', [time() + $end, time() + $grace, $lic($S)['id']]);
$period(-100, 86400);
$check('extra days after the period still work', $code($reg($S, '73', $b, 'ios')) === 'OK');
$period(-200, -100);
$check('after the extra days: LICENSE_EXPIRED', $code($reg($S, '73', $b, 'ios')) === 'LICENSE_EXPIRED');

// ---------------------------------------------------------------- trial to paid keeps the devices
$t1 = $devKey();
$check('trial takes a computer', $code($reg($T, '71', $t1, 'windows')) === 'OK');
$paid = $buy('71', 'pro', '7010', ['convert_trial' => $T]);
$P = $paid['license']['license_id'] ?? '';
$r = $store('GET', "/api/store/v1/licenses/$P?customer=71");
$check('paid license keeps the trial\'s device and platform', $P !== $T && ($r['json']['license']['devices'][0]['platform'] ?? '') === 'windows' && $r['json']['license']['active_devices'] === 1, $r['json']);
$check('the old trial takes no more devices', $code($reg($T, '71', $devKey(), 'windows')) === 'LICENSE_EXPIRED');
$check('the same device on the paid license uses no new slot', $code($r = $reg($P, '71', $t1, 'windows')) === 'OK' && $r['json']['license']['active_devices'] === 1);

// ---------------------------------------------------------------- admin screens
$jar = "$tmp/cookies.txt";
$page = $http('GET', "$base/admin/login", null, [], $jar);
preg_match('/name="_csrf" value="([^"]+)"/', $page['body'], $m);
$csrf = $m[1] ?? '';
$r = $http('POST', "$base/admin/login", http_build_query(['_csrf' => $csrf, 'email' => 'boss@example.com', 'password' => 'Correct-Horse-9']), [], $jar);
$check('admin sign-in', $r['status'] === 302 || $r['status'] === 303, [$r['status'], substr($r['body'], 0, 300)]);
$get = function (string $path) use ($http, $base, $jar, &$csrf): array {
    $r = $http('GET', $base . $path, null, [], $jar);
    if (preg_match('/name="_csrf" value="([^"]+)"/', $r['body'], $m)) {
        $csrf = $m[1];
    }

    return $r;
};
$post = function (string $path, array $f) use ($http, $base, $jar, &$csrf): array {
    return $http('POST', $base . $path, http_build_query(['_csrf' => $csrf] + $f), [], $jar);
};

$proId = (int) $plans['pro']['id'];
$page = $get("/admin/plans/edit?id=$proId");
$body = (string) $page['body'];
$check('plan form has fields for the limits', $page['status'] === 200 && str_contains($body, 'name="voice_minutes_month"') && str_contains($body, 'name="summary_reports"') && str_contains($body, 'windows'));
$form = ['id' => $proId, 'product_id' => $pid, 'name' => 'Pro', 'code' => 'pro', 'status' => 'active', 'sort' => 20, 'billing_months' => 1, 'max_installations' => 1, 'trial_days' => 7, 'grace_days' => 3,
    'offline_days' => 14, 'modules' => 'core', 'reason' => 'Test edit', 'hide_geckox_mark' => '1', 'summary_reports' => '1', 'other_entitlements' => '{"platforms":["web","android","ios","windows","macos"]}'];
foreach ($ents['pro'] as $k => $v) {
    $form += is_int($v) ? [$k => $k === 'max_users' ? 9 : $v] : [];
}
$post('/admin/plans/save', $form);
$saved = json_decode((string) db()::val('SELECT entitlements FROM plans WHERE id = ?', [$proId]), true);
$expect = ['max_users' => 9, 'modules' => ['core']] + $ents['pro'];
ksort($saved);
ksort($expect);
$check('saving the form keeps every entitlement', $saved === $expect, $saved);
$page = $get('/admin/subscriptions/view?id=' . $lic($P)['id']);
$check('subscription page shows the platform of each device', $page['status'] === 200 && str_contains($page['body'], 'Platform') && str_contains($page['body'], '>Windows<'), strip_tags(substr($page['body'], -1500)));

$log = (string) @file_get_contents("$tmp/server.log");
$check('no PHP warnings or errors in the server log', !preg_match('/PHP (Warning|Fatal|Parse|Deprecated|Notice)/', $log), substr($log, 0, 800));

echo $fails === 0 ? "All checks passed.\n" : "$fails check(s) FAILED.\n";
exit($fails === 0 ? 0 : 1);
