<?php
/**
 * Dev-only check of the database migrations (not reachable from the web; the folder is web-denied).
 *
 *   php tests/migrations_check.php
 *   GX_DSN='mysql:host=127.0.0.1;dbname=empty_test;charset=utf8mb4' GX_DB_USER=t GX_DB_PASS=t php tests/migrations_check.php
 *
 * 1. New migrations may only add: DROP, RENAME, MODIFY and CHANGE are refused.
 * 2. The schema as it is live today gets sample rows in every table, the new migrations run twice, and every old row must
 *    still be there with the same values. A database given with GX_DSN must be empty. Exit code 0 = every check passed.
 */
declare(strict_types=1);

/** The newest migration that was live before GeckoX Site Log. Everything after it is checked. */
const LIVE = '2026_12_22_013_tender_product_and_plans';

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/gx-migrations-' . bin2hex(random_bytes(4));
mkdir("$tmp/keys", 0700, true);
register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($tmp)));
file_put_contents("$tmp/config.php", '<?php return ' . var_export([
    'db_dsn' => getenv('GX_DSN') ?: "sqlite:$tmp/db.sqlite", 'db_user' => (string) getenv('GX_DB_USER'), 'db_pass' => (string) getenv('GX_DB_PASS'),
    'app_url' => 'http://127.0.0.1', 'base_path' => '', 'pepper' => bin2hex(random_bytes(32)), 'key_dir' => "$tmp/keys", 'signing_kid' => 'k1',
    'require_https' => false, 'trust_proxy_https' => false, 'display_timezone' => 'Asia/Dhaka', 'mail_from' => '',
], true) . ';');
putenv("GECKOX_CONFIG=$tmp/config.php");
require $root . '/app/bootstrap.php';
ini_set('display_errors', '1');

use GeckoX\Db;
use GeckoX\Migrator;

$fails = 0;
$check = static function (string $name, bool $ok, mixed $more = null) use (&$fails): void {
    echo ($ok ? 'ok    ' : 'FAIL  ') . $name . "\n";
    if (!$ok) {
        $fails++;
        $more === null || print('      ' . (is_string($more) ? $more : json_encode($more, JSON_UNESCAPED_UNICODE)) . "\n");
    }
};

// ---- 1. the linter
/** Words that take something away, outside comments. */
$forbidden = static function (string $code, bool $php): array {
    if ($php) {
        $code = implode('', array_map(static fn ($t) => is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $t[1]) : $t, token_get_all($code)));
    } else {
        $code = (string) preg_replace(['/--[^\n]*/', '#/\*.*?\*/#s'], ' ', $code);
    }
    preg_match_all('/\b(DROP|RENAME|MODIFY|CHANGE|TRUNCATE)\b/i', $code, $m);

    return array_values(array_unique(array_map('strtoupper', $m[1])));
};
$check('the linter sees a forbidden word', $forbidden("<?php \$db->exec('ALTER TABLE x DROP COLUMN y');", true) === ['DROP'] && $forbidden('alter table x modify y int', false) === ['MODIFY']);
$check('the linter passes over comments', $forbidden("<?php // never DROP\n/* or RENAME */ \$a = 1;", true) === [] && $forbidden("-- no CHANGE\nCREATE TABLE a (b INT)", false) === []);
$new = array_values(array_filter(Migrator::all(), static fn ($v) => strcmp($v, LIVE) > 0));
$check('there are new migrations to check', $new !== []);
foreach ($new as $version) {
    $php = is_file(Migrator::dir() . "/$version.php");
    $found = $forbidden((string) file_get_contents(Migrator::dir() . "/$version." . ($php ? 'php' : 'sql')), $php);
    $check("$version only adds", $found === [], $found);
}

// ---- 2. the upgrade
$sqlite = Db::isSqlite();
$pdo = Db::pdo();
$tables = static fn (): array => array_values(array_diff(array_map(static fn ($r) => (string) reset($r), Db::all($sqlite ? "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name" : 'SHOW TABLES')), ['schema_migrations']));
if ($tables() !== []) {
    fwrite(STDERR, "The database is not empty. Stopping.\n");
    exit(2);
}
/** @return list<array{name: string, type: string, auto: bool}> */
$columns = static fn (string $t): array => array_map(static fn ($c) => $sqlite
    ? ['name' => $c['name'], 'type' => strtolower($c['type']), 'auto' => (bool) $c['pk'] && str_contains(strtolower($c['type']), 'int')]
    : ['name' => $c['Field'], 'type' => strtolower($c['Type']), 'auto' => str_contains($c['Extra'], 'auto_increment')], Db::all($sqlite ? "PRAGMA table_info($t)" : "SHOW COLUMNS FROM `$t`"));

Db::installSchema($root . '/database/schema.sql');
Db::q($sqlite ? 'CREATE TABLE IF NOT EXISTS schema_migrations (version VARCHAR(64) PRIMARY KEY, applied_at BIGINT NOT NULL)'
    : 'CREATE TABLE IF NOT EXISTS schema_migrations (version VARCHAR(64) PRIMARY KEY, applied_at BIGINT NOT NULL)');
foreach ($new as $version) {                                        // hold the new ones back, as on the live server
    Db::insert('schema_migrations', ['version' => $version, 'applied_at' => 1]);
}
Migrator::run();

$pdo->exec($sqlite ? 'PRAGMA foreign_keys = OFF' : 'SET FOREIGN_KEY_CHECKS = 0');
$sqlite && $pdo->exec('PRAGMA ignore_check_constraints = ON');
$filled = 0;
foreach ($tables() as $t) {
    for ($n = 1; $n <= 3; $n++) {
        $row = [];
        foreach ($columns($t) as $c) {
            if ($c['auto']) {
                continue;
            }
            preg_match('/\((\d+)/', $c['type'], $len);
            $row[$c['name']] = match (true) {
                str_starts_with($c['type'], 'enum') => preg_match("/'([^']*)'/", $c['type'], $e) ? $e[1] : '',
                str_contains($c['type'], 'int') => str_contains($c['type'], 'tiny') ? $n % 2 : 900 + $n,
                (bool) preg_match('/dec|float|double|real|num/', $c['type']) => 10 + $n,
                default => mb_substr("$n-নমুনা-{$c['name']}", 0, (int) ($len[1] ?? 200)),
            };
        }
        Db::insert($t, $row);
        $filled++;
    }
}
$old = [];
foreach ($tables() as $t) {
    $names = array_column($columns($t), 'name');
    sort($names);
    $rows = Db::all("SELECT * FROM $t");
    $old[$t] = ['columns' => $names, 'rows' => array_map(static fn ($r) => hash('sha256', json_encode(array_map(static fn ($c) => $r[$c] === null ? null : (string) $r[$c], $names))), $rows)];
}
$check('every old table has sample rows (' . count($old) . " tables, $filled rows)", !in_array([], array_column($old, 'rows'), true));

/** Everything that was there before must be there now, with the same values. Returns the tables that differ, and how many rows came in. */
$compare = static function () use ($old, $columns): array {
    $changed = $added = [];
    foreach ($old as $t => $was) {
        $gone = array_diff($was['columns'], array_column($columns($t), 'name'));
        $now = $gone ? [] : array_map(static fn ($r) => hash('sha256', json_encode(array_map(static fn ($c) => $r[$c] === null ? null : (string) $r[$c], $was['columns']))), Db::all("SELECT * FROM $t"));
        $left = array_count_values($now);
        foreach ($was['rows'] as $sum) {
            if (--$left[$sum] < 0) {
                $changed[$t] = true;
            }
        }
        if (count($now) !== count($was['rows'])) {
            $added[$t] = count($now) - count($was['rows']);
        }
    }

    return [array_keys($changed), $added];
};
set_error_handler(static fn () => true, E_WARNING);                 // a missing checksum counts as changed
$again = static function () use ($new): void {
    foreach ($new as $version) {
        Db::q('DELETE FROM schema_migrations WHERE version = ?', [$version]);
    }
};
$expect = ['plans' => 123, 'products' => 21];                       // Site Log, Construction Estimate Pack, Landlord & Rent Manager, Jewellery Shop Manager, Travel, Pharmacy Counter, Salon & Parlour, Diagnostic & Clinic, Factory Production & Wages, Grocery & General Store POS, Farm, Vehicle Owner Manager, Dorji & Tailors, Mobile Shop Manager, Restaurant & Fast Food, School, Madrasa & Coaching, ChamberDesk, Garage & Parts Manager, SajGhor, KrishiGhor, and Rice Mill Manager
foreach (['first', 'second'] as $time) {
    $again();
    $ran = Migrator::run();
    [$changed, $added] = $compare();
    ksort($added);
    $check("$time run: the new migrations ran", $ran === $new, $ran);
    $check("$time run: no old row changed", $changed === [], $changed);
    $check("$time run: only the products and their plans came in", $added === $expect, $added);
}
$check('a third run has nothing to do', Migrator::run() === []);
$check('database: ' . ($sqlite ? 'SQLite ' . $pdo->query('SELECT sqlite_version()')->fetchColumn() : $pdo->query('SELECT VERSION()')->fetchColumn()), true);

echo $fails === 0 ? "All checks passed.\n" : "$fails check(s) FAILED.\n";
exit($fails === 0 ? 0 : 1);
