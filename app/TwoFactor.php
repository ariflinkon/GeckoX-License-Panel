<?php
/**
 * Two-step sign-in for admins: time-based one-time codes (RFC 6238, the 6-digit codes of Google Authenticator,
 * Microsoft Authenticator, 1Password, Authy…) plus 10 single-use recovery codes.
 * The TOTP secret is stored encrypted (AES-256-GCM, key derived from the pepper); recovery codes are stored hashed.
 * A code is accepted once: the time step it belongs to is remembered, so a code seen over a shoulder cannot be replayed.
 */
declare(strict_types=1);

namespace GeckoX;

final class TwoFactor
{
    private const B32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';   // RFC 4648 (what authenticator apps expect)
    private const STEP = 30;
    private const DRIFT = 1;                                  // accept the previous and next 30-second code too

    public static function ready(): bool
    {
        return Store::ready();                                // same database update adds the admins.totp_* columns
    }

    public static function enabled(array $admin): bool
    {
        return (int) ($admin['totp_enabled_at'] ?? 0) > 0 && !empty($admin['totp_secret_enc']);
    }

    public static function newSecret(): string
    {
        $bytes = random_bytes(20);
        $bits = '';
        foreach (str_split($bytes) as $ch) {
            $bits .= str_pad(decbin(ord($ch)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::B32[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;                                          // 32 characters
    }

    private static function decode(string $b32): string
    {
        $b32 = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $b32) ?? '');
        $bits = '';
        foreach (str_split($b32) as $ch) {
            $bits .= str_pad(decbin((int) strpos(self::B32, $ch)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }

    public static function code(string $secret, int $step): string
    {
        $h = hash_hmac('sha1', pack('J', $step), self::decode($secret), true);
        $o = ord($h[19]) & 0x0f;
        $n = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);

        return str_pad((string) ($n % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /** Returns the matched time step, or null. $lastStep: refuse steps already used. */
    public static function verify(string $secret, string $input, int $lastStep = 0): ?int
    {
        $input = preg_replace('/\D/', '', $input) ?? '';
        if (strlen($input) !== 6) {
            return null;
        }
        $now = intdiv(Util::now(), self::STEP);
        for ($s = $now - self::DRIFT; $s <= $now + self::DRIFT; $s++) {
            if ($s > $lastStep && hash_equals(self::code($secret, $s), $input)) {
                return $s;
            }
        }

        return null;
    }

    public static function uri(string $secret, string $email): string
    {
        $issuer = 'GeckoX License';

        return 'otpauth://totp/' . rawurlencode($issuer . ':' . $email) . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
    }

    /** 10 recovery codes: returns [plain codes for the admin, JSON of hashes for the database]. */
    public static function recoveryCodes(): array
    {
        $plain = [];
        for ($i = 0; $i < 10; $i++) {
            $c = strtolower(Crypto::randomCode(10));
            $plain[] = substr($c, 0, 5) . '-' . substr($c, 5);
        }

        return [$plain, json_encode(array_map(fn ($c) => Crypto::secretHash('recovery|' . $c), $plain))];
    }

    /** Use a recovery code once. Returns true and removes it when it matches. */
    public static function useRecovery(array $admin, string $input): bool
    {
        $input = strtolower(trim($input));
        $hashes = json_decode((string) ($admin['recovery_codes'] ?? '[]'), true) ?: [];
        $h = Crypto::secretHash('recovery|' . $input);
        foreach ($hashes as $i => $stored) {
            if (hash_equals((string) $stored, $h)) {
                unset($hashes[$i]);
                Db::update('admins', ['recovery_codes' => json_encode(array_values($hashes))], 'id = ?', [(int) $admin['id']]);

                return true;
            }
        }

        return false;
    }

    /** Check a code (or recovery code) for a signed-in admin with two-step sign-in on. */
    public static function check(array $admin, string $input): bool
    {
        $secret = Crypto::open($admin['totp_secret_enc'] ?? null, 'totp');
        if ($secret === null) {
            return false;
        }
        $step = self::verify($secret, $input, (int) $admin['totp_last_step']);
        if ($step !== null) {
            Db::update('admins', ['totp_last_step' => $step], 'id = ?', [(int) $admin['id']]);

            return true;
        }

        return str_contains($input, '-') && self::useRecovery($admin, $input);
    }
}
