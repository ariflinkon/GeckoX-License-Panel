<?php
/**
 * Dev-only check of School, Madrasa & Coaching in the panel (not reachable from the web; the folder is web-denied).
 *
 *   php tests/academy_check.php
 *
 * A throw-away SQLite database: the product, its 36 plans, their limits and trials, and that running the migration again keeps what admin edited. Exit code 0 = every check passed.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/gx-academy-' . bin2hex(random_bytes(4));
mkdir("$tmp/keys", 0700, true);
register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($tmp)));
file_put_contents("$tmp/config.php", '<?php return ' . var_export([
    'db_dsn' => "sqlite:$tmp/db.sqlite", 'db_user' => '', 'db_pass' => '', 'app_url' => 'http://127.0.0.1', 'base_path' => '',
    'pepper' => bin2hex(random_bytes(32)), 'key_dir' => "$tmp/keys", 'signing_kid' => 'k1', 'require_https' => false,
    'trust_proxy_https' => false, 'display_timezone' => 'Asia/Dhaka', 'mail_from' => '',
], true) . ';');
putenv("GECKOX_CONFIG=$tmp/config.php");
require $root . '/app/bootstrap.php';

use GeckoX\Db;

Db::installSchema($root . '/database/schema.sql');
GeckoX\Migrator::run();
GeckoX\Migrate::ensure();
$failed = 0;
$check = static function (string $what, bool $ok) use (&$failed): void {
    echo ($ok ? 'ok    ' : 'FAIL  ') . $what . "\n";
    $failed += $ok ? 0 : 1;
};
$p = Db::one("SELECT * FROM products WHERE code = 'geckox-academy'");
$plans = Db::all('SELECT * FROM plans WHERE product_id = ? ORDER BY sort', [$p['id']]);
$by = array_column($plans, null, 'code');
$of = static fn (string $code): array => json_decode($by[$code]['entitlements'], true);
$check('the product is there with its own key letters', $p['key_prefix'] === 'GXAC' && $p['hosting'] === 'cloud');
$check('four kinds, three packages, three sizes', count($plans) === 36);
$check('a phone package does not run in a browser', $of('kg-mobile-s')['platforms'] === ['android', 'ios']);
$check('the largest school may have 2000 students', $of('school-both-l')['max_students'] === 2000);
$check('one trial for each kind', array_keys(array_filter($by, static fn (array $x): bool => (int) $x['trial_days'] === 14)) === ['kg-both-m', 'school-both-m', 'madrasa-both-m', 'coaching-both-m']);
Db::q('UPDATE plans SET name = ? WHERE id = ?', ['Edited', $by['kg-web-s']['id']]);
(require $root . '/database/migrations/2026_12_29_029_academy_product_and_plans.php')();
$check('running it again adds nothing and keeps edits', (int) Db::val('SELECT count(*) FROM plans WHERE product_id = ?', [$p['id']]) === 36 && Db::val('SELECT name FROM plans WHERE id = ?', [$by['kg-web-s']['id']]) === 'Edited');
$check('admin can edit the number of students', str_contains((string) file_get_contents($root . '/app/AdminV2.php'), "'geckox-academy' => ['max_students'"));
exit($failed ? 1 : 0);
