<?php
/**
 * GeckoX Technology License Platform - core services.
 * Plain PHP 8.2+, no third-party packages. Runs on shared hosting (Hostinger) with MySQL/MariaDB.
 */
declare(strict_types=1);

namespace GeckoX;

final class Config
{
    private static array $c = [];

    public static function load(string $file): void
    {
        if (!is_file($file)) {
            throw new \RuntimeException('Configuration file missing: ' . $file);
        }
        self::$c = require $file;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return self::$c[$key] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        self::$c[$key] = $value;
    }
}

final class ApiError extends \Exception
{
    public function __construct(public readonly string $codeName, string $message, public readonly int $http = 400, public readonly array $extra = [])
    {
        parent::__construct($message);
    }
}

final class Db
{
    private static ?\PDO $pdo = null;

    public static function pdo(): \PDO
    {
        if (self::$pdo === null) {
            $dsn = (string) Config::get('db_dsn');
            self::$pdo = new \PDO($dsn, (string) Config::get('db_user', ''), (string) Config::get('db_pass', ''), [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            if (self::isSqlite()) {
                self::$pdo->exec('PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 10000; PRAGMA journal_mode = WAL;');
            } else {
                self::$pdo->exec("SET time_zone = '+00:00'");
            }
        }
        return self::$pdo;
    }

    public static function isSqlite(): bool
    {
        return str_starts_with((string) Config::get('db_dsn'), 'sqlite:');
    }

    public static function q(string $sql, array $p = []): \PDOStatement
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($p);
        return $st;
    }

    public static function one(string $sql, array $p = []): ?array
    {
        $r = self::q($sql, $p)->fetch();
        return $r === false ? null : $r;
    }

    public static function all(string $sql, array $p = []): array
    {
        return self::q($sql, $p)->fetchAll();
    }

    public static function val(string $sql, array $p = []): mixed
    {
        $r = self::q($sql, $p)->fetchColumn();
        return $r === false ? null : $r;
    }

    public static function insert(string $table, array $row): int
    {
        $cols = array_keys($row);
        $sql = 'INSERT INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
        self::q($sql, array_values($row));
        return (int) self::pdo()->lastInsertId();
    }

    public static function update(string $table, array $set, string $where, array $p = []): int
    {
        $parts = [];
        foreach (array_keys($set) as $c) {
            $parts[] = $c . ' = ?';
        }
        return self::q('UPDATE ' . $table . ' SET ' . implode(', ', $parts) . ' WHERE ' . $where, array_merge(array_values($set), $p))->rowCount();
    }

    private static int $depth = 0;

    /**
     * Write transaction. SQLite takes the write lock up front (BEGIN IMMEDIATE); MySQL uses row locks via lockRow().
     * Re-entrant: a tx() inside another tx() joins the outer one (an exception still rolls back everything).
     */
    public static function tx(callable $fn): mixed
    {
        $pdo = self::pdo();
        if (self::$depth > 0) {
            self::$depth++;
            try {
                return $fn();
            } finally {
                self::$depth--;
            }
        }
        if (self::isSqlite()) {
            $pdo->exec('BEGIN IMMEDIATE');
        } else {
            $pdo->beginTransaction();
        }
        self::$depth = 1;
        try {
            $r = $fn();
            self::$depth = 0;
            if (self::isSqlite()) {
                $pdo->exec('COMMIT');
            } else {
                $pdo->commit();
            }
            return $r;
        } catch (\Throwable $e) {
            self::$depth = 0;
            if (self::isSqlite()) {
                $pdo->exec('ROLLBACK');
            } else {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Lock a row for the rest of the transaction (prevents two activations taking the last device slot). */
    public static function lockRow(string $table, int $id): ?array
    {
        $sql = 'SELECT * FROM ' . $table . ' WHERE id = ?' . (self::isSqlite() ? '' : ' FOR UPDATE');
        return self::one($sql, [$id]);
    }

    public static function installSchema(string $file): void
    {
        if (!is_file($file)) {
            throw new \RuntimeException('Schema file not found: ' . $file);
        }
        self::execScript((string) file_get_contents($file));
    }

    /** Run MySQL-flavoured DDL (schema file or migration) on MySQL or SQLite. */
    public static function execScript(string $sql): void
    {
        if (self::isSqlite()) {
            $sql = str_replace('AUTO_INCREMENT', 'AUTOINCREMENT', $sql);
        } else {
            $sql = str_replace('INTEGER PRIMARY KEY AUTO_INCREMENT', 'INT PRIMARY KEY AUTO_INCREMENT', $sql);
        }
        $sql = preg_replace('/--[^\n]*/', '', $sql);           // strip comments (they may contain ';')
        foreach (array_filter(array_map('trim', explode(';', (string) $sql))) as $stmt) {
            if (!self::isSqlite() && str_starts_with($stmt, 'CREATE TABLE')) {
                $stmt .= ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
            }
            try {
                self::pdo()->exec($stmt);
            } catch (\PDOException $e) {
                // re-running the installer: indexes already exist (MySQL has no CREATE INDEX IF NOT EXISTS)
                if (!str_starts_with($stmt, 'CREATE INDEX') || !preg_match('/exist|Duplicate/i', $e->getMessage())) {
                    throw $e;
                }
            }
        }
    }
}

final class Util
{
    public static function now(): int
    {
        return time();
    }

    public static function requestId(): string
    {
        static $id = null;
        return $id ??= bin2hex(random_bytes(8));
    }

    public static function ip(): string
    {
        return substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'), 0, 64);
    }

    public static function setting(string $name, string $default = ''): string
    {
        static $cache = null;
        if ($cache === null) {
            $cache = [];
            foreach (Db::all('SELECT name, value FROM settings') as $r) {
                $cache[$r['name']] = $r['value'];
            }
        }
        return $cache[$name] ?? $default;
    }

    public static function saveSetting(string $name, string $value): void
    {
        if (Db::one('SELECT name FROM settings WHERE name = ?', [$name])) {
            Db::update('settings', ['value' => $value, 'updated_at' => self::now()], 'name = ?', [$name]);
        } else {
            Db::insert('settings', ['name' => $name, 'value' => $value, 'updated_at' => self::now()]);
        }
    }

    public static function normMobile(?string $m): ?string
    {
        if ($m === null || trim($m) === '') {
            return null;
        }
        $d = preg_replace('/\D+/', '', $m);
        if (str_starts_with($d, '880')) {
            $d = substr($d, 2);                      // 8801XXXXXXXXX -> 01XXXXXXXXX
        }
        return $d;
    }

    public static function normEmail(?string $e): ?string
    {
        $e = $e === null ? '' : strtolower(trim($e));
        return $e === '' ? null : $e;
    }

    /** Display a UTC unix time in Asia/Dhaka as DD-MM-YYYY HH:MM. */
    public static function dt(int|string|null $ts, bool $time = true): string
    {
        $ts = (int) $ts;
        if ($ts <= 0) {
            return '-';
        }
        $d = new \DateTimeImmutable('@' . $ts);
        $d = $d->setTimezone(new \DateTimeZone((string) Config::get('display_timezone', 'Asia/Dhaka')));
        return $d->format($time ? 'd-m-Y H:i' : 'd-m-Y');
    }

    public static function event(string $actorType, ?string $actorId, ?int $licenseId, ?int $customerId, string $action, array $detail = []): void
    {
        Db::insert('events', [
            'at' => self::now(), 'actor_type' => $actorType, 'actor_id' => $actorId, 'license_id' => $licenseId, 'customer_id' => $customerId,
            'action' => $action, 'detail' => $detail ? json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            'ip' => self::ip(), 'request_id' => self::requestId(),
        ]);
        Store::onEvent($action, $licenseId, $customerId);                  // geckox.net webhook, store customers only
    }

    public static function security(string $severity, string $kind, array $detail = [], ?int $adminId = null): void
    {
        Db::insert('security_log', [
            'at' => self::now(), 'severity' => $severity, 'kind' => $kind,
            'detail' => $detail ? json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            'ip' => self::ip(), 'admin_id' => $adminId,
        ]);
    }

    public static function customerUpdatePurchase(int $customerId, string $ref): void
    {
        Db::update('customers', ['purchase_ref' => mb_substr($ref, 0, 120), 'updated_at' => self::now()], 'id = ?', [$customerId]);
    }

    /** Fixed-window rate limit. Returns false when the limit is exceeded. */
    public static function rateLimit(string $bucket, int $max, int $windowSeconds): bool
    {
        $now = self::now();
        $start = $now - ($now % $windowSeconds);
        $row = Db::one('SELECT window_start, hits FROM rate_limits WHERE bucket = ?', [$bucket]);
        if (!$row) {
            try {
                Db::insert('rate_limits', ['bucket' => $bucket, 'window_start' => $start, 'hits' => 1]);
            } catch (\PDOException) {
                Db::q('UPDATE rate_limits SET hits = hits + 1 WHERE bucket = ?', [$bucket]);
            }
            return true;
        }
        if ((int) $row['window_start'] !== $start) {
            Db::update('rate_limits', ['window_start' => $start, 'hits' => 1], 'bucket = ?', [$bucket]);
            return true;
        }
        Db::q('UPDATE rate_limits SET hits = hits + 1 WHERE bucket = ?', [$bucket]);
        return ((int) $row['hits'] + 1) <= $max;
    }
}

final class Crypto
{
    private const B32 = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';           // Crockford base32 (no I, L, O, U)
    private const P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public static function b64u(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function b64uDecode(string $s): string|false
    {
        if (!preg_match('/^[A-Za-z0-9_-]*$/', $s)) {
            return false;
        }
        $pad = strlen($s) % 4;
        if ($pad === 1) {
            return false;
        }
        return base64_decode(strtr($s, '-_', '+/') . ($pad ? str_repeat('=', 4 - $pad) : ''), true);
    }

    public static function base32(string $bin): string
    {
        $bits = '';
        foreach (str_split($bin) as $ch) {
            $bits .= str_pad(decbin(ord($ch)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::B32[bindec(str_pad($chunk, 5, '0'))];
        }
        return $out;
    }

    // ------------------------------------------------------------------ license keys
    /** GXT-<PREFIX>-XXXX-XXXX-XXXX-XXXX-XXXX-XXXX-XXXX : 26 random base32 chars (130 bits) + 2 check chars. */
    public static function newLicenseKey(string $prefix): string
    {
        $body = substr(self::base32(random_bytes(17)), 0, 26);
        $all = $body . self::checkChars($body);
        return 'GXT-' . strtoupper($prefix) . '-' . implode('-', str_split($all, 4));
    }

    private static function checkChars(string $body): string
    {
        $h = hash('sha256', 'GXT-CHECK|' . $body, true);
        return self::B32[ord($h[0]) % 32] . self::B32[ord($h[1]) % 32];
    }

    /** Returns the 26-char body if the key is well-formed and its check characters match, else null. */
    public static function normaliseKey(string $key, string $prefix): ?string
    {
        $k = strtoupper(preg_replace('/[\s\-]+/', '', $key) ?? '');
        $k = strtr($k, ['O' => '0', 'I' => '1', 'L' => '1']);
        $p = 'GXT' . strtr(strtoupper($prefix), ['O' => '0', 'I' => '1', 'L' => '1']);
        if (str_starts_with($k, $p)) {
            $k = substr($k, strlen($p));
        }
        if (strlen($k) !== 28 || strspn($k, self::B32) !== 28) {
            return null;
        }
        $body = substr($k, 0, 26);
        return hash_equals(self::checkChars($body), substr($k, 26)) ? $body : null;
    }

    public static function keyHash(string $normalisedBody): string
    {
        return hash_hmac('sha256', $normalisedBody, self::pepper());
    }

    public static function secretHash(string $value): string
    {
        return hash_hmac('sha256', 'secret|' . $value, self::pepper());
    }

    private static function pepper(): string
    {
        $p = (string) Config::get('pepper', '');
        if (strlen($p) < 32) {
            throw new \RuntimeException('Server pepper is not configured.');
        }
        return $p;
    }

    /** AES-256-GCM with a key derived from the pepper. Used for the shop secret and for keys kept for shop retries. */
    public static function seal(string $plain, string $purpose): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', hash_hmac('sha256', 'seal|' . $purpose, self::pepper(), true), OPENSSL_RAW_DATA, $iv, $tag, $purpose);
        return self::b64u($iv . $tag . $ct);
    }

    public static function open(?string $sealed, string $purpose): ?string
    {
        $raw = $sealed ? self::b64uDecode($sealed) : false;
        if ($raw === false || strlen($raw) < 29) {
            return null;
        }
        $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', hash_hmac('sha256', 'seal|' . $purpose, self::pepper(), true), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), $purpose);
        return $pt === false ? null : $pt;
    }

    public static function randomCode(int $chars = 10): string
    {
        return substr(self::base32(random_bytes(10)), 0, $chars);
    }

    // ------------------------------------------------------------------ ECDSA P-256
    public static function rawToDer(string $raw): string
    {
        $enc = static function (string $i): string {
            $i = ltrim($i, "\x00");
            if ($i === '' || (ord($i[0]) & 0x80)) {
                $i = "\x00" . $i;
            }
            return "\x02" . chr(strlen($i)) . $i;
        };
        $seq = $enc(substr($raw, 0, 32)) . $enc(substr($raw, 32, 32));
        return "\x30" . chr(strlen($seq)) . $seq;
    }

    public static function derToRaw(string $der): string
    {
        $pos = 2;
        $out = '';
        for ($n = 0; $n < 2; $n++) {
            if ($der[$pos] !== "\x02") {
                throw new \RuntimeException('Bad DER signature');
            }
            $len = ord($der[$pos + 1]);
            $int = substr($der, $pos + 2, $len);
            $out .= str_pad(ltrim($int, "\x00"), 32, "\x00", STR_PAD_LEFT);
            $pos += 2 + $len;
        }
        return $out;
    }

    public static function publicPemFromRaw(string $xy): string
    {
        $der = hex2bin(self::P256_SPKI_PREFIX) . "\x04" . $xy;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    /** Verify a device's raw (r||s) ECDSA P-256 / SHA-256 signature. */
    public static function verifyDevice(string $publicXy, string $message, string $sigRaw): bool
    {
        if (strlen($publicXy) !== 64 || strlen($sigRaw) !== 64) {
            return false;
        }
        $key = openssl_pkey_get_public(self::publicPemFromRaw($publicXy));
        if ($key === false) {
            return false;
        }
        return openssl_verify($message, self::rawToDer($sigRaw), $key, OPENSSL_ALGO_SHA256) === 1;
    }

    public static function deviceIdFromKey(string $publicXy): string
    {
        return substr(self::base32(hash('sha256', $publicXy, true)), 0, 26);
    }

    public static function deviceMessage(string $action, string $nonce, string $deviceId): string
    {
        return 'PSEM-DEVICE-V1|' . $action . '|' . $nonce . '|' . $deviceId;
    }

    // ------------------------------------------------------------------ server signing key (ES256 JWS)
    public static function keyDir(): string
    {
        return rtrim((string) Config::get('key_dir'), '/');
    }

    public static function signingKid(): string
    {
        // `bin/keys.php promote <kid>` stores the active kid in settings; until
        // then the config.php value applies, exactly as before.
        try {
            $active = Util::setting('signing_kid_active', '');
        } catch (\Throwable) {
            $active = '';                                   // before installation: no settings table yet
        }
        return $active !== '' ? $active : (string) Config::get('signing_kid');
    }

    public static function generateSigningKey(string $kid): array
    {
        $opts = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'private_key_bits' => 2048];   // bits ignored for EC; some builds validate it
        $k = openssl_pkey_new($opts);
        if ($k === false) {                                  // host without a usable openssl.cnf (e.g. XAMPP on Windows)
            while (openssl_error_string() !== false) {
            }
            $opts['config'] = dirname(__DIR__) . '/config/openssl-min.cnf';
            $k = openssl_pkey_new($opts);
        }
        if ($k === false) {
            throw new \RuntimeException('Could not generate EC key: ' . openssl_error_string());
        }
        openssl_pkey_export($k, $pem, null, isset($opts['config']) ? ['config' => $opts['config']] : []);
        $file = self::keyDir() . '/signing-' . $kid . '.pem';
        if (is_file($file)) {
            throw new \RuntimeException('Signing key already exists: ' . $file);
        }
        file_put_contents($file, $pem);
        @chmod($file, 0600);
        return self::publicKeyInfo($kid);
    }

    public static function publicKeyInfo(string $kid): array
    {
        $priv = openssl_pkey_get_private((string) file_get_contents(self::keyDir() . '/signing-' . $kid . '.pem'));
        $d = openssl_pkey_get_details($priv);
        $xy = str_pad($d['ec']['x'], 32, "\x00", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\x00", STR_PAD_LEFT);
        return ['kid' => $kid, 'x' => bin2hex(substr($xy, 0, 32)), 'y' => bin2hex(substr($xy, 32)), 'xy_b64u' => self::b64u($xy), 'pem' => $d['key']];
    }

    public static function signJws(array $claims): string
    {
        $kid = self::signingKid();
        $priv = openssl_pkey_get_private((string) file_get_contents(self::keyDir() . '/signing-' . $kid . '.pem'));
        if ($priv === false) {
            throw new \RuntimeException('Signing key not readable');
        }
        $h = self::b64u(json_encode(['alg' => 'ES256', 'typ' => 'PSEM-LT', 'kid' => $kid], JSON_UNESCAPED_SLASHES));
        $p = self::b64u(json_encode($claims, JSON_UNESCAPED_SLASHES));     // non-ASCII as \uXXXX: simple to decode in VBA
        if (!openssl_sign($h . '.' . $p, $der, $priv, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Signing failed');
        }
        return $h . '.' . $p . '.' . self::b64u(self::derToRaw($der));
    }

    /** Server-side verification of our own token (used by tests and the admin token inspector). */
    public static function verifyJws(string $jws): ?array
    {
        $parts = explode('.', $jws);
        if (count($parts) !== 3) {
            return null;
        }
        $hdr = json_decode((string) self::b64uDecode($parts[0]), true);
        if (!is_array($hdr) || ($hdr['alg'] ?? '') !== 'ES256') {
            return null;
        }
        $info = self::publicKeyInfo((string) $hdr['kid']);
        $sig = self::b64uDecode($parts[2]);
        $pub = openssl_pkey_get_public($info['pem']);
        if ($sig === false || strlen($sig) !== 64 || openssl_verify($parts[0] . '.' . $parts[1], self::rawToDer($sig), $pub, OPENSSL_ALGO_SHA256) !== 1) {
            return null;
        }
        return json_decode((string) self::b64uDecode($parts[1]), true);
    }
}

/**
 * Database upgrades for servers installed with an older version. Runs automatically (cheap check of the
 * schema_version setting) before the API, admin dashboard and cron do any work. Every step is idempotent.
 */
final class Migrate
{
    public const VERSION = 3;

    public static function ensure(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        $v = (int) (Db::val("SELECT value FROM settings WHERE name = 'schema_version'") ?: 1);
        if ($v >= self::VERSION) {
            return;
        }
        if ($v < 2) {          // 1.1: fixed-period (term) licenses and bulk trial batches
            self::addColumn('licenses', 'term_months', 'INT NOT NULL DEFAULT 0');
            self::addColumn('licenses', 'expires_at', 'BIGINT NOT NULL DEFAULT 0');
            self::addColumn('licenses', 'batch', 'VARCHAR(60) NULL');
        }
        if ($v < 3) {          // 1.2: shop order lines (shop_orders, used by the geckox.net store)
            Db::execScript(self::SHOP_ORDERS);
        }
        Util::saveSetting('schema_version', (string) self::VERSION);
        Util::security('info', 'platform.migrated', ['from' => $v, 'to' => self::VERSION]);
    }

    public const SHOP_ORDERS = "CREATE TABLE IF NOT EXISTS shop_orders (
  id INTEGER PRIMARY KEY AUTO_INCREMENT,
  source VARCHAR(20) NOT NULL,
  order_ref VARCHAR(40) NOT NULL,
  order_number VARCHAR(40) NULL,
  line_ref VARCHAR(60) NOT NULL,
  item_name VARCHAR(190) NULL,
  action VARCHAR(20) NOT NULL,
  status VARCHAR(12) NOT NULL,
  license_id INT NULL,
  customer_id INT NULL,
  key_enc TEXT NULL,
  message VARCHAR(255) NULL,
  created_at BIGINT NOT NULL,
  updated_at BIGINT NOT NULL,
  UNIQUE (source, order_ref, line_ref)
);
CREATE INDEX idx_shop_orders_license ON shop_orders (license_id)";

    private static function columns(string $table): array
    {
        if (Db::isSqlite()) {
            return array_column(Db::all("PRAGMA table_info($table)"), 'name');
        }
        return array_column(Db::all("SHOW COLUMNS FROM $table"), 'Field');
    }

    private static function addColumn(string $table, string $col, string $def): void
    {
        if (!in_array($col, self::columns($table), true)) {
            Db::q("ALTER TABLE $table ADD COLUMN $col $def");
        }
    }
}
