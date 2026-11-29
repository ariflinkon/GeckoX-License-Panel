<?php
/**
 * Restore the license database from an encrypted daily backup (storage/backups/backup-YYYYMMDD.json.enc).
 *
 *   php bin/restore.php --file=storage/backups/backup-20261103.json.enc            check the file only (nothing changes)
 *   php bin/restore.php --file=storage/backups/backup-20261103.json.enc --yes      restore it
 *
 * Needs the same config/config.php (pepper) that made the backup. Before restoring, the current database is
 * saved as storage/backups/pre-restore-<time>.json.enc so the restore itself can be undone.
 * Hostinger: run it from hPanel → Advanced → SSH Access, or as a one-off Cron Job with the same command.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/app/bootstrap.php';

use GeckoX\Backup;

$opt = getopt('', ['file:', 'yes']);
$file = (string) ($opt['file'] ?? '');
if ($file === '') {
    fwrite(STDERR, "Usage: php bin/restore.php --file=<backup file> [--yes]\n");
    exit(2);
}
if (!is_file($file) && is_file(GECKOX_APP_ROOT . '/' . $file)) {
    $file = GECKOX_APP_ROOT . '/' . $file;
}
try {
    $dump = Backup::read($file);
    echo 'Backup made: ' . gmdate('Y-m-d H:i', (int) $dump['created_at']) . " UTC\n";
    foreach (Backup::TABLES as $t) {
        printf("  %-15s %6d rows\n", $t, count($dump['tables'][$t] ?? []));
    }
    if (!isset($opt['yes'])) {
        echo "File is valid. Nothing was changed. Add --yes to restore it.\n";
        exit(0);
    }
    $safety = GECKOX_APP_ROOT . '/storage/backups/pre-restore-' . gmdate('Ymd-His') . '.json.enc';
    Backup::write($safety);
    echo "Current database saved first: $safety\n";
    Backup::restore($dump);
    GeckoX\Util::security('warning', 'backup.restored', ['file' => basename($file)]);
    echo "Restore complete.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Restore failed: ' . $e->getMessage() . "\nThe database was not changed.\n");
    exit(1);
}
