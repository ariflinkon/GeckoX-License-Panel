<?php
/**
 * Schema migrations for existing installations.
 *
 * schema.sql still creates a fresh database. Changes after that live in
 * database/migrations/NNN_name.sql (or .php returning a callable), are
 * applied in order, once, and recorded in schema_migrations. Run them with
 * `php bin/migrate.php` or, without SSH, from Admin → Database updates.
 *
 * Every migration is additive (new tables, nullable or defaulted columns)
 * and written to be safe to re-run if a host times out half way: MySQL DDL
 * cannot be rolled back, so "already exists" errors are treated as done.
 */
declare(strict_types=1);

namespace GeckoX;

final class Migrator
{
    public static function dir(): string
    {
        return GECKOX_APP_ROOT . '/database/migrations';
    }

    /** @return list<string> migration versions (file names without extension), in order */
    public static function all(): array
    {
        $files = array_merge(glob(self::dir() . '/*.sql') ?: [], glob(self::dir() . '/*.php') ?: []);
        $versions = array_map(static fn ($f) => pathinfo($f, PATHINFO_FILENAME), $files);
        sort($versions, SORT_STRING);

        return array_values(array_unique($versions));
    }

    /** @return list<string> */
    public static function applied(): array
    {
        self::ensureTable();

        return array_map('strval', array_column(Db::all('SELECT version FROM schema_migrations ORDER BY version'), 'version'));
    }

    /** @return list<string> */
    public static function pending(): array
    {
        return array_values(array_diff(self::all(), self::applied()));
    }

    /**
     * Apply every pending migration. Returns the versions applied.
     *
     * @return list<string>
     */
    public static function run(?callable $progress = null): array
    {
        $done = [];
        foreach (self::pending() as $version) {
            $progress && $progress($version);
            $php = self::dir() . '/' . $version . '.php';
            $sql = self::dir() . '/' . $version . '.sql';

            if (is_file($php)) {
                $fn = require $php;
                $fn();
            } else {
                self::runSql((string) file_get_contents($sql));
            }

            Db::insert('schema_migrations', ['version' => $version, 'applied_at' => Util::now()]);
            $done[] = $version;
        }

        return $done;
    }

    private static function ensureTable(): void
    {
        Db::pdo()->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version VARCHAR(64) PRIMARY KEY, applied_at BIGINT NOT NULL)');
    }

    private static function runSql(string $sql): void
    {
        $sqlite = Db::isSqlite();
        $sql = (string) preg_replace('/--[^\n]*/', '', $sql);
        $sql = $sqlite ? str_replace('AUTO_INCREMENT', 'AUTOINCREMENT', $sql) : str_replace('INTEGER PRIMARY KEY AUTO_INCREMENT', 'INT PRIMARY KEY AUTO_INCREMENT', $sql);

        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
            if (!$sqlite && str_starts_with($stmt, 'CREATE TABLE')) {
                $stmt .= ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
            }
            try {
                Db::pdo()->exec($stmt);
            } catch (\PDOException $e) {
                // Re-run after a partial apply: column/index/table already there.
                if (!preg_match('/Duplicate column|duplicate column|already exists|Duplicate key name/i', $e->getMessage())) {
                    throw $e;
                }
            }
        }
    }
}
