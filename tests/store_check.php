<?php
/**
 * Dev-only end-to-end check of 2.2.0 (not reachable from the web; the folder is web-denied).
 *
 *   php tests/store_check.php
 *
 * Builds a throw-away SQLite database from database/schema.sql + every migration, starts PHP's built-in server with
 * tests/store_router.php (the real public/index.php plus a fake geckox.net webhook receiver) and checks, over HTTP:
 * any-length periods (8 months…), renewals and same-product re-purchases, trial → paid upgrades ("convert_trial"),
 * GET /orders/{id}, customer name/business mapping, WooCommerce gone, expiry-reminder webhooks, API key deletion,
 * and that every changed admin page (Orders, Reports + CSV, Store API, name check, menus) renders for a Super Admin.
 * Needs: php-cli 8.2+ with pdo_sqlite, openssl and curl. Exit code 0 = every check passed.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/gx-store-' . bin2hex(random_bytes(4));
mkdir("$tmp/keys", 0700, true);
$port = 19000 + random_int(0, 999);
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

echo "Store API and admin checks ($base)\n";

// ---------------------------------------------------------------- products and plans
$r = $store('PUT', '/api/store/v1/products/PSEM', ['category' => 'excel', 'name' => 'Pharmacy Stock & Expiry Manager Pro']);
$check('device product created over the API', ($r['json']['created'] ?? null) === true, $r['json']);
$store('PUT', '/api/store/v1/products/SAMITI', ['category' => 'excel', 'name' => 'SamityX Pro']);
$r = $store('PUT', '/api/store/v1/products/geckox-grocery', ['category' => 'cloud', 'name' => 'Grocery & Super Shop Pro']);
$check('server product created over the API', ($r['json']['product']['kind'] ?? '') === 'subscription', $r['json']);
$gid = (int) db()::val("SELECT id FROM products WHERE code = 'geckox-grocery'");
foreach ([['starter', 'Starter', 12], ['business', 'Business', 12]] as $i => [$code, $name, $m]) {
    db()::q('DELETE FROM plans WHERE product_id = ? AND code = ?', [$gid, $code]);
    db()::insert('plans', ['product_id' => $gid, 'code' => $code, 'name' => $name, 'billing_months' => $m, 'entitlements' => '{}', 'trial_days' => 14, 'grace_days' => 7,
        'offline_days' => 14, 'max_installations' => 1, 'sort' => $i, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
}
$cat = $store('GET', '/api/store/v1/catalog')['json'];
$psem = array_values(array_filter($cat['products'] ?? [], fn ($p) => $p['code'] === 'PSEM'))[0] ?? [];
$check('catalog says any 1–120 months is accepted', ($psem['term_months'] ?? null) === ['min' => 1, 'max' => 120], $psem);

// ---------------------------------------------------------------- customers: name vs business
$r = $store('PUT', '/api/store/v1/customers/1042', ['name' => 'Md Newaz Sharif', 'business' => 'Sharif Pharmacy', 'email' => 'newaz@example.com', 'mobile' => '01711000001']);
$check('PUT customer: name is the person, business the company', ($r['json']['customer']['name'] ?? '') === 'Md Newaz Sharif' && ($r['json']['customer']['business'] ?? '') === 'Sharif Pharmacy', $r['json']);
$cust = ['external_id' => '1042', 'name' => 'Md Newaz Sharif', 'business' => 'Sharif Pharmacy', 'email' => 'newaz@example.com'];

// a profile that arrived the wrong way round (business sent as the name), then a correct order
$order('900', ['external_id' => '2001', 'name' => 'Rahman Traders', 'business' => 'Rahman Traders', 'email' => 'rahman@example.com', 'mobile' => '01811000002'],
    [['line_id' => '1', 'product' => 'SAMITI', 'license' => 'lifetime']]);
$order('901', ['external_id' => '2001', 'name' => 'Abdur Rahman', 'business' => 'Rahman Traders', 'email' => 'rahman@example.com'], [['line_id' => '1', 'product' => 'SAMITI', 'license' => 'lifetime']]);
$c = db()::one("SELECT * FROM customers WHERE external_ref = 'geckox:2001'");
$check('order corrects a name that was the business name (no overwrite needed)', $c['name'] === 'Abdur Rahman' && $c['pharmacy_name'] === 'Rahman Traders', $c);
$order('902', ['external_id' => '2002', 'email' => 'only.email@example.com'], [['line_id' => '1', 'product' => 'SAMITI', 'license' => 'lifetime']]);
$order('903', ['external_id' => '2002', 'name' => 'Nusrat Jahan', 'business' => 'Jahan Store', 'email' => 'only.email@example.com'], [['line_id' => '1', 'product' => 'SAMITI', 'license' => 'lifetime']]);
$c = db()::one("SELECT * FROM customers WHERE external_ref = 'geckox:2002'");
$check('order replaces an e-mail stand-in name and a copied business name', $c['name'] === 'Nusrat Jahan' && $c['pharmacy_name'] === 'Jahan Store', $c);
$order('904', ['external_id' => '2002', 'name' => 'Someone Else', 'email' => 'only.email@example.com'], [['line_id' => '1', 'product' => 'SAMITI', 'license' => 'lifetime']]);
$check('order does not overwrite a good name without "overwrite"', db()::val("SELECT name FROM customers WHERE external_ref = 'geckox:2002'") === 'Nusrat Jahan');
$order('905', ['external_id' => '2002', 'name' => 'Nusrat J. Khan', 'email' => 'only.email@example.com', 'overwrite' => true], [['line_id' => '1', 'product' => 'SAMITI', 'license' => 'lifetime']]);
$check('order with customer.overwrite=true updates the name', db()::val("SELECT name FROM customers WHERE external_ref = 'geckox:2002'") === 'Nusrat J. Khan');

// ---------------------------------------------------------------- any-length periods, renewals, re-purchases
$r = $order('1001', $cust, [['line_id' => '1', 'product' => 'PSEM', 'license' => 'term:8', 'name' => 'PSEM – 8 months']]);
$it = $r['json']['items'][0] ?? [];
$check('term:8 issues an 8-month license with a key', ($it['status'] ?? '') === 'issued' && !empty($it['key']) && ($it['license']['term_months'] ?? 0) === 8, $r['json']);
$L8 = (string) ($it['license']['license_id'] ?? '');
foreach (['term:121' => 'over-120', 'term:0' => 'zero'] as $spec => $why) {
    $r = $order('1002-' . $why, $cust, [['line_id' => '1', 'product' => 'PSEM', 'license' => $spec]]);
    $check("term months $why is refused", ($r['json']['items'][0]['status'] ?? '') === 'error', $r['json']);
}
db()::update('licenses', ['activated_at' => $now, 'expires_at' => $now + 10 * 86400], 'public_id = ?', [$L8]);
$r = $order('1003', $cust, [['line_id' => '1', 'renew' => $L8, 'months' => 18]]);
$l = $lic($L8);
$check('renew by 18 months adds to the current end', ($r['json']['items'][0]['status'] ?? '') === 'renewed' && abs((int) $l['expires_at'] - GeckoX\LicenseService::addMonths($now + 10 * 86400, 18)) < 5, [$r['json'], $l]);
db()::update('licenses', ['expires_at' => $now - 5 * 86400, 'status' => 'expired'], 'public_id = ?', [$L8]);
$r = $order('1004', $cust, [['line_id' => '1', 'product' => 'PSEM', 'license' => 'term:3', 'extend_existing' => true]]);
$l = $lic($L8);
$check('same package bought again extends the ended license from today', ($r['json']['items'][0]['status'] ?? '') === 'renewed' && $l['status'] === 'active'
    && abs((int) $l['expires_at'] - GeckoX\LicenseService::addMonths(time(), 3)) < 30 && empty($r['json']['items'][0]['key']), [$r['json'], $l]);
$r = $order('1005', $cust, [['line_id' => '1', 'product' => 'PSEM', 'license' => 'renew:6']]);
$check('license "renew:6" on a product also extends the same license', ($r['json']['items'][0]['license']['license_id'] ?? '') === $L8 && ($r['json']['items'][0]['action'] ?? '') === 'renew:6', $r['json']);
$r = $order('1006', $cust, [['line_id' => '1', 'product' => 'PSEM', 'license' => 'term:12']]);
$check('without extend_existing a second license is still issued', ($r['json']['items'][0]['status'] ?? '') === 'issued' && ($r['json']['items'][0]['license']['license_id'] ?? '') !== $L8, $r['json']);
$r = $order('1003', $cust, [['line_id' => '1', 'renew' => $L8, 'months' => 18]]);
$check('a repeated order line is not applied twice', db()::val("SELECT COUNT(*) FROM events e JOIN licenses l ON l.id = e.license_id WHERE l.public_id = ? AND e.action = 'license.renewed'", [$L8]) == 3, $r['json']);

// ---------------------------------------------------------------- trial → paid upgrade
$r = $order('1101', $cust, [['line_id' => '1', 'product' => 'PSEM', 'license' => 'trial:1440']]);
$T = (string) ($r['json']['items'][0]['license']['license_id'] ?? '');
$check('trial issued', ($r['json']['items'][0]['status'] ?? '') === 'issued' && $T !== '', $r['json']);
$tid = (int) $lic($T)['id'];
db()::insert('devices', ['license_id' => $tid, 'product_id' => (int) $lic($T)['product_id'], 'device_id' => 'DEV-TRIAL-1', 'public_key' => 'x', 'device_name' => 'Shop PC', 'status' => 'active', 'active_slot' => 1,
    'registered_at' => $now, 'last_verified_at' => $now]);
$other = $order('1102', ['external_id' => '3003', 'name' => 'Other Person', 'email' => 'other@example.com'], [['line_id' => '1', 'product' => 'PSEM', 'license' => 'lifetime', 'convert_trial' => $T]]);
$check('someone else\'s trial in convert_trial is ignored (issued normally)', ($other['json']['items'][0]['status'] ?? '') === 'issued' && $lic($T)['status'] === 'active', $other['json']);
$r = $order('1103', $cust, [['line_id' => '1', 'product' => 'PSEM', 'license' => 'term:12', 'convert_trial' => $T]]);
$it = $r['json']['items'][0] ?? [];
$paid = $lic((string) ($it['license']['license_id'] ?? ''));
$check('convert_trial upgrades the trial: converted, linked, devices moved, new key', ($it['status'] ?? '') === 'issued' && !empty($it['key']) && $lic($T)['status'] === 'converted'
    && (int) ($paid['converted_from_id'] ?? 0) === $tid && (int) db()::val('SELECT license_id FROM devices WHERE device_id = ?', ['DEV-TRIAL-1']) === (int) $paid['id']
    && ($it['action'] ?? '') === 'convert:term:12', [$it, $lic($T)]);
$check('conversion is recorded by the store (trial.converted)', db()::val("SELECT actor_type FROM events WHERE license_id = ? AND action = 'trial.converted'", [$tid]) === 'store');
$r = $order('1104', $cust, [['line_id' => '1', 'product' => 'PSEM', 'license' => 'lifetime', 'convert_trial' => $T]]);
$check('an already converted trial is ignored: the line issues normally', ($r['json']['items'][0]['status'] ?? '') === 'issued' && ($r['json']['items'][0]['license']['type'] ?? '') === 'lifetime', $r['json']);

// ---------------------------------------------------------------- subscriptions
$r = $order('1201', $cust, [['line_id' => '1', 'product' => 'geckox-grocery', 'plan' => 'starter', 'months' => 12, 'hosting' => 'cloud']]);
$S = (string) ($r['json']['items'][0]['license']['license_id'] ?? '');
$check('subscription issued', ($r['json']['items'][0]['status'] ?? '') === 'issued' && $S !== '', $r['json']);
$r = $order('1202', $cust, [['line_id' => '1', 'product' => 'geckox-grocery', 'plan' => 'business', 'months' => 6, 'extend_existing' => true]]);
$l = $lic($S);
$check('subscription bought again: period added and plan changed on the same license', ($r['json']['items'][0]['status'] ?? '') === 'renewed'
    && (int) db()::val("SELECT COUNT(*) FROM subscriptions WHERE license_id = ? AND status = 'active'", [(int) $l['id']]) === 2
    && db()::val('SELECT code FROM plans WHERE id = ?', [(int) $l['plan_id']]) === 'business', [$r['json'], $l]);
$r = $order('1203', ['external_id' => '4004', 'name' => 'Trial Shop Owner', 'business' => 'Trial Shop', 'email' => 'trialshop@example.com'],
    [['line_id' => '1', 'product' => 'geckox-grocery', 'plan' => 'starter', 'trial' => true]]);
$ST = (string) ($r['json']['items'][0]['license']['license_id'] ?? '');
$r = $order('1204', ['external_id' => '4004', 'name' => 'Trial Shop Owner', 'business' => 'Trial Shop', 'email' => 'trialshop@example.com'],
    [['line_id' => '1', 'product' => 'geckox-grocery', 'plan' => 'starter', 'months' => 12, 'convert_trial' => $ST]]);
$it = $r['json']['items'][0] ?? [];
$check('server trial upgrade: subscription created from the trial', ($it['status'] ?? '') === 'issued' && ($it['license']['type'] ?? '') === 'subscription' && $lic($ST)['status'] === 'converted'
    && ($it['action'] ?? '') === 'convert:starter', [$it, $lic($ST)]);

// ---------------------------------------------------------------- order lookup (reconciliation)
$r = $store('GET', '/api/store/v1/orders/1103');
$check('GET /orders/{id} returns the delivered line with key and license', ($r['json']['items'][0]['status'] ?? '') === 'issued' && !empty($r['json']['items'][0]['key']), $r['json']);
$r = $store('GET', '/api/store/v1/orders/never-sent');
$check('GET /orders/{id} for an order that was never delivered → 404', $r['status'] === 404 && ($r['json']['error']['code'] ?? '') === 'NOT_FOUND', $r['json']);

// ---------------------------------------------------------------- WooCommerce is gone
$r = $http('POST', "$base/api/v1/integrations/woocommerce", '{"event":"ping"}', ['Content-Type: application/json']);
$check('the WooCommerce endpoint no longer exists', $r['status'] === 404, $r['body']);
$check('Shop class is gone', !class_exists('GeckoX\\Shop') && !is_file($root . '/app/Shop.php'));

// ---------------------------------------------------------------- expiry reminders
db();
$Lexp = $lic($L8);
Db::update('licenses', ['expires_at' => time() + 6 * 86400 + 3600, 'status' => 'active'], 'id = ?', [(int) $Lexp['id']]);
$sid = (int) $lic($S)['id'];
Db::update('subscriptions', ['period_end' => time() - 3600, 'grace_until' => time() + 6 * 86400], 'license_id = ?', [$sid]);
$T2 = $order('1301', ['external_id' => '5005', 'name' => 'Week Trial', 'email' => 'week@example.com'], [['line_id' => '1', 'product' => 'PSEM', 'license' => 'trial:10080']])['json']['items'][0]['license']['license_id'] ?? '';
$T1 = $order('1302', ['external_id' => '5006', 'name' => 'Day Trial', 'email' => 'day@example.com'], [['line_id' => '1', 'product' => 'PSEM', 'license' => 'trial:1440']])['json']['items'][0]['license']['license_id'] ?? '';
db();
Db::update('licenses', ['trial_started_at' => time() - 5 * 86400, 'trial_expires_at' => time() + 2 * 86400], 'public_id = ?', [$T2]);
Db::update('licenses', ['trial_started_at' => time() - 3600, 'trial_expires_at' => time() + 20 * 3600], 'public_id = ?', [$T1]);
Db::q("UPDATE webhook_outbox SET status = 'sent'");                       // only look at what the reminders queue
@unlink("$tmp/hooks.log");
$n = Store::expiryReminders();
$q = fn () => array_map(fn ($w) => json_decode($w['payload'], true), Db::all("SELECT payload FROM webhook_outbox WHERE status = 'queued' ORDER BY id"));
$evs = $q();
$by = [];
foreach ($evs as $e) {
    $by[$e['data']['license']['license_id'] ?? ''] = $e;
}
$check('reminders queued for the 7-day license, the ended subscription and the 7-day trial only', $n === 3 && count($evs) === 3 && !isset($by[$T1]), [$n, array_map(fn ($e) => [$e['type'], $e['data']['license']['license_id'], $e['data']['days_left']], $evs)]);
$e = $by[$L8] ?? [];
$check('license.expiring: days_left 7, kind term, one-click renewal item', ($e['type'] ?? '') === 'license.expiring' && ($e['data']['days_left'] ?? 0) === 7 && ($e['data']['kind'] ?? '') === 'term'
    && ($e['data']['renew']['order_item']['renew'] ?? '') === $L8 && ($e['data']['renew']['order_item']['months'] ?? 0) === 6 && ($e['data']['customer']['external_id'] ?? '') === '1042', $e);
$e = $by[$S] ?? [];
$check('subscription period over → license.expired (days_left 0, grace_until)', ($e['type'] ?? '') === 'license.expired' && ($e['data']['days_left'] ?? -1) === 0 && ($e['data']['kind'] ?? '') === 'subscription'
    && ($e['data']['grace_until'] ?? 0) > time() && ($e['data']['renew']['plan'] ?? '') === 'business', $e);
$e = $by[$T2] ?? [];
$check('trial.expiring: days_left 3 with an upgrade item (convert_trial)', ($e['type'] ?? '') === 'license.expiring' && ($e['data']['days_left'] ?? 0) === 3 && ($e['data']['kind'] ?? '') === 'trial'
    && ($e['data']['renew']['order_item']['convert_trial'] ?? '') === $T2, $e);
$check('running the cron again sends nothing twice', Store::expiryReminders() === 0);
Db::update('licenses', ['expires_at' => time() + 2 * 86400], 'id = ?', [(int) $Lexp['id']]);
Store::expiryReminders();
$last = json_decode((string) Db::val("SELECT payload FROM webhook_outbox WHERE event = 'license.expiring' ORDER BY id DESC LIMIT 1"), true);
$check('closer to the end → the 3-day reminder', ($last['data']['days_left'] ?? 0) === 3 && ($last['data']['license']['license_id'] ?? '') === $L8, $last);
[$sent] = Store::deliver(50, 8);
$hooks = array_map(fn ($l) => json_decode($l, true), array_filter(explode("\n", (string) @file_get_contents("$tmp/hooks.log"))));
$okSig = $hooks && array_reduce($hooks, fn ($ok, $h) => $ok && hash_equals(hash_hmac('sha256', $h['headers']['ts'] . '.' . $h['body'], $whsec), $h['headers']['sig']), true);
$check('reminders are delivered to the website, signed', $sent >= 4 && count($hooks) >= 4 && $okSig, [$sent, count($hooks)]);
Util::saveSetting('expiry_reminder_days', '');
Db::update('licenses', ['expires_at' => time() + 86400 - 60], 'id = ?', [(int) $Lexp['id']]);
$fresh = static fn (string $code): string => (string) shell_exec('GECKOX_CONFIG=' . escapeshellarg("$tmp/config.php") . ' php -r ' . escapeshellarg('require ' . var_export($root . '/app/bootstrap.php', true) . '; ' . $code) . ' 2>&1');
$check('reminder days emptied in settings → no reminders (fresh process, like the cron)', trim($fresh('echo GeckoX\Store::expiryReminders();')) === '0', $fresh('echo GeckoX\Store::expiryReminders();'));

// ---------------------------------------------------------------- API keys: delete
[$unusedKid] = Store::createClient('never used', '', 0);
$unused = (int) Db::val('SELECT id FROM api_clients WHERE key_id = ?', [$unusedKid]);
$live = (int) Db::val('SELECT id FROM api_clients WHERE key_id = ?', [$kid]);
try {
    Store::deleteClient($live, 1);
    $check('a key in use cannot be deleted before it is revoked', false);
} catch (GeckoX\ApiError $e) {
    $check('a key in use cannot be deleted before it is revoked', $e->codeName === 'VALIDATION');
}

// ---------------------------------------------------------------- admin pages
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
$fine = fn (array $r) => $r['status'] === 200 && !str_contains($r['body'], 'Something went wrong');
$dash = $get('/admin');
$check('dashboard renders', $fine($dash), substr(strip_tags($dash['body']), 0, 300));
preg_match('/<nav aria-label="Main">(.*?)<\/nav>/s', $dash['body'], $nm);
$nav = html_entity_decode(strip_tags(str_replace('<', ' <', $nm[1] ?? '')));
$check('sidebar: new groups and names, no WooCommerce', str_contains($nav, 'Sales & Licensing') && str_contains($nav, 'System') && str_contains($nav, 'Orders')
    && str_contains($nav, 'geckox.net Store API') && !str_contains($nav, 'WooCommerce') && !str_contains($nav, 'GeckoX orders')
    && strpos($nav, 'Orders') < strpos($nav, 'Licenses') && strpos($nav, 'Trials') < strpos($nav, 'Reports'), preg_replace('/\s+/', ' ', $nav));
$o = $get('/admin/orders');
$check('Orders page lists geckox.net orders, titled "Orders"', $fine($o) && str_contains($o['body'], '#GX-1103') && str_contains($o['body'], '>Orders<') && !str_contains($o['body'], 'WooCommerce'));
$r = $get('/admin/website-orders');
$check('old GeckoX orders address redirects to Orders', in_array($r['status'], [302, 303], true) && str_contains($r['head'], '/admin/orders'));
$r = $get('/admin/shop');
$check('old WooCommerce orders address redirects to Orders', in_array($r['status'], [302, 303], true) && str_contains($r['head'], '/admin/orders'));
$s = $get('/admin/settings');
$check('System Settings has no WooCommerce card', $fine($s) && !str_contains($s['body'], 'WooCommerce'));
foreach (GeckoX\Reports::TABS as $t => $label) {
    $r = $get('/admin/reports?tab=' . $t . '&range=all');
    $check("Reports → $label renders", $fine($r) && str_contains($r['body'], 'gx-tab is-active'), substr(strip_tags($r['body']), 0, 300));
    $csv = $get('/admin/reports?tab=' . $t . '&range=all&export=csv');
    $lines = array_filter(explode("\n", $csv['body']));
    $check("Reports → $label CSV export", $csv['status'] === 200 && str_contains($csv['head'], 'text/csv') && count($lines) >= 2, [$csv['status'], substr($csv['body'], 0, 200)]);
}
$r = $get('/admin/reports?tab=trials&range=all');
$check('Trials report counts the trials and the upgrade', (bool) preg_match('/Trials issued.*?>(\d+)</s', $r['body'], $mm) && (int) $mm[1] === 4, $mm[1] ?? null);
$r = $get('/admin/reports?tab=conversions&from=2020-01-01&to=2099-12-31&product_id=' . (int) Db::val("SELECT id FROM products WHERE code = 'PSEM'"));
$check('Conversions report with a date range and product filter shows the upgrade', $fine($r) && str_contains($r['body'], $T));
$r = $get('/admin/conversions');
$check('old Reports address redirects to the conversions tab', in_array($r['status'], [302, 303], true) && str_contains($r['head'], 'tab=conversions'));

// ---------------------------------------------------------------- online tool: trial starts with the order
$toolCust = ['external_id' => '4005', 'name' => 'Tender Owner', 'email' => 'tender@example.com'];
$it = $order('1210', $toolCust, [['line_id' => '1', 'product' => 'geckox-tender', 'plan' => 'pro', 'trial' => true, 'hosting' => 'cloud', 'start_now' => true]])['json']['items'][0] ?? [];
$check('tool trial starts with the order and ends in 7 days', ($it['status'] ?? '') === 'issued' && abs(($it['license']['expires_at'] ?? 0) - time() - 7 * 86400) < 60 && ($it['license']['plan']['code'] ?? '') === 'pro', $it);
$again = $order('1211', $toolCust, [['line_id' => '1', 'product' => 'geckox-tender', 'plan' => 'starter', 'trial' => true, 'start_now' => true]])['json']['items'][0] ?? [];
$check('one tool trial per customer', ($again['status'] ?? '') === 'refused', $again);
$paid = $order('1212', $toolCust, [['line_id' => '1', 'product' => 'geckox-tender', 'plan' => 'starter', 'months' => 6, 'convert_trial' => $it['license']['license_id'] ?? '']])['json']['items'][0] ?? [];
$check('tool trial becomes a 6-month subscription', ($paid['status'] ?? '') === 'issued' && ($paid['license']['type'] ?? '') === 'subscription' && ($paid['license']['expires_at'] ?? 0) > time() + 170 * 86400, $paid);

$i = $get('/admin/integrations');
$check('Store API page: Delete offered for the unused key only, reminders settings shown', $fine($i) && str_contains($i['body'], 'Delete API key &quot;never used&quot;?')
    && !str_contains($i['body'], 'Delete API key &quot;geckox.net test&quot;?') && str_contains($i['body'], 'Expiry reminders: days before the end'));
$r = $post('/admin/integrations/keys', ['do' => 'delete', 'id' => $unused]);
db();
$check('admin deletes the unused key, logged in the security log', !Db::one('SELECT id FROM api_clients WHERE id = ?', [$unused]) && Db::val("SELECT COUNT(*) FROM security_log WHERE kind = 'store.key_deleted'") >= 1, $r['status']);
$get('/admin/integrations');
$post('/admin/integrations/keys', ['do' => 'revoke', 'id' => $live]);
$get('/admin/integrations');
$post('/admin/integrations/keys', ['do' => 'delete', 'id' => $live]);
$check('a revoked key can be deleted', !db()::one('SELECT id FROM api_clients WHERE id = ?', [$live]));
db();
Store::createClient('geckox.net again', '', 0);
Db::update('customers', ['name' => 'Kabir Electronics'], "external_ref = 'geckox:3003'");
Db::update('customers', ['pharmacy_name' => 'Kabir Electronics'], "external_ref = 'geckox:3003'");
$nm = $get('/admin/customers/names');
$check('name check lists the customer whose name is the business name', $fine($nm) && str_contains($nm['body'], 'Kabir Electronics') && !str_contains($nm['body'], 'value="Md Newaz Sharif"'));
$cid3 = (int) db()::val("SELECT id FROM customers WHERE external_ref = 'geckox:3003'");
Db::q("UPDATE webhook_outbox SET status = 'sent'");
$post('/admin/customers/names', ['do' => 'sync']);
$sync = json_decode((string) db()::val("SELECT payload FROM webhook_outbox WHERE event = 'customer.sync_requested' ORDER BY id DESC LIMIT 1"), true);
$check('"Ask geckox.net to resend" queues customer.sync_requested', in_array(['external_id' => '3003'], $sync['data']['customers'] ?? [], true), $sync);
$get('/admin/customers/names');
$post('/admin/customers/names', ['do' => 'fix', 'id' => $cid3, 'name' => 'Humayun Kabir', 'business' => 'Kabir Electronics']);
$c = db()::one('SELECT * FROM customers WHERE id = ?', [$cid3]);
$check('name check saves the person and the business', $c['name'] === 'Humayun Kabir' && $c['pharmacy_name'] === 'Kabir Electronics', $c);
$lv = $get('/admin/licenses/view?id=' . (int) $lic($L8)['id']);
$check('license page: renew offers "Other number of months", orders card titled Orders', $fine($lv) && str_contains($lv['body'], 'Other number of months') && str_contains($lv['body'], 'custom_months'));
$before = (int) $lic($L8)['term_months'];
$r = $post('/admin/licenses/action', ['id' => (int) $lic($L8)['id'], 'action' => 'renew', 'renew_months' => 'custom', 'custom_months' => '8', 'reason' => 'Paid by bKash']);
$check('admin renews by a custom 8 months', (int) $lic($L8)['term_months'] === $before + 8, [$r['status'], $before, $lic($L8)['term_months']]);
$cu = $get('/admin/customers');
$check('Customers page links to the name check', $fine($cu) && str_contains($cu['body'], '/admin/customers/names'));
$sr = $get('/admin/search?q=GX-1103');
$check('search shows the order as geckox.net', $fine($sr) && str_contains($sr['body'], 'geckox.net'));
foreach (['/admin/licenses', '/admin/trials', '/admin/subscriptions', '/admin/customers/assign?cat=excel', '/admin/database'] as $pg) {
    $check("page $pg renders", $fine($get($pg)));
}

// ---------------------------------------------------------------- migration again
GeckoX\Migrator::run();
(require $root . '/database/migrations/2026_12_17_012_expiry_reminders.php')();
$check('migration 012 is safe to run twice', true);
$log = (string) @file_get_contents("$tmp/server.log");
$check('no PHP warnings or errors in the server log', !preg_match('/PHP (Warning|Fatal|Parse|Deprecated|Notice)/', $log), substr($log, 0, 800));

echo $fails === 0 ? "All checks passed.\n" : "$fails check(s) FAILED.\n";
exit($fails === 0 ? 0 : 1);
