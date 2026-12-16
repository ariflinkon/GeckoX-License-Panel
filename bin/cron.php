<?php
/**
 * Scheduled maintenance. Hostinger hPanel → Advanced → Cron Jobs, every 5 minutes (webhook retries) or at least hourly:
 *   /usr/bin/php /home/<user>/domains/geckox.net/public_html/license/bin/cron.php
 *   (the panel lives in the license/ folder of geckox.net; license.geckox.net points there)
 * - sends queued geckox.net webhooks (retries with back-off)
 * - marks ended trials and fixed-period licenses as expired
 * - queues expiry reminders for geckox.net customers (license.expiring 14/7/3/1 days before, license.expired for subscriptions)
 * - deletes used/expired nonces and old rate-limit buckets (and expired Google Drive connect attempts)
 * - once a day: encrypted database backup (AES-256-CBC via OpenSSL) kept for 14 days in storage/backups
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/app/bootstrap.php';

use GeckoX\Db;
use GeckoX\Util;

GeckoX\Migrate::ensure();

$now = Util::now();
$expired = Db::all("SELECT id, customer_id FROM licenses WHERE type = 'trial' AND status = 'active' AND trial_expires_at > 0 AND trial_expires_at <= ?", [$now]);
foreach ($expired as $l) {
    Db::update('licenses', ['status' => 'expired', 'updated_at' => $now], 'id = ? AND status = ?', [(int) $l['id'], 'active']);
    Util::event('system', 'cron', (int) $l['id'], (int) $l['customer_id'], 'trial.expired', []);
}
$ended = Db::all("SELECT id, customer_id FROM licenses WHERE type = 'term' AND status = 'active' AND expires_at > 0 AND expires_at <= ?", [$now]);
foreach ($ended as $l) {
    Db::update('licenses', ['status' => 'expired', 'updated_at' => $now], 'id = ? AND status = ?', [(int) $l['id'], 'active']);
    Util::event('system', 'cron', (int) $l['id'], (int) $l['customer_id'], 'license.expired', []);
}
Db::q('DELETE FROM nonces WHERE expires_at < ? OR used = 1', [$now - 3600]);
Db::q('DELETE FROM rate_limits WHERE window_start < ?', [$now - 86400]);
Db::q('DELETE FROM api_log WHERE at < ?', [$now - 400 * 86400]);
GeckoX\Store::housekeeping();                                 // also forgets stored order keys after 30 days
GeckoX\GDriveBroker::housekeeping();
$reminders = GeckoX\Store::expiryReminders();
[$hooksSent, $hooksFailed] = GeckoX\Store::deliver(200);
echo 'Webhooks sent: ' . $hooksSent . ', failed attempts: ' . $hooksFailed . PHP_EOL;
echo 'Trials expired: ' . count($expired) . PHP_EOL . 'Period licenses ended: ' . count($ended) . PHP_EOL . 'Expiry reminders queued: ' . $reminders . PHP_EOL;

// ---- daily backup
$dir = GECKOX_APP_ROOT . '/storage/backups';
$stamp = gmdate('Ymd');
$file = "$dir/backup-$stamp.json.enc";
if (!is_file($file)) {
    GeckoX\Backup::write($file);
    foreach (glob("$dir/backup-*.json.enc") ?: [] as $old) {
        if (filemtime($old) < $now - 14 * 86400) {
            @unlink($old);
        }
    }
    echo "Backup written: $file" . PHP_EOL;
}
