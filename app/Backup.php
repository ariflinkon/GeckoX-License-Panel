<?php
/**
 * Encrypted database backups (written daily by bin/cron.php, restored with bin/restore.php).
 * File format "GXB1": magic(4) | IV(16) | HMAC-SHA256(IV||ciphertext)(32) | AES-256-CBC(gzip(JSON)).
 * The key is derived from the server pepper in config/config.php, so a backup can only be read with that file.
 */
declare(strict_types=1);

namespace GeckoX;

final class Backup
{
    /** Tables saved in a backup, in restore order (parents before children). */
    public const TABLES = ['settings', 'admins', 'products', 'plans', 'customers', 'licenses', 'subscriptions', 'devices', 'reset_requests', 'shop_orders',
        'api_clients', 'webhook_outbox', 'events', 'security_log'];

    private static function key(): string
    {
        $pepper = (string) Config::get('pepper');
        if ($pepper === '') {
            throw new \RuntimeException('config.php has no pepper - backups cannot be encrypted or read.');
        }
        return hash('sha256', 'backup|' . $pepper, true);
    }

    public static function write(string $file): void
    {
        $dump = ['created_at' => Util::now(), 'format' => 1, 'tables' => []];
        foreach (self::TABLES as $t) {
            try {
                $dump['tables'][$t] = Db::all("SELECT * FROM $t");
            } catch (\PDOException) {
                // table not created yet on this installation (database update pending)
            }
        }
        $key = self::key();
        $iv = random_bytes(16);
        $enc = openssl_encrypt((string) gzencode((string) json_encode($dump, JSON_UNESCAPED_UNICODE)), 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        if ($enc === false || file_put_contents($file, 'GXB1' . $iv . hash_hmac('sha256', $iv . $enc, $key, true) . $enc) === false) {
            throw new \RuntimeException('Backup could not be written: ' . $file);
        }
        @chmod($file, 0600);
    }

    /** Decrypts and checks a backup file. Throws when the file is damaged or was made with a different pepper. */
    public static function read(string $file): array
    {
        $raw = @file_get_contents($file);
        if ($raw === false || strlen($raw) < 4 + 16 + 32 + 16 || substr($raw, 0, 4) !== 'GXB1') {
            throw new \RuntimeException('Not a GeckoX backup file: ' . $file);
        }
        $iv = substr($raw, 4, 16);
        $mac = substr($raw, 20, 32);
        $enc = substr($raw, 52);
        $key = self::key();
        if (!hash_equals(hash_hmac('sha256', $iv . $enc, $key, true), $mac)) {
            throw new \RuntimeException('Backup check failed: the file is damaged, or config.php (pepper) is not the one the backup was made with.');
        }
        $zip = openssl_decrypt($enc, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        $json = $zip === false ? false : @gzdecode($zip);
        $dump = $json === false ? null : json_decode($json, true);
        if (!is_array($dump) || !isset($dump['tables']) || !is_array($dump['tables'])) {
            throw new \RuntimeException('Backup content could not be read.');
        }
        return $dump;
    }

    /**
     * Replaces the backed-up tables with the backup content in one transaction (all or nothing).
     * Only tables that are in the backup are touched, so an older backup never empties a newer table.
     */
    public static function restore(array $dump): array
    {
        $counts = [];
        $tables = array_values(array_filter(self::TABLES, fn ($t) => array_key_exists($t, $dump['tables'])));
        Db::tx(function () use ($dump, $tables, &$counts) {
            foreach (array_reverse($tables) as $t) {
                Db::q("DELETE FROM $t");
            }
            foreach ($tables as $t) {
                $rows = $dump['tables'][$t] ?? [];
                foreach ($rows as $row) {
                    Db::insert($t, $row);
                }
                $counts[$t] = count($rows);
            }
            // one-time codes and nonces issued after the backup are no longer valid
            Db::q('DELETE FROM nonces');
        });
        return $counts;
    }
}
