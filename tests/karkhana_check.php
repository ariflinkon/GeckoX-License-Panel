<?php
/**
 * Dev-only end-to-end check of Factory Production & Wages (geckox-karkhana) in the panel (not reachable from the web; the folder is web-denied).
 *
 *   php tests/karkhana_check.php
 *
 * Same set-up as store_check.php: a throw-away SQLite database, PHP's built-in server and signed Store API calls.
 * Checks the product, its fifteen plans, the 7-day trial, trial to paid, and a change of plan in the middle of a term. Exit code 0 = every check passed.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/gx-karkhana-' . bin2hex(random_bytes(4));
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

echo "Factory Production & Wages checks ($base)\n";

$buy = static function (string $customer, string $plan, string $orderId, array $more = []) use ($order): array {
    return $order($orderId, ['external_id' => $customer, 'name' => "Customer $customer", 'email' => "c$customer@example.com"],
        [['line_id' => '1', 'product' => 'geckox-karkhana', 'plan' => $plan, 'hosting' => 'cloud'] + $more])['json']['items'][0] ?? [];
};
$change = static function (string $customer, string $license, string $plan, string $orderId) use ($order): array {
    return $order($orderId, ['external_id' => $customer, 'name' => "Customer $customer", 'email' => "c$customer@example.com"],
        [['line_id' => '1', 'change_plan' => $license, 'plan' => $plan]])['json']['items'][0] ?? [];
};

// ---------------------------------------------------------------- product and plans
$pid = (int) db()::val("SELECT id FROM products WHERE code = 'geckox-karkhana'");
$prod = db()::one('SELECT * FROM products WHERE id = ?', [$pid]);
$check('cloud product with a 7-day trial option', $prod['key_prefix'] === 'GXKM' && $prod['hosting'] === 'cloud' && $prod['trial_options'] === '10080', $prod);
$check('code and key prefix fit their columns', strlen($prod['code']) <= 16 && strlen($prod['key_prefix']) <= 8);
$plans = array_column(db()::all('SELECT * FROM plans WHERE product_id = ? ORDER BY sort', [$pid]), null, 'code');
$codes = [];
foreach (['mobile', 'cloud', 'both'] as $package) {
    foreach ([15, 25, 50, 100, 150] as $workers) {
        $codes["$package-$workers"] = $workers;
    }
}
$check('three packages with five steps of workers', array_map(fn ($p) => json_decode($p['entitlements'], true)['max_workers'], $plans) === $codes, array_keys($plans));
$check('trial only on both-25', array_filter(array_map(fn ($p) => (int) $p['trial_days'], $plans)) === ['both-25' => 7]);
db()::q("UPDATE plans SET name = 'Edited' WHERE product_id = ? AND code = 'both-25'", [$pid]);
$migration = require $root . '/database/migrations/2026_12_24_020_karkhana_product_and_plans.php';
$migration();
$migration();
$check('migration is safe to run again and keeps edits', db()::val("SELECT name FROM plans WHERE product_id = ? AND code = 'both-25'", [$pid]) === 'Edited'
    && (int) db()::val('SELECT COUNT(*) FROM plans WHERE product_id = ?', [$pid]) === 15);

// ---------------------------------------------------------------- trial and purchase
$trial = $buy('71', 'both-25', '7001', ['trial' => true, 'start_now' => true]);
$check('trial of 7 days starts with the order', ($trial['status'] ?? '') === 'issued' && abs($trial['license']['expires_at'] - time() - 7 * 86400) < 60, $trial);
$check('a second trial is refused', ($buy('71', 'both-25', '7002', ['trial' => true])['status'] ?? '') === 'refused');
$paid = $buy('71', 'mobile-25', '7003', ['convert_trial' => $trial['license']['license_id'] ?? '', 'months' => 6]);
$L = $paid['license']['license_id'] ?? '';
$check('trial to a paid package', ($paid['status'] ?? '') === 'issued' && ($paid['license']['plan']['code'] ?? '') === 'mobile-25', $paid);

// ---------------------------------------------------------------- another package in the middle of a term
$period = static fn () => db()::val('SELECT period_end FROM subscriptions WHERE license_id = ?', [$lic($L)['id']]);
$end = $period();
$r = $change('71', $L, 'both-50', '7010');
$check('the plan changes at once', ($r['status'] ?? '') === 'renewed' && ($r['license']['plan']['code'] ?? '') === 'both-50' && ($r['license']['plan']['entitlements']['max_workers'] ?? 0) === 50, $r);
$check('the end date stays', $end !== null && $period() === $end, [$end, $period()]);
$check('no second license', (int) db()::val("SELECT COUNT(*) FROM licenses WHERE product_id = ? AND type = 'subscription'", [$pid]) === 1);
$change('71', $L, 'both-150', '7011');
$change('71', $L, 'both-50', '7010');   // the first order sent again
$check('an order sent twice changes the plan once', db()::val('SELECT p.code FROM licenses l JOIN plans p ON p.id = l.plan_id WHERE l.public_id = ?', [$L]) === 'both-150');
$check('another customer cannot change it', ($change('72', $L, 'both-15', '7012')['code'] ?? '') === 'NOT_FOUND');
$check('an unknown plan is refused', ($change('71', $L, 'both-7', '7013')['code'] ?? '') === 'VALIDATION');
$check('a trial cannot change its plan this way', ($change('73', $buy('73', 'both-25', '7014', ['trial' => true, 'start_now' => true])['license']['license_id'] ?? '', 'both-50', '7015')['code'] ?? '') === 'VALIDATION');

$log = (string) @file_get_contents("$tmp/server.log");
$check('no PHP warnings or errors in the server log', !preg_match('/PHP (Warning|Fatal|Parse|Deprecated|Notice)/', $log), substr($log, 0, 800));

echo $fails === 0 ? "All checks passed.\n" : "$fails check(s) FAILED.\n";
exit($fails === 0 ? 0 : 1);
