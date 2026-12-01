<?php
/**
 * Admin authentication, sessions, CSRF and role-based access control.
 */
declare(strict_types=1);

namespace GeckoX;

final class Auth
{
    public const ROLES = [
        'super_admin' => 'Super Admin',
        'license_manager' => 'License Manager',
        'support_agent' => 'Support Agent',
        'read_only' => 'Read-only Admin',
    ];

    /** permission => roles allowed */
    private const PERMS = [
        'view' => ['super_admin', 'license_manager', 'support_agent', 'read_only'],
        'customers.edit' => ['super_admin', 'license_manager'],
        'licenses.create' => ['super_admin', 'license_manager'],
        'licenses.status' => ['super_admin', 'license_manager'],
        'licenses.key_replace' => ['super_admin', 'license_manager'],
        'licenses.notes' => ['super_admin', 'license_manager', 'support_agent'],
        'licenses.policy' => ['super_admin'],
        'trials.manage' => ['super_admin', 'license_manager'],
        'devices.reset' => ['super_admin', 'license_manager', 'support_agent'],
        'resets.handle' => ['super_admin', 'license_manager', 'support_agent'],
        'products.edit' => ['super_admin'],
        'users.manage' => ['super_admin'],
        'settings.edit' => ['super_admin'],
        'logs.security' => ['super_admin', 'license_manager'],
        'licenses.move' => ['super_admin', 'license_manager'],
        'export' => ['super_admin', 'license_manager'],
        'records.delete' => ['super_admin'],
    ];

    private const IDLE = 1800;          // 30 minutes
    private const ABSOLUTE = 43200;     // 12 hours

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $secure = (bool) Config::get('require_https', true);
        // __Host- cookies are only accepted over HTTPS, for this exact host and path "/" (no subdomain can set or read them)
        session_name($secure ? '__Host-gx_admin' : 'gx_admin');
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Strict']);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_start();
    }

    public static function user(): ?array
    {
        self::start();
        $id = (int) ($_SESSION['admin_id'] ?? 0);
        if ($id === 0) {
            return null;
        }
        $now = Util::now();
        if ($now - (int) ($_SESSION['last_seen'] ?? 0) > self::IDLE || $now - (int) ($_SESSION['login_at'] ?? 0) > self::ABSOLUTE) {
            self::logout();
            return null;
        }
        $u = Db::one('SELECT * FROM admins WHERE id = ? AND status = ?', [$id, 'active']);
        if (!$u || !hash_equals((string) ($_SESSION['pw'] ?? ''), substr((string) $u['password_hash'], -16))) {
            self::logout();                     // password changed or account disabled elsewhere
            return null;
        }
        $_SESSION['last_seen'] = $now;
        return $u;
    }

    public static function can(?array $u, string $perm): bool
    {
        return $u !== null && in_array($u['role'], self::PERMS[$perm] ?? [], true);
    }

    public static function require(string $perm): array
    {
        $u = self::user();
        if (!$u) {
            Http::redirect('/admin/login');
        }
        $path = (string) strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?');
        if (Util::setting('require_2fa', '0') === '1' && TwoFactor::ready() && !TwoFactor::enabled($u) && !str_starts_with($path, Http::url('/admin/account'))) {
            Http::flash('Two-step sign-in is required for every admin on this panel. Set it up below to continue.', 'error');
            Http::redirect('/admin/account');
        }
        if (!self::can($u, $perm)) {
            Util::security('warning', 'admin.forbidden', ['perm' => $perm, 'path' => $_SERVER['REQUEST_URI'] ?? ''], (int) $u['id']);
            Http::forbidden();
        }
        return $u;
    }

    public static function attempt(string $email, string $password): string|array
    {
        $email = strtolower(trim($email));
        if (!Util::rateLimit('login:ip:' . Util::ip(), 30, 3600)) {
            Util::security('warning', 'admin.login_rate_limited', ['email' => $email]);
            return 'Too many login attempts from this network. Try again later.';
        }
        $u = Db::one('SELECT * FROM admins WHERE email = ?', [$email]);
        $now = Util::now();
        if (!$u) {
            password_verify($password, self::hash('timing-equaliser'));       // same cost as a real check
            Util::security('info', 'admin.login_failed', ['email' => $email]);
            return 'Incorrect e-mail or password.';
        }
        if ($u['status'] !== 'active') {
            return 'This account is disabled.';
        }
        if ((int) $u['locked_until'] > $now) {
            return 'Account temporarily locked after failed attempts. Try again in ' . ceil(((int) $u['locked_until'] - $now) / 60) . ' minutes.';
        }
        if (!password_verify($password, $u['password_hash'])) {
            $fails = (int) $u['failed_logins'] + 1;
            $lock = $fails >= 5 ? $now + 900 : 0;
            Db::update('admins', ['failed_logins' => $lock ? 0 : $fails, 'locked_until' => $lock], 'id = ?', [(int) $u['id']]);
            Util::security($lock ? 'warning' : 'info', $lock ? 'admin.account_locked' : 'admin.login_failed', ['email' => $email], (int) $u['id']);
            return 'Incorrect e-mail or password.';
        }
        if (password_needs_rehash($u['password_hash'], PASSWORD_ARGON2ID)) {
            Db::update('admins', ['password_hash' => self::hash($password)], 'id = ?', [(int) $u['id']]);
        }
        if (TwoFactor::ready() && TwoFactor::enabled($u)) {
            // Password is right; the session is not signed in until the 6-digit code is checked too.
            self::start();
            session_regenerate_id(true);
            $_SESSION = ['pending_2fa' => (int) $u['id'], 'pending_at' => $now, 'pending_tries' => 0, 'csrf' => bin2hex(random_bytes(32))];
            Util::security('info', 'admin.password_ok_2fa_pending', [], (int) $u['id']);

            return ['pending_2fa' => true];
        }

        return self::finishLogin($u);
    }

    /**
     * Sign-in that was already proven elsewhere (the geckox.net website's signed staff link).
     * The password is skipped, but two-step sign-in still applies: with 2FA on, the session waits for the code
     * exactly like after a correct password. $after is where to go once signed in.
     */
    public static function trustedLogin(array $u, string $after): array
    {
        if ($u['status'] !== 'active' || (int) $u['locked_until'] > Util::now()) {
            return ['refused' => true];
        }
        if (TwoFactor::ready() && TwoFactor::enabled($u)) {
            self::start();
            session_regenerate_id(true);
            $_SESSION = ['pending_2fa' => (int) $u['id'], 'pending_at' => Util::now(), 'pending_tries' => 0, 'after_login' => $after, 'csrf' => bin2hex(random_bytes(32))];
            Util::security('info', 'admin.sso_2fa_pending', [], (int) $u['id']);

            return ['pending_2fa' => true];
        }
        $u = self::finishLogin($u);
        Util::security('info', 'admin.sso_login', [], (int) $u['id']);

        return $u;
    }

    /** Second step: the code from the authenticator app (or a recovery code). */
    public static function attempt2fa(string $code): string|array
    {
        self::start();
        $id = (int) ($_SESSION['pending_2fa'] ?? 0);
        if ($id === 0 || Util::now() - (int) ($_SESSION['pending_at'] ?? 0) > 300) {
            self::logout();
            return 'expired';
        }
        if (++$_SESSION['pending_tries'] > 5 || !Util::rateLimit('login2fa:' . $id, 10, 900)) {
            Util::security('warning', 'admin.2fa_too_many', [], $id);
            self::logout();
            return 'expired';
        }
        $u = Db::one('SELECT * FROM admins WHERE id = ? AND status = ?', [$id, 'active']);
        if (!$u || !TwoFactor::check($u, $code)) {
            Util::security('warning', 'admin.2fa_failed', [], $id);
            return 'That code is not right. Use the current 6-digit code from your app, or a recovery code.';
        }

        return self::finishLogin($u);
    }

    private static function finishLogin(array $u): array
    {
        $now = Util::now();
        self::start();
        session_regenerate_id(true);
        $_SESSION = ['admin_id' => (int) $u['id'], 'login_at' => $now, 'last_seen' => $now, 'csrf' => bin2hex(random_bytes(32)),
            'pw' => substr((string) Db::val('SELECT password_hash FROM admins WHERE id = ?', [(int) $u['id']]), -16)];
        Db::update('admins', ['failed_logins' => 0, 'locked_until' => 0, 'last_login_at' => $now], 'id = ?', [(int) $u['id']]);
        Util::security('info', 'admin.login', [], (int) $u['id']);
        return $u;
    }

    public static function logout(): void
    {
        self::start();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', ['expires' => time() - 42000, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Strict']);
        }
        session_destroy();
    }

    public static function hash(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID, ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 1]);
    }

    public static function passwordProblem(string $p): ?string
    {
        if (strlen($p) < 12) {
            return 'Password must be at least 12 characters.';
        }
        if (!preg_match('/[A-Za-z]/', $p) || !preg_match('/\d/', $p)) {
            return 'Password must contain letters and numbers.';
        }
        return null;
    }

    public static function csrf(): string
    {
        self::start();
        return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    }

    public static function checkCsrf(): void
    {
        self::start();
        $t = (string) ($_POST['_csrf'] ?? '');
        if ($t === '' || !hash_equals((string) ($_SESSION['csrf'] ?? ''), $t)) {
            Util::security('warning', 'admin.csrf_rejected', ['path' => $_SERVER['REQUEST_URI'] ?? '']);
            Http::forbidden('Your session expired or the form was submitted twice. Go back, reload the page and try again.');
        }
    }
}

final class Http
{
    public static function base(): string
    {
        return rtrim((string) Config::get('base_path', ''), '/');
    }

    public static function url(string $path, array $q = []): string
    {
        return self::base() . $path . ($q ? '?' . http_build_query($q) : '');
    }

    public static function redirect(string $path, array $q = []): never
    {
        header('Location: ' . self::url($path, $q), true, 303);
        exit;
    }

    public static function forbidden(string $msg = 'You do not have permission for this action.'): never
    {
        http_response_code(403);
        echo View::page('Not allowed', '<div class="rounded-lg border border-amber-300 bg-amber-50 p-6 text-amber-900">' . View::e($msg) . '</div>', null);
        exit;
    }

    public static function securityHeaders(): void
    {
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        header('Cache-Control: no-store');
        if (Config::get('require_https', true)) {
            header('Strict-Transport-Security: max-age=31536000');
        }
    }

    public static function flash(?string $msg = null, string $kind = 'ok'): ?array
    {
        Auth::start();
        if ($msg !== null) {
            $_SESSION['flash'] = [$kind, $msg];
            return null;
        }
        $f = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        return $f;
    }

    public static function post(string $k, string $d = ''): string
    {
        $v = $_POST[$k] ?? $d;
        return is_string($v) ? trim($v) : $d;
    }

    public static function get(string $k, string $d = ''): string
    {
        $v = $_GET[$k] ?? $d;
        return is_string($v) ? trim($v) : $d;
    }

    public static function int(string $k): int
    {
        return (int) ($_POST[$k] ?? $_GET[$k] ?? 0);
    }
}
