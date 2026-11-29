<?php
/**
 * Apply pending database migrations (additive changes after installation).
 *
 *   php bin/migrate.php            apply everything pending
 *   php bin/migrate.php status     list applied and pending migrations
 *
 * No SSH? Use Admin → Database Updates (Super Admin) instead.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/app/bootstrap.php';

use GeckoX\Migrator;
use GeckoX\Util;

try {
    if (($argv[1] ?? '') === 'status') {
        $applied = Migrator::applied();
        foreach (Migrator::all() as $v) {
            echo (in_array($v, $applied, true) ? '  applied  ' : '  PENDING  ') . $v . PHP_EOL;
        }
        exit(0);
    }
    $done = Migrator::run(static fn ($v) => print("Applying $v ...\n"));
    echo $done ? 'Applied ' . count($done) . ' migration(s).' . PHP_EOL : 'Nothing to apply; the database is up to date.' . PHP_EOL;
    if ($done) {
        Util::security('info', 'platform.migrated', ['versions' => $done, 'via' => 'cli']);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . PHP_EOL . 'Nothing after the failed step was applied. Fix the cause and run again.' . PHP_EOL);
    exit(1);
}
