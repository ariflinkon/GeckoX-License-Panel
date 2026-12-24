<?php
/**
 * Dev-only end-to-end check of Farm in the panel (not reachable from the web; the folder is web-denied).
 *
 *   php tests/farm_check.php
 *
 * Same set-up as store_check.php: a throw-away SQLite database, PHP's built-in server and signed Store API calls.
 * Checks the product, its plans and entitlements, the 14-day trial, license states, trial to paid, and the plan screen. Exit code 0 = every check passed.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/gx-farm-' . bin2hex(random_bytes(4));
mkdir("$tmp/keys", 0700, true);
$port = 21000 + random_int(0, 999);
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


echo "Farm checks ($base)\n";

$code = static fn (array $r) => $r['json']['error']['code'] ?? (($r['json']['ok'] ?? false) ? 'OK' : 'NONE');
$buy = static function (string $customer, string $plan, string $orderId, array $more = []) use ($order): array {
    return $order($orderId, ['external_id' => $customer, 'name' => "Customer $customer", 'email' => "c$customer@example.com"],
        [['line_id' => '1', 'product' => 'geckox-farm', 'plan' => $plan, 'hosting' => 'cloud'] + $more])['json']['items'][0] ?? [];
};

// ---------------------------------------------------------------- product, plans, entitlements
$pid = (int) db()::val("SELECT id FROM products WHERE code = 'geckox-farm'");
$prod = db()::one('SELECT * FROM products WHERE id = ?', [$pid]);
$check('product with a 14-day trial option', $prod['key_prefix'] === 'GXFM' && $prod['kind'] === 'installation' && $prod['hosting'] === 'cloud' && $prod['trial_options'] === '20160', $prod);
$check('code and key prefix fit their columns', strlen($prod['code']) <= 16 && strlen($prod['key_prefix']) <= 8);
$plans = array_column(db()::all('SELECT * FROM plans WHERE product_id = ? ORDER BY sort', [$pid]), null, 'code');
$codes = ['mobile-s', 'mobile-m', 'mobile-l', 'web-s', 'web-m', 'web-l', 'both-s', 'both-m', 'both-l', 'dealer'];
$check('three packages in three sizes and one for dealers, trial only on one', array_keys($plans) === [...$codes, 'free'] && array_filter(array_map(fn ($p) => (int) $p['trial_days'], $plans)) === ['both-m' => 14], $plans);
$check('the free step is there but off', $plans['free']['status'] !== 'active' && array_unique(array_column(array_diff_key($plans, ['free' => 1]), 'status')) === ['active']);
$check('7 extra days and 14 days without a connection', array_unique(array_map(fn ($p) => [(int) $p['grace_days'], (int) $p['offline_days']], $plans), SORT_REGULAR) === ['mobile-s' => [7, 14]]);
$ents = array_map(fn ($p) => json_decode($p['entitlements'], true), $plans);
$check('where each package runs', array_map(fn ($c) => $ents[$c]['platforms'], ['mobile-l', 'web-l', 'both-l', 'dealer']) === [['android', 'ios'], ['web'], ['web', 'android', 'ios'], ['web', 'android', 'ios']], $ents);
$check('birds and cattle of each size', array_map(fn ($c) => [$ents[$c]['max_birds'], $ents[$c]['max_cattle']], ['mobile-s', 'web-m', 'both-l', 'dealer']) === [[2000, 10], [10000, 50], [30000, 200], [null, null]], $ents);
$check('only a dealer looks after other farms', array_keys(array_filter($ents, fn ($e) => $e['dealer_panel'])) === ['dealer'] && $ents['dealer']['max_contract_farms'] > 0, $ents);
$check('nothing about safety can be switched off', !array_intersect(array_keys($ents['mobile-s']), ['withdrawal', 'vaccines', 'signals', 'antibiotics', 'export', 'backup']));
db()::q("UPDATE plans SET name = 'Edited' WHERE product_id = ? AND code = 'both-m'", [$pid]);
$migration = require $root . '/database/migrations/2026_12_25_023_farm_product_and_plans.php';
$migration();
$migration();
$check('migration is safe to run again and keeps edits', db()::val("SELECT name FROM plans WHERE product_id = ? AND code = 'both-m'", [$pid]) === 'Edited'
    && (int) db()::val('SELECT COUNT(*) FROM plans WHERE product_id = ?', [$pid]) === 11);
$cat = array_values(array_filter($store('GET', '/api/store/v1/catalog')['json']['products'], fn ($p) => $p['code'] === 'geckox-farm'))[0] ?? [];
$check('catalog sells the ten plans and not the free one', array_column($cat['plans'] ?? [], 'code') === $codes, $cat);

// ---------------------------------------------------------------- license object
$trial = $buy('71', 'both-m', '7001', ['trial' => true, 'start_now' => true]);
$check('trial of 14 days starts with the order', $trial['status'] === 'issued' && abs($trial['license']['expires_at'] - time() - 14 * 86400) < 60, $trial);
$check('trial license carries the phone and the web', ($trial['license']['plan']['entitlements']['platforms'] ?? null) === ['web', 'android', 'ios'], $trial['license'] ?? null);
$check('another plan offers no trial', ($buy('72', 'mobile-s', '7002', ['trial' => true])['status'] ?? '') === 'error');
$check('a second trial is refused', ($buy('71', 'both-m', '7003', ['trial' => true])['status'] ?? '') === 'refused');
$check('the free step cannot be ordered while it is off', ($buy('74', 'free', '7005')['status'] ?? '') === 'error');
$sub = $buy('73', 'mobile-s', '7004');
$S = $sub['license']['license_id'];
$check('subscription license carries the entitlements', ($sub['license']['plan']['entitlements']['max_birds'] ?? null) === 2000 && ($sub['license']['plan']['entitlements']['platforms'] ?? null) === ['android', 'ios'], $sub);
$check('the subscription has 7 extra days', (int) db()::val('SELECT grace_until - period_end FROM subscriptions WHERE license_id = ?', [$lic($S)['id']]) === 7 * 86400);
$T = $trial['license']['license_id'];
$P = $buy('71', 'both-m', '7010', ['convert_trial' => $T])['license']['license_id'] ?? '';
$r = $store('GET', "/api/store/v1/licenses/$P?customer=71");
$check('trial to paid gives a running license', $P !== '' && $P !== $T && ($r['json']['license']['plan']['code'] ?? '') === 'both-m', $r['json']);
$check('another customer cannot read it', $code($store('GET', "/api/store/v1/licenses/$P?customer=73")) === 'NOT_FOUND');

// ---------------------------------------------------------------- a bigger package in the middle of the term
$small = $buy('72', 'mobile-s', '7020')['license'] ?? [];
$change = static fn (string $customer, string $license, string $plan, string $orderId): array => $order($orderId, ['external_id' => $customer, 'name' => "Customer $customer", 'email' => "c$customer@example.com"],
    [['line_id' => '1', 'change_plan' => $license, 'plan' => $plan]])['json']['items'][0] ?? [];
$r = $change('72', $small['license_id'] ?? '', 'both-s', '7021');
$check('the package changes at once and the end stays', ($r['status'] ?? '') === 'renewed' && ($r['license']['plan']['code'] ?? '') === 'both-s' && ($r['license']['license_id'] ?? '') === $small['license_id'] && $r['license']['expires_at'] === $small['expires_at'], $r);
$again = $change('72', $small['license_id'], 'both-s', '7021');
$check('the same order twice changes nothing more', ($again['license']['expires_at'] ?? 0) === $small['expires_at'], $again);
$check('another customer cannot change it', ($change('73', $small['license_id'], 'both-m', '7022')['code'] ?? '') === 'NOT_FOUND');
$check('a package that does not exist is refused', ($change('72', $small['license_id'], 'both-x', '7023')['code'] ?? '') === 'VALIDATION');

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

$proId = (int) $plans['both-m']['id'];
$page = $get("/admin/plans/edit?id=$proId");
$body = (string) $page['body'];
$check('plan form has fields for the size', $page['status'] === 200 && !array_filter(['max_birds', 'max_cattle', 'max_contract_farms', 'dealer_panel'], fn ($k) => !str_contains($body, "name=\"$k\"")));
$post('/admin/plans/save', ['id' => $proId, 'product_id' => $pid, 'name' => 'Both', 'code' => 'both-m', 'status' => 'active', 'sort' => 80, 'billing_months' => 1, 'max_installations' => 1, 'trial_days' => 14, 'grace_days' => 7,
    'offline_days' => 14, 'modules' => 'core', 'reason' => 'Test edit', 'other_entitlements' => json_encode(['platforms' => $ents['both-m']['platforms']]),
    'max_birds' => 12000, 'max_cattle' => 50, 'max_batches' => '', 'max_contract_farms' => 0, 'dealer_panel' => '0']);
$saved = json_decode((string) db()::val('SELECT entitlements FROM plans WHERE id = ?', [$proId]), true);
$check('saving the form keeps where the package runs', ($saved['platforms'] ?? null) === ['web', 'android', 'ios'] && $saved['max_birds'] === 12000 && $saved['dealer_panel'] === false && ($saved['max_batches'] ?? null) === null, $saved);

$log = (string) @file_get_contents("$tmp/server.log");
$check('no PHP warnings or errors in the server log', !preg_match('/PHP (Warning|Fatal|Parse|Deprecated|Notice)/', $log), substr($log, 0, 800));

echo $fails === 0 ? "All checks passed.\n" : "$fails check(s) FAILED.\n";
exit($fails === 0 ? 0 : 1);
