<?php
/**
 * Admin dashboard controllers. GET renders, POST acts (CSRF-checked, permission-checked, audited) then redirects.
 */
declare(strict_types=1);

namespace GeckoX;

use GeckoX\View as V;

final class Admin
{
    private const PER = 25;

    public static function handle(string $method, string $path): void
    {
        Http::securityHeaders();
        header('Content-Type: text/html; charset=utf-8');
        if (Config::get('require_https', true) && empty($_SERVER['HTTPS']) && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) !== 'https') {
            http_response_code(403);
            echo 'HTTPS is required.';
            return;
        }
        $path = rtrim($path, '/') ?: '/admin';
        $allow = array_filter(array_map('trim', explode(',', Util::setting('admin_ip_allowlist', ''))));
        if ($allow && !in_array(Util::ip(), $allow, true)) {
            Util::security('warning', 'admin.ip_refused', ['path' => $path]);
            http_response_code(403);
            echo 'Not available from this network.';
            return;
        }
        if ($method === 'POST') {
            Auth::checkCsrf();                         // every form, including sign-in (stops login CSRF)
        }
        try {
            match ($method . ' ' . $path) {
                'GET /admin/login' => self::loginForm(),
                'POST /admin/login' => self::login(),
                'GET /admin/login/verify' => self::verifyForm(),
                'POST /admin/login/verify' => self::verify(),
                'POST /admin/account/2fa' => self::twoFactor(),
                'POST /admin/logout' => self::logout(),
                'GET /admin/forgot' => self::forgotForm(),
                'POST /admin/forgot' => self::forgot(),
                'GET /admin/reset' => self::resetForm(),
                'POST /admin/reset' => self::reset(),
                'GET /admin' => self::overview(),
                'GET /admin/customers' => self::customers(),
                'GET /admin/customers/edit' => self::customerForm(),
                'POST /admin/customers/save' => self::customerSave(),
                'GET /admin/customers/view' => self::customerView(),
                'GET /admin/customers/assign' => self::assignForm(),
                'GET /admin/products' => self::products(),
                'GET /admin/products/edit' => self::productForm(),
                'POST /admin/products/save' => self::productSave(),
                'POST /admin/products/delete' => self::productDelete(),
                'GET /admin/licenses' => self::licenses(),
                'GET /admin/trials' => self::trials(),
                'GET /admin/licenses/new' => self::legacyNew('paid'),
                'GET /admin/trials/new' => self::legacyNew('trial'),
                'POST /admin/licenses/create' => self::licenseCreate(),
                'GET /admin/licenses/view' => self::licenseView(),
                'POST /admin/licenses/action' => self::licenseAction(),
                'GET /admin/devices' => self::devices(),
                'POST /admin/devices/deactivate' => self::deviceDeactivate(),
                'GET /admin/activations' => self::activations(),
                'GET /admin/reset-requests' => self::resetRequests(),
                'POST /admin/reset-requests/handle' => self::resetHandle(),
                'GET /admin/verification-logs' => self::verificationLogs(),
                'GET /admin/conversions' => self::conversions(),
                'GET /admin/shop' => self::shopOrders(),
                'GET /admin/website-orders' => self::websiteOrders(),
                'POST /admin/orders/delete' => self::ordersDelete(),
                'POST /admin/orders/restore' => self::ordersRestore(),
                'POST /admin/orders/purge' => self::ordersPurge(),
                'POST /admin/settings/woo' => self::wooSecret(),
                'GET /admin/export' => self::export(),
                'POST /admin/customers/delete' => self::customerDelete(),
                'GET /admin/security' => self::securityLogs(),
                'GET /admin/users' => self::users(),
                'POST /admin/users/save' => self::userSave(),
                'GET /admin/settings' => self::settings(),
                'POST /admin/settings/save' => self::settingsSave(),
                'GET /admin/account' => self::account(),
                'POST /admin/account/password' => self::accountPassword(),
                default => AdminV2::handle($method, $path) || AdminTools::handle($method, $path) ? null : self::notFound(),
            };
        } catch (ApiError $e) {
            Http::flash($e->getMessage(), 'error');
            $back = (string) ($_SERVER['HTTP_REFERER'] ?? '');
            $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
            if ($back !== '' && parse_url($back, PHP_URL_HOST) === $host) {
                header('Location: ' . $back, true, 303);
                exit;
            }
            Http::redirect('/admin');
        } catch (\Throwable $e) {
            error_log('[admin ' . Util::requestId() . '] ' . $e);
            if (!headers_sent()) {
                http_response_code(500);
            }
            echo V::page('Something went wrong', V::card('<p class="text-sm">The page could not be shown. Nothing was changed by this error. If it keeps happening, send this reference to the developer: <code class="gx-code">' .
                V::e(Util::requestId()) . '</code></p><p class="mt-4">' . V::btnLink('/admin', [], 'Back to Overview', 'secondary') . '</p>'), Auth::user());
        }
    }

    private static function notFound(): void
    {
        http_response_code(404);
        echo V::page('Page not found', V::card('<p class="text-sm">This page does not exist.</p>'), Auth::user());
    }

    private static function out(string $title, string $body, array $u): void
    {
        echo V::page($title, $body, $u);
    }

    // ================================================================== auth pages
    private static function loginForm(string $err = ''): void
    {
        if (Auth::user()) {
            Http::redirect('/admin');
        }
        $body = ($err ? '<div class="mb-4 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">' . V::e($err) . '</div>' : '') .
            V::form('/admin/login', V::input('email', 'E-mail', Http::post('email'), 'email', ['required' => true, 'autocomplete' => 'username', 'autofocus' => true]) .
                V::input('password', 'Password', '', 'password', ['required' => true, 'autocomplete' => 'current-password']) .
                '<div class="flex items-center justify-between gap-3 pt-1">' . V::button('Sign in') . '<a class="gx-link text-sm" href="' . V::e(Http::url('/admin/forgot')) . '">Forgot password?</a></div>');
        echo V::page('Sign in', $body, null, 'Use your GeckoX admin account.');
    }

    private static function login(): void
    {
        Auth::start();
        $r = Auth::attempt(Http::post('email'), (string) ($_POST['password'] ?? ''));
        if (is_string($r)) {
            self::loginForm($r);
            return;
        }
        if (isset($r['pending_2fa'])) {
            Http::redirect('/admin/login/verify');
        }
        Http::redirect('/admin');
    }

    private static function verifyForm(string $err = ''): void
    {
        Auth::start();
        if (empty($_SESSION['pending_2fa'])) {
            Http::redirect('/admin/login');
        }
        $body = ($err ? '<div class="mb-4 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">' . V::e($err) . '</div>' : '') .
            V::form('/admin/login/verify', V::input('code', 'Code', '', 'text', ['required' => true, 'autocomplete' => 'one-time-code', 'inputmode' => 'numeric', 'autofocus' => true, 'maxlength' => '16', 'placeholder' => '123 456'],
                'Lost your phone? Type one of your recovery codes (like abcde-12345) instead.') . V::button('Verify and sign in') .
                '<p class="text-sm"><a class="gx-link" href="' . V::e(Http::url('/admin/login')) . '">Start again</a></p>');
        echo V::page('Two-step sign-in', $body, null, 'Open your authenticator app and enter the 6-digit code for GeckoX License.');
    }

    private static function verify(): void
    {
        Auth::start();
        $after = AdminTools::safeAdminPath((string) ($_SESSION['after_login'] ?? '/admin'));
        $r = Auth::attempt2fa(Http::post('code'));
        if ($r === 'expired') {
            Http::flash('Sign-in timed out or too many wrong codes. Enter your password again.', 'error');
            Http::redirect('/admin/login');
        }
        if (is_string($r)) {
            self::verifyForm($r);
            return;
        }
        Http::redirect($after[0], $after[1]);
    }

    private static function logout(): void
    {
        $u = Auth::user();
        if ($u) {
            Util::security('info', 'admin.logout', [], (int) $u['id']);
        }
        Auth::logout();
        Http::redirect('/admin/login');
    }

    private static function forgotForm(): void
    {
        $body = V::form('/admin/forgot', V::input('email', 'E-mail', '', 'email', ['required' => true]) . V::button('Send reset link') .
            '<p class="text-sm"><a class="gx-link" href="' . V::e(Http::url('/admin/login')) . '">Back to sign in</a></p>');
        echo V::page('Reset password', $body, null, 'Enter your admin e-mail. If it exists, a reset link valid for 30 minutes is sent.');
    }

    private static function forgot(): void
    {
        $email = strtolower(Http::post('email'));
        if (Util::rateLimit('forgot:' . Util::ip(), 5, 3600)) {
            $u = Db::one('SELECT * FROM admins WHERE email = ? AND status = ?', [$email, 'active']);
            if ($u) {
                $token = Crypto::b64u(random_bytes(32));
                Db::update('admins', ['reset_token_hash' => Crypto::secretHash($token), 'reset_expires' => Util::now() + 1800], 'id = ?', [(int) $u['id']]);
                $link = rtrim((string) Config::get('app_url'), '/') . Http::url('/admin/reset', ['token' => $token]);
                $sent = Mailer::send($email, 'GeckoX License Admin - password reset', "Hello {$u['name']},\n\nOpen this link within 30 minutes to set a new password:\n$link\n\nIf you did not ask for this, ignore this e-mail.\n\nGeckoX Technology");
                Util::security('info', 'admin.password_reset_requested', ['email' => $email, 'mail_sent' => $sent], (int) $u['id']);
            }
        }
        Http::flash('If that e-mail belongs to an admin account, a reset link has been sent.');
        Http::redirect('/admin/login');
    }

    private static function resetForm(): void
    {
        $t = Http::get('token');
        $body = V::form('/admin/reset', '<input type="hidden" name="token" value="' . V::e($t) . '">' .
            V::input('password', 'New password (12+ characters, letters and numbers)', '', 'password', ['required' => true, 'autocomplete' => 'new-password']) .
            V::button('Set password'));
        echo V::page('Choose a new password', $body, null);
    }

    private static function reset(): void
    {
        $t = Http::post('token');
        $p = (string) ($_POST['password'] ?? '');
        $u = $t === '' ? null : Db::one('SELECT * FROM admins WHERE reset_token_hash = ? AND reset_expires >= ?', [Crypto::secretHash($t), Util::now()]);
        if (!$u) {
            Http::flash('This reset link is invalid or has expired.', 'error');
            Http::redirect('/admin/forgot');
        }
        if ($problem = Auth::passwordProblem($p)) {
            Http::flash($problem, 'error');
            Http::redirect('/admin/reset', ['token' => $t]);
        }
        Db::update('admins', ['password_hash' => Auth::hash($p), 'reset_token_hash' => null, 'reset_expires' => 0, 'failed_logins' => 0, 'locked_until' => 0, 'updated_at' => Util::now()], 'id = ?', [(int) $u['id']]);
        Util::security('info', 'admin.password_reset', [], (int) $u['id']);
        Http::flash('Password changed. Sign in with your new password.');
        Http::redirect('/admin/login');
    }

    private static function account(string $setupSecret = '', array $recovery = []): void
    {
        $u = Auth::require('view');
        $pw = V::card(V::form('/admin/account/password', V::input('current', 'Current password', '', 'password', ['required' => true, 'autocomplete' => 'current-password']) .
            V::input('password', 'New password (12+ characters, letters and numbers)', '', 'password', ['required' => true, 'autocomplete' => 'new-password']) .
            V::button('Change password'), 'max-w-md space-y-4'), 'Change password', '', 'key');
        $tf = '';
        if (TwoFactor::ready()) {
            $on = TwoFactor::enabled($u);
            if ($recovery) {
                $list = '<ul class="grid grid-cols-2 gap-2 font-mono text-sm">' . implode('', array_map(fn ($c) => '<li class="rounded-lg bg-gx-paper px-3 py-2">' . V::e($c) . '</li>', $recovery)) . '</ul>';
                $inner = '<div class="gx-hint mb-4">Two-step sign-in is on. Save these 10 recovery codes somewhere safe (password manager or printed). Each works once if you lose your phone. They are shown only now.</div>' .
                    '<div class="max-w-md">' . $list . '<div class="mt-4">' . V::copyBox(implode("\n", $recovery), 'sm', 'Copy all codes') . '</div></div>';
            } elseif ($setupSecret !== '') {
                $uri = TwoFactor::uri($setupSecret, (string) $u['email']);
                $inner = '<div class="grid gap-6 md:grid-cols-[220px_1fr]"><div class="grid h-[220px] w-[220px] place-items-center rounded-2xl border border-gx-line bg-white p-3" data-qr="' . V::e($uri) . '">' .
                    '<span class="text-xs text-gx-muted">Loading QR code…</span></div><div class="space-y-4"><ol class="list-decimal space-y-1 pl-5 text-sm text-gx-muted">' .
                    '<li>Open Google Authenticator, Microsoft Authenticator, 1Password or any TOTP app.</li><li>Scan the QR code, or type the key below.</li><li>Enter the 6-digit code the app shows.</li></ol>' .
                    V::copyBox(trim(chunk_split($setupSecret, 4, ' ')), 'sm', 'Copy key') .
                    V::form('/admin/account/2fa', '<input type="hidden" name="do" value="confirm"><div class="flex flex-wrap items-end gap-3"><div class="w-48">' .
                        V::input('code', '6-digit code', '', 'text', ['required' => true, 'inputmode' => 'numeric', 'autocomplete' => 'one-time-code', 'maxlength' => '7']) . '</div>' . V::button('Turn on') . '</div>') .
                    '</div></div><script src="' . V::e(Http::url('/assets/qrcode.js')) . '" defer></script>';
            } elseif ($on) {
                $left = count(json_decode((string) ($u['recovery_codes'] ?? '[]'), true) ?: []);
                $inner = '<p class="mb-4 flex items-center gap-2 text-sm"><span class="gx-tag">On</span> since ' . V::e(Util::dt((int) $u['totp_enabled_at'])) . ' · ' . $left . ' recovery code(s) left.</p>' .
                    V::form('/admin/account/2fa', '<input type="hidden" name="do" value="disable"><p class="text-sm text-gx-muted">To turn it off or get new recovery codes, confirm with your password and a current code.</p>' .
                        '<div class="grid gap-3 sm:grid-cols-2">' . V::input('current', 'Password', '', 'password', ['required' => true, 'autocomplete' => 'current-password']) .
                        V::input('code', 'Code from your app', '', 'text', ['required' => true, 'inputmode' => 'numeric', 'autocomplete' => 'one-time-code']) . '</div>' .
                        '<div class="flex flex-wrap gap-2"><button class="gx-btn gx-btn-secondary" name="also" value="codes">New recovery codes</button>' . V::button('Turn off two-step sign-in', 'danger-outline') . '</div>', 'max-w-xl space-y-4');
            } else {
                $inner = '<p class="mb-4 max-w-2xl text-sm text-gx-muted">With two-step sign-in, a stolen password alone is not enough: signing in also needs the 6-digit code from an app on your phone. Strongly recommended for every Super Admin.</p>' .
                    V::form('/admin/account/2fa', '<input type="hidden" name="do" value="setup">' . V::button('Set up two-step sign-in'), '');
            }
            $tf = '<div id="two-step">' . V::card($inner, 'Two-step sign-in', '', 'lock') . '</div>';
        }
        echo V::page('My account', $tf . $pw, $u, V::e($u['email']) . ' · ' . V::e(Auth::ROLES[$u['role']] ?? $u['role']));
    }

    private static function twoFactor(): void
    {
        Auth::start();
        $u = Auth::user() ?? Http::redirect('/admin/login');
        if (!TwoFactor::ready()) {
            throw new ApiError('VALIDATION', 'Apply the database update first (Settings → Database updates).');
        }
        switch (Http::post('do')) {
            case 'setup':
                $_SESSION['totp_setup'] = TwoFactor::newSecret();
                self::account($_SESSION['totp_setup']);
                return;
            case 'confirm':
                $secret = (string) ($_SESSION['totp_setup'] ?? '');
                $step = $secret !== '' ? TwoFactor::verify($secret, Http::post('code')) : null;
                if ($step === null) {
                    Http::flash('That code did not match. Check the time on your phone and try the newest code.', 'error');
                    $secret !== '' ? self::account($secret) : Http::redirect('/admin/account');
                    return;
                }
                [$plain, $hashes] = TwoFactor::recoveryCodes();
                Db::update('admins', ['totp_secret_enc' => Crypto::seal($secret, 'totp'), 'totp_enabled_at' => Util::now(), 'totp_last_step' => $step, 'recovery_codes' => $hashes, 'updated_at' => Util::now()], 'id = ?', [(int) $u['id']]);
                unset($_SESSION['totp_setup']);
                Util::security('warning', 'admin.2fa_enabled', [], (int) $u['id']);
                self::account('', $plain);
                return;
            case 'disable':
                if (!password_verify((string) ($_POST['current'] ?? ''), $u['password_hash']) || !TwoFactor::check($u, Http::post('code'))) {
                    Util::security('warning', 'admin.2fa_change_refused', [], (int) $u['id']);
                    throw new ApiError('VALIDATION', 'Password or code is not right.');
                }
                if (Http::post('also') === 'codes') {
                    [$plain, $hashes] = TwoFactor::recoveryCodes();
                    Db::update('admins', ['recovery_codes' => $hashes], 'id = ?', [(int) $u['id']]);
                    Util::security('info', 'admin.2fa_codes_renewed', [], (int) $u['id']);
                    self::account('', $plain);
                    return;
                }
                Db::update('admins', ['totp_secret_enc' => null, 'totp_enabled_at' => 0, 'totp_last_step' => 0, 'recovery_codes' => null, 'updated_at' => Util::now()], 'id = ?', [(int) $u['id']]);
                Util::security('warning', 'admin.2fa_disabled', [], (int) $u['id']);
                Http::flash('Two-step sign-in is off.');
                Http::redirect('/admin/account');
        }
        Http::redirect('/admin/account');
    }

    private static function accountPassword(): void
    {
        $u = Auth::require('view');
        if (!password_verify((string) ($_POST['current'] ?? ''), $u['password_hash'])) {
            throw new ApiError('VALIDATION', 'Current password is incorrect.');
        }
        $p = (string) ($_POST['password'] ?? '');
        if ($problem = Auth::passwordProblem($p)) {
            throw new ApiError('VALIDATION', $problem);
        }
        Db::update('admins', ['password_hash' => Auth::hash($p), 'updated_at' => Util::now()], 'id = ?', [(int) $u['id']]);
        Util::security('info', 'admin.password_changed', [], (int) $u['id']);
        $_SESSION['pw'] = substr((string) Db::val('SELECT password_hash FROM admins WHERE id = ?', [(int) $u['id']]), -16);
        Http::flash('Password changed. Other sessions have been signed out.');
        Http::redirect('/admin/account');
    }

    // ================================================================== overview
    /** Quick periods for the overview picker: key => [label, days back (0 = special)]. */
    private const RANGES = ['7d' => ['Last 7 days', 7], '30d' => ['Last 30 days', 30], '90d' => ['Last 90 days', 90], 'month' => ['This month', 0], 'year' => ['This year', 0]];

    /** [from, to, label, key] for the overview from ?range= or ?from=&to=. */
    private static function period(): array
    {
        $now = Util::now();
        $tz = new \DateTimeZone((string) Config::get('display_timezone', 'Asia/Dhaka'));
        $today = (new \DateTimeImmutable('now', $tz))->setTime(0, 0);
        $key = Http::get('range');
        if (Http::get('from') !== '' || Http::get('to') !== '') {
            $from = self::dateParam('from', $now - 29 * 86400);
            $to = min($now, self::dateParam('to', $now, true));
            if ($from > $to) {
                [$from, $to] = [$to - 86400, $from];
            }

            return [$from, $to, Util::dt($from, false) . ' – ' . Util::dt($to, false), 'custom'];
        }
        $key = isset(self::RANGES[$key]) ? $key : '30d';
        $from = match ($key) {
            'month' => $today->modify('first day of this month')->getTimestamp(),
            'year' => $today->setDate((int) $today->format('Y'), 1, 1)->getTimestamp(),
            default => $today->modify('-' . (self::RANGES[$key][1] - 1) . ' days')->getTimestamp(),
        };

        return [$from, $now, self::RANGES[$key][0], $key];
    }

    private static function overview(): void
    {
        $u = Auth::require('view');
        [$from, $to, $periodLabel, $rangeKey] = self::period();
        $span = max(86400, $to - $from);
        $pFrom = $from - $span;
        $now = Util::now();
        $c = fn(string $sql, array $p = []) => (int) Db::val($sql, $p);

        // One pass over licenses for every headline number (was a dozen separate COUNTs).
        $L = Db::one("SELECT
            SUM(CASE WHEN type IN ('lifetime','term') AND status = 'active' AND (type = 'lifetime' OR expires_at = 0 OR expires_at > :n1) THEN 1 ELSE 0 END) AS active_paid,
            SUM(CASE WHEN type = 'trial' THEN 1 ELSE 0 END) AS trials_total,
            SUM(CASE WHEN type = 'trial' AND trial_started_at > 0 THEN 1 ELSE 0 END) AS trials_activated,
            SUM(CASE WHEN type = 'trial' AND status = 'converted' THEN 1 ELSE 0 END) AS converted,
            SUM(CASE WHEN type = 'trial' AND status = 'active' AND (trial_expires_at = 0 OR trial_expires_at > :n2) THEN 1 ELSE 0 END) AS active_trials,
            SUM(CASE WHEN type = 'term' AND status = 'active' AND expires_at > :n3 AND expires_at <= :n4 THEN 1 ELSE 0 END) AS expiring,
            SUM(CASE WHEN type = 'lifetime' AND status = 'active' THEN 1 ELSE 0 END) AS mix_lifetime,
            SUM(CASE WHEN type = 'term' AND status = 'active' THEN 1 ELSE 0 END) AS mix_term,
            SUM(CASE WHEN type = 'subscription' AND status = 'active' THEN 1 ELSE 0 END) AS mix_sub,
            SUM(CASE WHEN status IN ('suspended','revoked') THEN 1 ELSE 0 END) AS mix_stopped,
            SUM(CASE WHEN status = 'expired' THEN 1 ELSE 0 END) AS mix_ended,
            SUM(CASE WHEN type = 'lifetime' THEN 1 ELSE 0 END) AS all_lifetime
            FROM licenses", ['n1' => $now, 'n2' => $now, 'n3' => $now, 'n4' => $now + 30 * 86400]) ?? [];
        $L = array_map('intval', $L);
        $activeSubs = $c("SELECT COUNT(DISTINCT s.license_id) FROM subscriptions s JOIN licenses l ON l.id = s.license_id WHERE l.status = 'active' AND s.status = 'active' AND s.grace_until >= ?", [$now]);
        $customers = $c('SELECT COUNT(*) FROM customers');

        // Change against the previous period of the same length, and a daily sparkline, for each headline card.
        $pct = function (string $sql) use ($c, $from, $to, $pFrom): ?float {
            $cur = $c($sql, [$from, $to]);
            $prev = $c($sql, [$pFrom, $from - 1]);
            return $prev === 0 ? ($cur === 0 ? 0.0 : null) : 100 * ($cur - $prev) / $prev;
        };
        $qCust = 'SELECT COUNT(*) FROM customers WHERE created_at BETWEEN ? AND ?';
        $qPaid = "SELECT COUNT(*) FROM licenses WHERE type IN ('lifetime','term') AND created_at BETWEEN ? AND ?";
        $qSubs = 'SELECT COUNT(*) FROM subscriptions WHERE created_at BETWEEN ? AND ?';
        $qTrial = "SELECT COUNT(*) FROM licenses WHERE type = 'trial' AND created_at BETWEEN ? AND ?";
        $spark = fn(string $sql) => self::daily($sql, $from, $to);
        $stats = '<div class="mb-6 grid gap-5 sm:grid-cols-2 xl:grid-cols-4">' .
            V::stat('Customers', $customers, 'green', 'users', $pct($qCust), $spark('SELECT created_at AS at FROM customers WHERE created_at BETWEEN ? AND ?'), Http::url('/admin/customers')) .
            V::stat('Active paid licenses', $L['active_paid'] ?? 0, 'leaf', 'wallet', $pct($qPaid), $spark("SELECT created_at AS at FROM licenses WHERE type IN ('lifetime','term') AND created_at BETWEEN ? AND ?"), Http::url('/admin/licenses')) .
            V::stat('Active subscriptions', $activeSubs, 'sky', 'cloud', $pct($qSubs), $spark('SELECT created_at AS at FROM subscriptions WHERE created_at BETWEEN ? AND ?'), Http::url('/admin/subscriptions')) .
            V::stat('Active trials', $L['active_trials'] ?? 0, 'sun', 'bolt', $pct($qTrial), $spark("SELECT created_at AS at FROM licenses WHERE type = 'trial' AND created_at BETWEEN ? AND ?"), Http::url('/admin/trials')) .
            '</div>';

        $act = $L['trials_activated'] ?? 0;
        $conv = $L['converted'] ?? 0;
        $rate = $act ? 100 * $conv / $act : 0;
        $exp = $L['expiring'] ?? 0;
        $calendar = '<svg class="hidden h-24 w-24 shrink-0 sm:block" viewBox="0 0 96 96" aria-hidden="true"><rect x="14" y="20" width="66" height="62" rx="12" class="fill-white"/><rect x="14" y="20" width="66" height="20" rx="10" class="fill-gx-coral"/><rect x="14" y="30" width="66" height="10" class="fill-gx-coral"/>' .
            '<rect x="28" y="12" width="7" height="16" rx="3.5" class="fill-[#F59A84]"/><rect x="59" y="12" width="7" height="16" rx="3.5" class="fill-[#F59A84]"/>';
        foreach ([0, 1, 2] as $row) {
            foreach ([0, 1, 2, 3] as $col) {
                $calendar .= '<rect x="' . (23 + $col * 13) . '" y="' . (47 + $row * 11) . '" width="8" height="6" rx="2" class="' . ($row === 1 && $col === 2 ? 'fill-gx-coral' : 'fill-[#FBD5C8]') . '"/>';
            }
        }
        $calendar .= '</svg>';
        $pair = '<div class="mb-6 grid gap-5 lg:grid-cols-2">' .
            '<a href="' . V::e(Http::url('/admin/conversions')) . '" class="gx-card !mb-0 flex items-center gap-5 transition hover:shadow-lift"><span class="grid h-14 w-14 shrink-0 place-items-center rounded-full bg-gx-leafsoft text-gx-green">' .
            '<span class="grid h-9 w-9 place-items-center rounded-full bg-gx-green text-white">' . V::icon('tick', 'h-5 w-5') . '</span></span><div class="min-w-0 flex-1"><div class="text-sm font-semibold text-gx-ink">Trial → paid</div>' .
            '<div class="mt-0.5 text-[30px] font-bold leading-tight text-gx-ink">' . ($act ? V::e(round($rate, 1)) . '%' : '–') . '</div><div class="text-sm text-gx-muted">' . $conv . ' of ' . $act . ' activated trials</div>' .
            '<div class="mt-3 max-w-md">' . V::progress($rate, 'forest', 'h-2') . '</div></div></a>' .
            '<a href="' . V::e(Http::url('/admin/licenses', ['ending' => '30'])) . '" class="flex items-center gap-5 rounded-2xl border border-[#FBE3C4] bg-gradient-to-r from-gx-sunsoft to-[#FFEFE6] p-5 shadow-card transition hover:shadow-lift sm:p-6">' .
            '<span class="grid h-14 w-14 shrink-0 place-items-center rounded-full bg-[#FFE7C7] text-gx-sun">' . V::icon('clock', 'h-7 w-7') . '</span><div class="min-w-0 flex-1"><div class="text-sm font-semibold text-gx-ink">Ending in 30 days</div>' .
            '<div class="mt-0.5 text-[30px] font-bold leading-tight text-gx-ink">' . $exp . '</div><div class="text-sm text-gx-muted">fixed-period licenses to renew</div></div>' . $calendar . '</a></div>';

        // One tile per product category: products, licenses in use, where to go next.
        $tones = [Catalog::EXCEL => 'leaf', Catalog::DESKTOP => 'sky', Catalog::ANDROID => 'leaf', Catalog::CLOUD => 'sky', Catalog::SELF_HOSTED => 'coral'];
        $icons = [Catalog::EXCEL => 'sheet', Catalog::DESKTOP => 'monitor', Catalog::ANDROID => 'android', Catalog::CLOUD => 'cloud', Catalog::SELF_HOSTED => 'server'];
        $cats = '<div class="mb-6 grid gap-5 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">';
        foreach (Catalog::CATEGORIES as $cat => [$label]) {
            [$w] = Catalog::licenseWhere($cat);
            $n = $c("SELECT COUNT(*) FROM licenses l JOIN products p ON p.id = l.product_id WHERE $w AND l.status = 'active'");
            $prods = count(Catalog::products($cat, true));
            $cats .= '<a href="' . V::e(Http::url('/admin/products', ['cat' => $cat])) . '" class="gx-choice !p-5">' .
                '<div class="mb-4 flex items-center justify-between"><span class="gx-tile-icon gx-tone-' . $tones[$cat] . '">' . V::icon($icons[$cat], 'h-6 w-6') . '</span>' .
                V::icon('chevron', 'h-5 w-5 text-gx-muted') . '</div><div class="font-semibold text-gx-ink">' . V::e($label) . '</div>' .
                '<div class="mt-1 text-sm leading-snug text-gx-muted">' . $prods . ' product' . ($prods === 1 ? '' : 's') . '<br>' . $n . ' active license' . ($n === 1 ? '' : 's') . '</div></a>';
        }
        $cats .= '</div>';

        $filter = '<form method="get" class="mb-6 flex flex-wrap items-end gap-3">' .
            '<div class="w-44">' . V::input('from', 'From', self::ymd($from), 'date') . '</div><div class="w-44">' . V::input('to', 'To', self::ymd($to), 'date') . '</div>' . V::button('Apply period') .
            '<span class="ml-auto self-center text-xs text-gx-muted">Charts show ' . V::e(Util::dt($from, false)) . ' – ' . V::e(Util::dt($to, false)) . '</span></form>';

        $actS = self::daily("SELECT at FROM events WHERE action = 'device.activated' AND at BETWEEN ? AND ?", $from, $to);
        $verS = self::daily("SELECT at FROM api_log WHERE endpoint IN ('verify','refresh') AND result = 'ok' AND at BETWEEN ? AND ?", $from, $to);
        $triS = self::daily("SELECT created_at AS at FROM licenses WHERE type = 'trial' AND created_at BETWEEN ? AND ?", $from, $to);
        $trend = V::card(V::area([['Activations', $actS, 'green'], ['Verifications', $verS, 'sky'], ['Trials issued', $triS, 'amber']], 'ov'), 'Activity',
            '<span class="gx-chip">' . V::e($periodLabel) . '</span>', 'chart', 'xl:col-span-2');
        $mix = V::card(V::donut([
            ['Lifetime', $L['mix_lifetime'] ?? 0, 'forest'],
            ['Fixed period', $L['mix_term'] ?? 0, 'teal'],
            ['Subscriptions', $L['mix_sub'] ?? 0, 'sky'],
            ['Active trials', $L['active_trials'] ?? 0, 'amber'],
            ['Suspended / revoked', $L['mix_stopped'] ?? 0, 'coral'],
            ['Ended', $L['mix_ended'] ?? 0, 'rose'],
        ], 'licenses'), 'License mix', '', 'pie');
        $tt = $L['trials_total'] ?? 0;
        $funnel = V::card(V::hbars([
            ['Trials issued', $tt, 'forest'],
            ['Trials activated', $act, 'forest', $tt ? round(100 * $act / $tt) . '%' : ''],
            ['Converted to paid', $conv, 'forest', $tt ? round(100 * $conv / $tt) . '%' : ''],
        ]), 'Trial funnel');
        $periods = [['Lifetime', $L['all_lifetime'] ?? 0, 'forest']];
        $byTerm = [];
        foreach (Db::all("SELECT term_months, COUNT(*) AS n FROM licenses WHERE type = 'term' GROUP BY term_months") as $r) {
            $byTerm[(int) $r['term_months']] = (int) $r['n'];
        }
        foreach (LicenseService::TERM_MONTHS as $m) {
            $periods[] = [LicenseService::monthsLabel($m), $byTerm[$m] ?? 0, 'forest'];
        }
        $byPeriod = V::card(V::hbars($periods), 'Device licenses by period');
        $soon = Db::all("SELECT l.id, l.public_id, l.type, l.expires_at, l.trial_expires_at, c.name FROM licenses l JOIN customers c ON c.id = l.customer_id
            WHERE l.status = 'active' AND ((l.type = 'term' AND l.expires_at > ? AND l.expires_at <= ?) OR (l.type = 'trial' AND l.trial_expires_at > ? AND l.trial_expires_at <= ?))
            ORDER BY CASE WHEN l.type = 'term' THEN l.expires_at ELSE l.trial_expires_at END LIMIT 6", [$now, $now + 30 * 86400, $now, $now + 86400]);
        $items = '';
        foreach ($soon as $r) {
            $left = ($r['type'] === 'term' ? (int) $r['expires_at'] : (int) $r['trial_expires_at']) - $now;
            $items .= '<li class="flex items-center justify-between gap-3 rounded-xl border border-gx-line px-3.5 py-2.5"><div class="min-w-0"><div class="truncate text-sm font-semibold text-gx-ink">' . V::e($r['name']) . '</div>' .
                '<div class="whitespace-nowrap text-sm">' . V::link('/admin/licenses/view', ['id' => $r['id']], $r['public_id']) . '</div><div class="text-xs text-gx-muted">' . V::e($r['type'] === 'term' ? 'fixed period' : 'trial') . '</div></div>' .
                '<span class="gx-left ' . ($r['type'] === 'trial' ? 'gx-left-soon' : 'gx-left-later') . '">' . V::e(self::remaining($left)) . '</span></li>';
        }
        $expList = V::card($items ? '<ul class="space-y-2.5">' . $items . '</ul>' : '<p class="text-sm text-gx-muted">Nothing ends in the next 30 days.</p>', 'Ending soon');
        $events = array_map(fn($e) => [V::e(Util::dt($e['at'])),
            '<div class="font-medium">' . V::e(ucfirst(str_replace(['.', '_'], ' ', $e['action']))) . '</div><div class="mt-0.5 line-clamp-2 max-w-[340px] text-gx-muted">' . V::json($e['detail']) . '</div>',
            $e['license_id'] ? '<span class="whitespace-nowrap">' . V::link('/admin/licenses/view', ['id' => $e['license_id']], (string) $e['public_id']) . '</span>' : ''],
            Db::all("SELECT e.*, l.public_id FROM events e LEFT JOIN licenses l ON l.id = e.license_id ORDER BY e.at DESC, e.id DESC LIMIT 6"));
        $recent = V::card(V::table(['Time', 'Event', 'License'], $events, 'No activity yet.'), 'Recent activity', V::viewAll('/admin/activations'), 'clock');
        $sec = '';
        if (Auth::can($u, 'logs.security')) {
            $rows = array_map(fn($r) => [V::e(Util::dt($r['at'])), V::badge($r['severity']), V::e($r['kind'])],
                Db::all("SELECT * FROM security_log WHERE severity <> 'info' ORDER BY id DESC LIMIT 6"));
            $sec = V::card(V::table(['Time', 'Severity', 'Event'], $rows, 'No recent security events.'), 'Security events', V::viewAll('/admin/security'), 'shieldok');
        }
        $menu = '';
        foreach (self::RANGES as $k => [$label]) {
            $menu .= '<a href="' . V::e(Http::url('/admin', ['range' => $k])) . '"' . ($k === $rangeKey ? ' class="font-semibold !text-gx-green"' : '') . '>' . V::e($label) . '</a>';
        }
        $picker = '<details class="gx-menu"><summary class="gx-btn gx-btn-secondary">' . V::icon('calendar', 'h-4 w-4 text-gx-muted') . V::e($periodLabel) . V::icon('down', 'h-4 w-4 text-gx-muted') . '</summary>' .
            '<div class="gx-pop w-52">' . $menu . '</div></details>';
        $first = strtok(trim((string) $u['name']), ' ') ?: '';

        echo V::page('Overview', $stats . $pair . $cats . $filter .
            '<div class="grid gap-x-6 xl:grid-cols-3">' . $trend . $mix . '</div>' .
            '<div class="grid gap-x-6 lg:grid-cols-3">' . $funnel . $byPeriod . $expList . '</div>' .
            '<div class="grid gap-x-6 xl:grid-cols-2">' . $recent . $sec . '</div>', $u,
            'Welcome back' . ($first !== '' ? ', ' . V::e($first) : '') . '. Here is what is happening with your licenses.', $picker);
    }

    /**
     * Counts per day for the chart (per week past ~2 months, per month past ~14 months), in the display time zone.
     * $sql selects a column named "at" between two bound timestamps.
     */
    private static function daily(string $sql, int $from, int $to): array
    {
        $tz = new \DateTimeZone((string) Config::get('display_timezone', 'Asia/Dhaka'));
        $days = (int) ceil(($to - $from) / 86400);
        [$step, $fmt] = $days <= 62 ? ['+1 day', 'j M'] : ($days <= 430 ? ['+1 week', 'j M'] : ['+1 month', 'M Y']);
        $out = [];
        $starts = [];
        $d = (new \DateTimeImmutable('@' . $from))->setTimezone($tz)->setTime(0, 0);
        if ($step === '+1 week') {
            $d = $d->modify('monday this week');
        } elseif ($step === '+1 month') {
            $d = $d->modify('first day of this month');
        }
        $end = (new \DateTimeImmutable('@' . $to))->setTimezone($tz);
        while ($d <= $end && count($out) < 120) {
            $out[$d->format($fmt)] = 0;
            $starts[] = [$d->getTimestamp(), $d->format($fmt)];
            $d = $d->modify($step);
        }
        // Group by day inside the database (api_log can hold a year of verifications), then fold days into buckets.
        $origin = $starts ? $starts[0][0] : $from;
        $perDay = Db::all('SELECT ((t.at - ?) - ((t.at - ?) % 86400)) / 86400 AS d, COUNT(*) AS n FROM (' . $sql . ') t WHERE t.at >= ? GROUP BY d', [$origin, $origin, $from, $to, $origin]);
        foreach ($perDay as $r) {
            $at = $origin + (int) $r['d'] * 86400;
            $key = null;
            foreach ($starts as [$ts, $label]) {        // last bucket that starts at or before this day
                if ($ts > $at) {
                    break;
                }
                $key = $label;
            }
            if ($key !== null) {
                $out[$key] += (int) $r['n'];
            }
        }
        return $out;
    }

    /** Y-m-d in the display time zone (for date inputs). */
    private static function ymd(int $ts): string
    {
        return (new \DateTimeImmutable('@' . $ts))->setTimezone(new \DateTimeZone((string) Config::get('display_timezone', 'Asia/Dhaka')))->format('Y-m-d');
    }

    private static function dateParam(string $k, int $default, bool $endOfDay = false): int
    {
        $v = Http::get($k);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return $default;
        }
        $d = new \DateTimeImmutable($v . ($endOfDay ? ' 23:59:59' : ' 00:00:00'), new \DateTimeZone((string) Config::get('display_timezone', 'Asia/Dhaka')));
        return $d->getTimestamp();
    }

    // ================================================================== customers
    private static function customers(): void
    {
        $u = Auth::require('view');
        $q = Http::get('q');
        $page = max(1, (int) Http::get('page', '1'));
        $where = '1=1';
        $p = [];
        if ($q !== '') {
            $where = '(name LIKE ? OR pharmacy_name LIKE ? OR mobile LIKE ? OR email LIKE ? OR purchase_ref LIKE ?)';
            $p = array_fill(0, 5, '%' . $q . '%');
        }
        $total = (int) Db::val("SELECT COUNT(*) FROM customers WHERE $where", $p);
        $list = Db::all("SELECT c.*, (SELECT COUNT(*) FROM licenses l WHERE l.customer_id = c.id AND l.type <> 'trial') AS lic,
            (SELECT COUNT(*) FROM licenses l WHERE l.customer_id = c.id AND l.type = 'trial') AS tri FROM customers c WHERE $where ORDER BY c.id DESC LIMIT " . self::PER . ' OFFSET ' . (($page - 1) * self::PER), $p);
        $canAssign = Auth::can($u, 'licenses.create');
        $rows = array_map(fn($c) => [V::link('/admin/customers/view', ['id' => $c['id']], $c['name']), V::e($c['pharmacy_name']), V::e($c['mobile']), V::e($c['email']),
            V::e($c['lic']), V::e($c['tri']), V::e(Util::dt($c['created_at'], false)),
            $canAssign ? V::link('/admin/customers/assign', ['customer_id' => $c['id']], 'Assign product') : ''], $list);
        $top = '<div class="mb-4 flex flex-wrap items-end justify-between gap-3"><form method="get" class="flex items-end gap-2">' . V::input('q', 'Search name, business, mobile, e-mail or purchase ref', $q) .
            V::button('Search', 'secondary') . '</form>' .
            '<div class="flex gap-2">' . self::exportLink($u, 'customers') .
            (Auth::can($u, 'customers.edit') ? V::btnLink('/admin/customers/edit', [], 'Add customer', 'primary', 'plus') : '') . '</div></div>';
        self::out('Customers', V::card($top . V::table(['Customer', 'Business', 'Mobile', 'E-mail', 'Licenses', 'Trials', 'Added', ''], $rows, 'No customers yet.') .
            V::pager($page, $total, self::PER, ['q' => $q], '/admin/customers')), $u);
    }

    private static function customerForm(): void
    {
        $u = Auth::require('customers.edit');
        $c = Http::int('id') ? Db::one('SELECT * FROM customers WHERE id = ?', [Http::int('id')]) : null;
        $c ??= ['id' => 0, 'name' => '', 'pharmacy_name' => '', 'mobile' => '', 'email' => '', 'address' => '', 'district' => '', 'purchase_ref' => '', 'notes' => ''];
        $isNew = !$c['id'];
        $f = '<input type="hidden" name="id" value="' . (int) $c['id'] . '"><div class="grid gap-4 md:grid-cols-2">' .
            V::input('name', 'Contact name *', (string) $c['name'], 'text', ['required' => true, 'maxlength' => '160']) .
            V::input('pharmacy_name', 'Business name *', (string) $c['pharmacy_name'], 'text', ['required' => true, 'maxlength' => '190'], 'Pharmacy, shop, factory or company.') .
            V::input('mobile', 'Mobile', (string) $c['mobile'], 'tel', ['maxlength' => '32'], 'Used for the one-trial-per-customer check.') .
            V::input('email', 'E-mail', (string) $c['email'], 'email', ['maxlength' => '190']) .
            V::input('district', 'District', (string) $c['district'], 'text', ['maxlength' => '80']) .
            V::input('purchase_ref', 'Purchase reference', (string) $c['purchase_ref'], 'text', ['maxlength' => '120'], 'Order or payment ID, if known.') . '</div>' .
            V::textarea('address', 'Address', (string) $c['address']) . V::textarea('notes', 'Notes', (string) $c['notes']) .
            '<p class="gx-help">Collect only what support needs. No sales or stock data is ever sent to this platform.</p>' .
            '<div class="flex flex-wrap gap-2">' . V::button($isNew ? 'Save and choose a product' : 'Save customer') .
            V::btnLink($isNew ? '/admin/customers' : '/admin/customers/view', $isNew ? [] : ['id' => $c['id']], 'Cancel', 'secondary') . '</div>';
        echo V::page($isNew ? 'Add customer' : 'Edit customer', V::card(V::form('/admin/customers/save', $f)), $u,
            $isNew ? 'Step 1 of 2: who is the customer? Next you choose the product category and what to issue.' : '');
    }

    private static function customerSave(): void
    {
        $u = Auth::require('customers.edit');
        $id = Http::int('id');
        $row = ['name' => mb_substr(Http::post('name'), 0, 160), 'pharmacy_name' => mb_substr(Http::post('pharmacy_name'), 0, 190),
            'mobile' => Http::post('mobile') ?: null, 'email' => Http::post('email') ?: null, 'address' => Http::post('address') ?: null,
            'district' => Http::post('district') ?: null, 'purchase_ref' => Http::post('purchase_ref') ?: null, 'notes' => Http::post('notes') ?: null];
        if ($row['name'] === '' || $row['pharmacy_name'] === '') {
            throw new ApiError('VALIDATION', 'Contact name and business name are required.');
        }
        if ($row['email'] !== null && !filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
            throw new ApiError('VALIDATION', 'E-mail address is not valid.');
        }
        $row['mobile_norm'] = Util::normMobile($row['mobile']);
        $row['email_norm'] = Util::normEmail($row['email']);
        if ($row['mobile_norm'] !== null && !preg_match('/^01[3-9]\d{8}$/', $row['mobile_norm']) && strlen($row['mobile_norm']) < 7) {
            throw new ApiError('VALIDATION', 'Mobile number is not valid.');
        }
        $row['updated_at'] = Util::now();
        if ($id) {
            $prev = Db::one('SELECT * FROM customers WHERE id = ?', [$id]) ?? throw new ApiError('NOT_FOUND', 'Customer not found', 404);
            Db::update('customers', $row, 'id = ?', [$id]);
            $changed = array_keys(array_diff_assoc(array_map('strval', array_intersect_key($row, $prev)), array_map('strval', array_intersect_key($prev, $row))));
            Util::event('admin', (string) $u['id'], null, $id, 'customer.updated', ['fields' => implode(',', array_diff($changed, ['updated_at']))]);
            Http::flash('Customer saved.');
            Http::redirect('/admin/customers/view', ['id' => $id]);
        }
        $id = Db::insert('customers', $row + ['created_by' => (int) $u['id'], 'created_at' => Util::now()]);
        Util::event('admin', (string) $u['id'], null, $id, 'customer.created', []);
        Http::flash('Customer saved. Now choose what to give them.');
        if (Auth::can($u, 'licenses.create')) {
            Http::redirect('/admin/customers/assign', ['customer_id' => $id]);
        }
        Http::redirect('/admin/customers/view', ['id' => $id]);
    }

    /** Where a license is managed: subscription screen for server products, license screen for device products. */
    public static function licenseUrl(array $lic, array $product): array
    {
        return Catalog::isServer($product) ? ['/admin/subscriptions/view', ['id' => $lic['id']]] : ['/admin/licenses/view', ['id' => $lic['id']]];
    }

    private static function customerView(): void
    {
        $u = Auth::require('view');
        $c = Db::one('SELECT * FROM customers WHERE id = ?', [Http::int('id')]) ?? throw new ApiError('NOT_FOUND', 'Customer not found', 404);
        $info = V::facts(['Contact' => $c['name'], 'Business' => $c['pharmacy_name'], 'Mobile' => $c['mobile'], 'E-mail' => $c['email'], 'District' => $c['district'],
            'Purchase ref' => $c['purchase_ref'], 'Address' => $c['address'], 'Notes' => $c['notes'], 'Added' => Util::dt($c['created_at'])]
            + (!empty($c['external_ref']) ? ['geckox.net account' => substr((string) $c['external_ref'], strlen(Store::SOURCE) + 1)] : []));
        $actions = '';
        if (Auth::can($u, 'licenses.create')) {
            $actions .= V::btnLink('/admin/customers/assign', ['customer_id' => $c['id']], 'Assign product', 'primary', 'plus');
        }
        if (Auth::can($u, 'customers.edit')) {
            $actions .= V::btnLink('/admin/customers/edit', ['id' => $c['id']], 'Edit', 'secondary', 'edit');
        }
        $danger = '';
        if (Auth::can($u, 'records.delete')) {
            $n = (int) Db::val('SELECT COUNT(*) FROM licenses WHERE customer_id = ?', [(int) $c['id']]);
            $danger = self::dangerCard('/admin/customers/delete', (int) $c['id'], 'Delete customer permanently',
                'Deletes this customer and <b>' . $n . '</b> license(s)/trial(s) with their devices and reset requests. Their software stops working at the next online check. ' .
                'This cannot be undone (only a backup restore brings it back); the event history is kept. To stop a customer but keep the record, <b>Revoke</b> the license instead.');
        }
        $lics = Db::all('SELECT l.*, p.name AS product, p.code, p.kind, ' . (Catalog::ready() ? 'p.hosting AS product_hosting' : 'NULL AS product_hosting') . ', pl.name AS plan_name,
            (SELECT MAX(s.period_end) FROM subscriptions s WHERE s.license_id = l.id AND s.status = \'active\') AS period_end
            FROM licenses l JOIN products p ON p.id = l.product_id LEFT JOIN plans pl ON pl.id = l.plan_id WHERE l.customer_id = ? ORDER BY l.id DESC', [(int) $c['id']]);
        $lr = [];
        foreach ($lics as $l) {
            $prod = ['kind' => $l['kind'], 'hosting' => $l['product_hosting']];
            [$path, $q] = self::licenseUrl($l, $prod);
            $ends = match ($l['type']) {
                'trial' => (int) $l['trial_expires_at'] ? Util::dt($l['trial_expires_at'], false) : 'starts at activation',
                'term' => (int) $l['expires_at'] ? Util::dt($l['expires_at'], false) : 'starts at activation',
                'subscription' => (int) $l['period_end'] ? Util::dt((int) $l['period_end'], false) : 'no paid period yet',
                default => 'never',
            };
            $lr[] = [V::link($path, $q, $l['public_id']), '<div class="font-medium">' . V::e($l['product']) . '</div><div class="mt-1">' . V::category(Catalog::licenseCategory($l, $prod)) . '</div>',
                V::badge($l['type']), V::e($l['plan_name'] ?? ($l['type'] === 'subscription' ? '—' : LicenseService::periodLabel($l))), V::badge($l['status']),
                V::e(LicenseService::activeCount((int) $l['id']) . ' / ' . $l['max_devices']), V::e($ends)];
        }
        $devs = Db::all('SELECT d.*, l.public_id FROM devices d JOIN licenses l ON l.id = d.license_id WHERE l.customer_id = ? ORDER BY d.id DESC', [(int) $c['id']]);
        $dr = array_map(fn($d) => [V::e(($d['domain'] ?? '') ?: $d['device_name']), '<code class="gx-code">' . V::e($d['device_id']) . '</code>', V::e($d['public_id']), V::badge($d['status']),
            V::e(Util::dt($d['registered_at'])), V::e(Util::dt($d['last_verified_at']))], $devs);
        self::out($c['pharmacy_name'], V::card($info, 'Customer profile', $actions) .
            V::card(V::table(['License', 'Product', 'Type', 'Plan / period', 'Status', 'Devices', 'Ends'], $lr, 'No products assigned yet. Use “Assign product”.'), 'Products and licenses') .
            V::card(V::table(['Device / domain', 'ID', 'License', 'Status', 'Registered', 'Last verified'], $dr, 'No devices or installations yet.'), 'Devices and installations') . $danger, $u);
    }

    // ================================================================== assign a product (one flow for every category)
    private static function assignForm(): void
    {
        $u = Auth::require('licenses.create');
        $cid = Http::int('customer_id');
        $c = $cid ? Db::one('SELECT * FROM customers WHERE id = ?', [$cid]) : null;
        $cat = Catalog::valid(Http::get('cat')) ? Http::get('cat') : '';
        $mode = Http::get('mode') === 'trial' ? 'trial' : 'paid';
        $keep = $c ? ['customer_id' => $c['id']] : [];

        $who = $c ? '<div class="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-gx-line bg-white px-4 py-3 text-sm">' .
                '<div><span class="text-gx-muted">Customer:</span> <b>' . V::e($c['name']) . '</b> · ' . V::e($c['pharmacy_name']) . ' · ' . V::e($c['mobile'] ?: $c['email'] ?: 'no contact') . '</div>' .
                V::link('/admin/customers/view', ['id' => $c['id']], 'Open customer') . '</div>' : '';

        // Step 1: category, in two groups
        $cards = '';
        foreach (['Device-based · activated per device · lifetime or fixed-period license' => Catalog::DEVICE, 'Server-based · plan subscription' => Catalog::SERVER] as $groupLabel => $keys) {
            $cards .= '<p class="mb-2 text-xs font-medium text-gx-muted">' . V::e($groupLabel) . '</p><div class="mb-5 grid gap-3 ' . (count($keys) === 3 ? 'md:grid-cols-3' : 'md:grid-cols-2') . '">';
            foreach ($keys as $k) {
                [$label, , $desc, $icon] = Catalog::CATEGORIES[$k];
                $n = count(Catalog::products($k, true));
                $cards .= '<a class="gx-choice' . ($k === $cat ? ' is-active' : '') . '" href="' . V::e(Http::url('/admin/customers/assign', $keep + ['cat' => $k])) . '">' .
                    '<div class="mb-1 flex items-center gap-2 font-semibold text-gx-ink">' . V::icon($icon, 'h-5 w-5 text-gx-green') . V::e($label) . '<span class="ml-auto text-xs font-normal text-gx-muted">' . $n . ' product(s)</span></div>' .
                    '<p class="text-xs leading-relaxed text-gx-muted">' . V::e($desc) . '</p></a>';
            }
            $cards .= '</div>';
        }
        $body = $who . '<h2 class="mb-3 text-sm font-semibold text-gx-ink">1. Product category</h2>' . $cards;

        if ($cat !== '') {
            $isServer = !Catalog::isDeviceCategory($cat);
            $tabs = V::tabs('/admin/customers/assign', 'mode', ['paid' => $isServer ? 'Subscription (paid)' : 'Paid license', 'trial' => 'Trial'], $mode, $keep + ['cat' => $cat]);
            $customerField = $c ? '<input type="hidden" name="customer_id" value="' . (int) $c['id'] . '">' : self::customerPicker();
            $body .= '<h2 class="mb-3 text-sm font-semibold text-gx-ink">2. What to issue</h2>' . $tabs;
            if ($mode === 'trial' && !Auth::can($u, 'trials.manage')) {
                $body .= '<p class="gx-note">Your role cannot issue trials.</p>';
            } elseif ($isServer) {
                $body .= self::assignServerForm($cat, $mode, $customerField);
            } else {
                $body .= self::assignDeviceForm($cat, $mode, $customerField, $c, $u);
            }
        }
        echo V::page('Assign a product', $body, $u, $c ? '' : 'Choose the category, then the customer and what to issue. New customer? ' . V::link('/admin/customers/edit', [], 'Add them first') . '.');
    }

    private static function customerPicker(): string
    {
        $customers = ['' => '— choose a customer —'];
        foreach (Db::all('SELECT id, name, pharmacy_name, mobile FROM customers ORDER BY name LIMIT 2000') as $r) {
            $customers[$r['id']] = $r['name'] . ' — ' . $r['pharmacy_name'] . ($r['mobile'] ? ' (' . $r['mobile'] . ')' : '');
        }

        return V::select('customer_id', 'Customer', $customers, '', '', ['required' => true]);
    }

    private static function noProducts(string $cat): string
    {
        return '<div class="gx-note">No active ' . V::e(Catalog::label($cat)) . ' products yet. ' . V::link('/admin/products/edit', ['cat' => $cat], 'Register one') . '.</div>';
    }

    /** Excel, Desktop or Android: a lifetime / fixed-period license or a trial, activated per device. */
    private static function assignDeviceForm(string $cat, string $mode, string $customerField, ?array $c, array $u): string
    {
        $products = [];
        foreach (Catalog::products($cat, true) as $p) {
            $products[$p['id']] = $p['name'] . ' (' . $p['code'] . ')';
        }
        if (!$products) {
            return self::noProducts($cat);
        }
        $noun = Catalog::deviceNoun($cat);
        $nouns = Catalog::deviceNoun($cat, true);
        $ending = match ($cat) {
            Catalog::EXCEL => 'the workbook becomes read-only (data stays safe)',
            Catalog::ANDROID => 'the app stops unlocking paid features until it is renewed',
            default => 'the software stops unlocking paid features until it is renewed',
        };
        $f = '<input type="hidden" name="type" value="' . ($mode === 'trial' ? 'trial' : 'paid') . '">' . $customerField . '<div class="grid gap-4 md:grid-cols-3">' . V::select('product_id', 'Product', $products);
        if ($mode === 'trial') {
            $f .= V::select('trial_minutes', 'Trial length', [1440 => '24 hours (standard)', 4320 => '72 hours (extended)', 10080 => '7 days (special)'], '1440', 'Only lengths enabled on the product are accepted.') . '</div>' .
                V::textarea('override_reason', 'Reason for a second trial (leave blank normally)', '', false, 'Each customer (same mobile or e-mail) gets one trial per product.') .
                '<p class="gx-hint">The trial clock starts at first activation and allows one ' . $noun . '. Confirm the customer\'s identity by phone or e-mail first.</p>';
        } else {
            $maxAllowed = Auth::can($u, 'licenses.policy') ? 10 : 3;
            $f .= V::select('period', 'License period', self::periodOptions(), 'lifetime') .
                V::input('max_devices', ucfirst($nouns) . ' allowed (1-' . $maxAllowed . ')', '3', 'number', ['min' => '1', 'max' => (string) $maxAllowed]) .
                V::input('purchase_date', 'Purchase date', date('Y-m-d'), 'date') .
                V::input('purchase_ref', 'Order / payment reference *', (string) ($c['purchase_ref'] ?? ''), 'text', ['required' => true]) . '</div>' .
                '<p class="gx-hint">A fixed period (1–24 months) starts at first activation. When it ends ' . $ending . '; renew it from the license page.</p>';
        }
        $f .= V::textarea('notes', 'Admin notes') . V::button($mode === 'trial' ? 'Create trial key' : 'Create license key');

        return V::card(V::form('/admin/licenses/create', $f));
    }

    private static function assignServerForm(string $cat, string $mode, string $customerField): string
    {
        $plans = [];
        foreach (Catalog::products($cat, true) as $p) {
            foreach (Subscriptions::plans((int) $p['id']) as $pl) {
                $plans[$p['name']][$pl['id']] = $pl['name'] . ' — every ' . $pl['billing_months'] . ' mo · ' . (int) $pl['max_installations'] . ' install(s)' . ($mode === 'trial' ? ' · ' . (int) $pl['trial_days'] . '-day trial' : '');
            }
        }
        if (!$plans) {
            return Catalog::products($cat, true) ? '<div class="gx-note">These products have no active plans yet. ' . V::link('/admin/plans', ['cat' => $cat], 'Add a plan') . ' first.</div>' : self::noProducts($cat);
        }
        $f = '<input type="hidden" name="type" value="' . ($mode === 'trial' ? 'trial' : 'subscription') . '"><input type="hidden" name="hosting" value="' . V::e($cat) . '">' . $customerField .
            '<div class="grid gap-4 md:grid-cols-2">' . V::select('plan_id', 'Product and plan', $plans, '', $mode === 'trial' ? 'A trial unlocks this plan\'s features for its trial days.' : 'The plan sets the limits, modules and billing period.');
        if ($mode === 'trial') {
            $f .= V::input('override_reason', 'Reason for a second trial (leave blank normally)', '', 'text', [], 'One trial per business (same mobile or e-mail).') . '</div>';
        } else {
            $f .= V::input('months', 'First paid period (months)', '12', 'number', ['min' => 0, 'max' => 60], '0 = create the key now and record the payment later.') .
                V::input('purchase_ref', 'Order / payment reference', '', 'text', [], 'Required when the first period is more than 0 months.') . '</div>';
        }
        $f .= V::textarea('notes', 'Admin notes') .
            '<p class="gx-hint">' . ($cat === Catalog::CLOUD ? 'Runs on GeckoX\'s managed cloud.' : 'The customer installs it on their own server and activates it with this key.') . ' The key is shown once after you create it.</p>' .
            V::button($mode === 'trial' ? 'Create trial key' : 'Create subscription');

        return V::card(V::form('/admin/subscriptions/create', $f));
    }

    /** Old "New License / New Trial" links now open the single assign flow. */
    private static function legacyNew(string $mode): void
    {
        Auth::require('licenses.create');
        $q = ['cat' => Catalog::EXCEL, 'mode' => $mode];
        if (Http::int('customer_id')) {
            $q = ['customer_id' => Http::int('customer_id')] + $q;
        }
        Http::redirect('/admin/customers/assign', $q);
    }

    /** Red "danger zone" card: reason + type DELETE to confirm. */
    private static function dangerCard(string $action, int $id, string $button, string $html, string $extra = ''): string
    {
        return '<section class="mb-6 rounded-xl border border-red-200 bg-white p-5"><h2 class="mb-2 flex items-center gap-2 text-base font-semibold text-gx-danger">' . V::icon('trash') . 'Danger zone</h2>' .
            '<p class="mb-4 text-sm text-gx-muted">' . $html . '</p>' .
            V::form($action, '<input type="hidden" name="id" value="' . $id . '">' . $extra . '<div class="grid gap-3 md:grid-cols-3">' .
                V::input('reason', 'Reason (recorded)', '', 'text', ['required' => true]) . V::input('confirm', 'Type DELETE to confirm', '', 'text', ['required' => true, 'autocomplete' => 'off']) .
                '<div class="self-end">' . V::button($button, 'danger') . '</div></div>', 'space-y-3') . '</section>';
    }

    private static function confirmDelete(): string
    {
        if (Http::post('confirm') !== 'DELETE') {
            throw new ApiError('VALIDATION', 'Type DELETE (in capital letters) to confirm a permanent deletion.');
        }
        $reason = Http::post('reason');
        if (mb_strlen($reason) < 3) {
            throw new ApiError('VALIDATION', 'Enter a reason (it is recorded in the history).');
        }
        return $reason;
    }

    private static function customerDelete(): void
    {
        $u = Auth::require('records.delete');
        $reason = self::confirmDelete();
        $id = Http::int('id');
        $name = (string) Db::val('SELECT pharmacy_name FROM customers WHERE id = ?', [$id]);
        $n = LicenseService::deleteCustomer($id, (int) $u['id'], $reason);
        Util::security('warning', 'admin.customer_deleted', ['customer' => $id, 'licenses' => $n], (int) $u['id']);
        Http::flash('Customer "' . $name . '" and ' . $n . ' license(s) deleted permanently.');
        Http::redirect('/admin/customers');
    }

    /** Find a customer by ID, e-mail or mobile number (for moving a license). */
    private static function findCustomer(string $q): ?array
    {
        $q = trim($q);
        if ($q === '') {
            return null;
        }
        if (ctype_digit($q) && strlen($q) <= 8 && ($c = Db::one('SELECT * FROM customers WHERE id = ?', [(int) $q]))) {
            return $c;
        }
        if (str_contains($q, '@')) {
            return Db::one('SELECT * FROM customers WHERE email_norm = ? ORDER BY id LIMIT 1', [Util::normEmail($q)]);
        }
        $m = Util::normMobile($q);
        return $m ? Db::one('SELECT * FROM customers WHERE mobile_norm = ? ORDER BY id LIMIT 1', [$m]) : null;
    }

    // ================================================================== CSV export
    private static function export(): void
    {
        $u = Auth::require('export');
        $what = Http::get('what') === 'customers' ? 'customers' : 'licenses';
        $cell = static fn($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;     // no spreadsheet formula injection
        Util::security('info', 'admin.export', ['what' => $what], (int) $u['id']);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="geckox-' . $what . '-' . gmdate('Ymd') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        if ($what === 'customers') {
            fputcsv($out, ['Customer ID', 'Name', 'Business', 'Mobile', 'E-mail', 'District', 'Address', 'Purchase ref', 'Paid licenses', 'Trials', 'Added', 'Notes']);
            foreach (Db::all("SELECT c.*, (SELECT COUNT(*) FROM licenses l WHERE l.customer_id = c.id AND l.type <> 'trial') AS lic,
                (SELECT COUNT(*) FROM licenses l WHERE l.customer_id = c.id AND l.type = 'trial') AS tri FROM customers c ORDER BY c.id") as $c) {
                fputcsv($out, array_map($cell, [$c['id'], $c['name'], $c['pharmacy_name'], $c['mobile'], $c['email'], $c['district'], $c['address'], $c['purchase_ref'],
                    $c['lic'], $c['tri'], Util::dt($c['created_at']), $c['notes']]));
            }
        } else {
            fputcsv($out, ['License ID', 'Key ends', 'Type', 'Period / plan', 'Status', 'Customer', 'Business', 'Mobile', 'E-mail', 'Product', 'Category', 'Devices used', 'Device limit',
                'Created', 'First activation', 'Ends', 'Last verified', 'Purchase ref']);
            foreach (Db::all('SELECT l.*, c.name AS cname, c.pharmacy_name, c.mobile, c.email, c.purchase_ref, p.code, p.kind, ' . (Catalog::ready() ? 'p.hosting AS product_hosting' : 'NULL AS product_hosting') . ', pl.name AS plan_name,
                (SELECT COUNT(*) FROM devices d WHERE d.license_id = l.id AND d.status = \'active\') AS used FROM licenses l JOIN customers c ON c.id = l.customer_id JOIN products p ON p.id = l.product_id LEFT JOIN plans pl ON pl.id = l.plan_id ORDER BY l.id') as $l) {
                $ends = $l['type'] === 'trial' ? (int) $l['trial_expires_at'] : (int) $l['expires_at'];
                $cat = Catalog::label(Catalog::licenseCategory($l, ['kind' => $l['kind'], 'hosting' => $l['product_hosting']]));
                fputcsv($out, array_map($cell, [$l['public_id'], $l['key_hint'], $l['type'] === 'term' ? 'fixed period' : $l['type'], $l['plan_name'] ?? LicenseService::periodLabel($l), $l['status'], $l['cname'], $l['pharmacy_name'],
                    $l['mobile'], $l['email'], $l['code'], $cat, $l['used'], $l['max_devices'], Util::dt($l['created_at']), Util::dt($l['activated_at']), $ends ? Util::dt($ends) : '',
                    Util::dt($l['last_verified_at']), $l['purchase_ref']]));
            }
        }
        fclose($out);
    }

    private static function exportLink(array $u, string $what): string
    {
        return Auth::can($u, 'export') ? V::btnLink('/admin/export', ['what' => $what], 'Export CSV', 'secondary', 'download') : '';
    }

    private static function btnLink(string $path, array $q, string $text, string $kind = 'primary'): string
    {
        return V::btnLink($path, $q, $text, $kind);
    }

    // ================================================================== products
    private static function products(): void
    {
        $u = Auth::require('view');
        $cat = Catalog::valid(Http::get('cat')) ? Http::get('cat') : '';
        $canEdit = Auth::can($u, 'products.edit');
        $all = Catalog::products();
        $tabsOpt = ['' => 'All <span class="text-xs text-gx-muted">' . count($all) . '</span>'];
        foreach (Catalog::CATEGORIES as $k => [$label]) {
            $tabsOpt[$k] = V::e($label) . ' <span class="text-xs text-gx-muted">' . count(Catalog::products($k)) . '</span>';
        }
        $rows = [];
        $modals = '';
        foreach (Catalog::products($cat ?: null) as $p) {
            $inUse = Catalog::licenseCount((int) $p['id']);
            $isServer = Catalog::isServer($p);
            if ($isServer) {
                $plans = Subscriptions::plans((int) $p['id'], false);
                $sold = count($plans) . ' plan(s) · subscription or trial';
            } else {
                $sold = 'Lifetime or fixed period · ' . (int) $p['default_max_devices'] . ' ' . Catalog::deviceNoun(Catalog::platform($p), true) . ' by default · trials: ' .
                    implode(', ', array_map([self::class, 'duration'], array_map('intval', explode(',', $p['trial_options']))));
            }
            $actions = '';
            if ($canEdit) {
                $actions .= V::btnLink('/admin/products/edit', ['id' => $p['id']], 'Edit', 'secondary gx-btn-sm');
            }
            if ($isServer) {
                $actions .= V::btnLink('/admin/plans', ['product_id' => $p['id']], 'Plans', 'secondary gx-btn-sm');
            }
            if ($canEdit) {
                if ($inUse > 0) {
                    $actions .= '<span class="gx-btn gx-btn-sm gx-btn-danger-outline is-disabled" title="In use by ' . $inUse . ' license(s). Set it to Retired instead.">' . V::icon('trash', 'h-3.5 w-3.5') . 'Delete</span>';
                } else {
                    $planNote = $isServer && $plans ? ' Its <b>' . count($plans) . '</b> plan(s) are removed with it.' : '';
                    [$link, $modal] = V::confirmModal('product-' . $p['id'], 'Delete', 'Delete ' . $p['name'] . '?',
                        'This permanently removes the product <b>' . V::e($p['name']) . '</b> (' . V::e($p['code']) . ').' . $planNote . ' No licenses use it, so no customer is affected. This cannot be undone.',
                        V::form('/admin/products/delete', '<input type="hidden" name="id" value="' . (int) $p['id'] . '"><input type="hidden" name="cat" value="' . V::e($cat) . '">' .
                            '<div class="flex justify-end gap-2">' . V::modalCancel() . V::button('Delete product', 'danger') . '</div>', ''));
                    $actions .= $link;
                    $modals .= $modal;
                }
            }
            $usage = $inUse > 0 ? V::link($isServer ? '/admin/subscriptions' : '/admin/licenses', ['product_id' => $p['id']], $inUse . ' license(s)') : '<span class="text-gx-muted">not used</span>';
            $rows[] = ['<div class="font-semibold">' . V::e($p['name']) . '</div><div class="text-xs text-gx-muted">' . V::e($p['code']) . ' · key prefix ' . V::e($p['key_prefix']) . ' · v' . V::e($p['version']) . '</div>',
                V::productCategories($p), V::badge($p['status']), '<span class="text-xs text-gx-muted">' . V::e($sold) . '</span>',
                '<div>' . V::e(Catalog::policyName($p)) . '</div><div class="text-xs text-gx-muted">revision ' . (int) $p['policy_version'] . '</div>', $usage,
                '<div class="flex justify-end gap-1.5">' . $actions . '</div>'];
        }
        $head = '';
        if ($canEdit) {
            $head .= V::btnLink('/admin/products/edit', $cat ? ['cat' => $cat] : [], 'Register product', 'primary', 'plus');
        }
        if (Catalog::isDeviceCategory($cat)) {
            $head = V::btnLink('/admin/licenses', ['cat' => $cat], 'Licenses', 'secondary', 'key') . V::btnLink('/admin/trials', ['cat' => $cat], 'Trials', 'secondary', 'clock') . $head;
        } elseif ($cat !== '') {
            $head = V::btnLink('/admin/subscriptions', ['cat' => $cat], 'Subscriptions', 'secondary', 'refresh') . V::btnLink('/admin/plans', ['cat' => $cat], 'Plans', 'secondary', 'layers') . $head;
        }
        $title = $cat ? Catalog::label($cat) . ' Products' : 'All Products';
        $lead = $cat ? V::e(Catalog::describe($cat)) : 'Every GeckoX product in one list. Device-based products (Excel, Desktop, Android) are sold as licenses activated per device; server-based products (Cloud Server or Self-Hosted) are sold as plan subscriptions.';
        $body = V::tabs('/admin/products', 'cat', $tabsOpt, $cat) .
            V::card(V::table(['Product', 'Category', 'Status', 'How it is sold', 'Policy', 'In use', ''], $rows, 'No products in this category yet.') .
                '<p class="mt-4 text-xs text-gx-muted"><b>Policy</b> = the default rules new licenses get (devices, offline grace, trials, updates). Changing a default records a new revision for future licenses; issued licenses keep the one they were issued with. ' .
                'A product can be deleted only while no license uses it; otherwise set it to <b>Retired</b>.</p>', $cat ? Catalog::label($cat) : 'Products', $head) . $modals;
        echo V::page($title, $body, $u, $lead);
    }

    public static function duration(int $minutes): string
    {
        return $minutes % 1440 === 0 ? ($minutes / 1440) . ($minutes === 1440 ? ' day' : ' days') : round($minutes / 60) . ' hours';
    }

    private static function productForm(): void
    {
        $u = Auth::require('products.edit');
        $p = Http::int('id') ? Db::one('SELECT * FROM products WHERE id = ?', [Http::int('id')]) : null;
        $requested = Http::get('cat');
        if (!$p && !Catalog::valid($requested) && $requested !== 'both') {
            // Step 1 for a new product: choose the category.
            $cards = '<div class="grid gap-3 md:grid-cols-2 xl:grid-cols-4">';
            $cards = '';
            $groups = ['Device-based · activated per device (API v1)' => Catalog::DEVICE, 'Server-based · plan subscriptions (API v2)' => [...Catalog::SERVER, 'both']];
            foreach ($groups as $groupLabel => $keys) {
                $cards .= '<p class="mb-2 text-xs font-medium text-gx-muted">' . V::e($groupLabel) . '</p><div class="mb-5 grid gap-3 md:grid-cols-3">';
                foreach ($keys as $k) {
                    [$label, , $desc, $icon] = $k === 'both' ? ['Cloud + Self-Hosted', '', 'A server product offered both ways. Each customer\'s subscription records where they run it.', 'layers'] : Catalog::CATEGORIES[$k];
                    $cards .= '<a class="gx-choice" href="' . V::e(Http::url('/admin/products/edit', ['cat' => $k])) . '"><div class="mb-1 flex items-center gap-2 font-semibold">' . V::icon($icon, 'h-5 w-5 text-gx-green') . V::e($label) . '</div>' .
                        '<p class="text-xs leading-relaxed text-gx-muted">' . V::e($desc) . '</p></a>';
                }
                $cards .= '</div>';
            }
            echo V::page('Register product', V::card($cards, 'What kind of product is it?'), $u, 'Step 1 of 2: the category decides how the product is licensed. A device-based product cannot become server-based later (or the other way round).');

            return;
        }
        $isServer = $p ? Catalog::isServer($p) : !Catalog::isDeviceCategory($requested);
        $p ??= ['id' => 0, 'code' => '', 'key_prefix' => '', 'name' => '', 'description' => '', 'version' => '1.0.0', 'status' => 'active',
            'default_max_devices' => $isServer ? 1 : 3, 'default_offline_days' => $isServer ? 14 : 30, 'trial_options' => $isServer ? '20160' : '1440,4320,10080',
            'trial_default_minutes' => $isServer ? 20160 : 1440, 'trial_max_devices' => 1, 'update_entitlement_months' => 12,
            'kind' => $isServer ? 'installation' : 'device', 'hosting' => $isServer ? $requested : null, 'platform' => $isServer ? null : $requested, 'download_url' => '', 'min_version' => '', 'release_notes_url' => '', 'renew_url_template' => '', 'download_path' => ''];
        $hosting = Catalog::hosting($p);

        // Category
        $platform = Catalog::platform($p);
        if (!$isServer) {
            if (Catalog::platformsReady()) {
                $catField = '<fieldset><legend class="gx-label">What it is</legend><div class="grid gap-3 md:grid-cols-3">';
                foreach (Catalog::DEVICE as $k) {
                    $catField .= '<label class="gx-choice flex cursor-pointer items-start gap-3"><input class="gx-check mt-0.5" type="radio" name="platform" value="' . $k . '"' . ($platform === $k ? ' checked' : '') . '>' .
                        '<span><span class="flex items-center gap-1.5 text-sm font-semibold">' . V::icon(Catalog::icon($k), 'h-4 w-4 text-gx-green') . V::e(Catalog::label($k)) . '</span><span class="text-xs text-gx-muted">' . V::e(Catalog::describe($k)) . '</span></span></label>';
                }
                $catField .= '</div><span class="gx-help">Device-based product (API v1): every license is activated per ' . V::e(Catalog::deviceNoun($platform)) . '. You can switch between Excel, Desktop and Android; it only changes where the product is listed.</span></fieldset>';
            } else {
                $catField = '<div class="gx-note flex items-center gap-2">' . V::category(Catalog::EXCEL) . '<span>Run Database Updates to also use Desktop Software and Android App.</span></div>';
            }
        } else {
            $catField = '<fieldset><legend class="gx-label">Where it runs</legend><div class="grid gap-3 md:grid-cols-3">';
            foreach (Catalog::HOSTING as $k => $label) {
                $catField .= '<label class="gx-choice flex cursor-pointer items-start gap-3"><input class="gx-check mt-0.5" type="radio" name="hosting" value="' . $k . '"' . ($hosting === $k ? ' checked' : '') . '>' .
                    '<span><span class="block text-sm font-semibold">' . V::e($label) . '</span><span class="text-xs text-gx-muted">' . V::e($k === 'both' ? 'Listed under both menus.' : Catalog::describe($k)) . '</span></span></label>';
            }
            $catField .= '</div><span class="gx-help">Server-based product (API v2). You can switch between Cloud Server and Self-Hosted at any time; existing subscriptions keep their own setting.</span></fieldset>';
        }

        $basics = '<div class="grid gap-4 md:grid-cols-3">' .
            V::input('name', 'Product name', (string) $p['name'], 'text', ['required' => true]) .
            V::input('code', 'Product code', (string) $p['code'], 'text', $p['id'] ? ['readonly' => true] : ['required' => true, 'pattern' => $isServer ? '[A-Za-z0-9-]{2,16}' : '[A-Z0-9]{2,16}'], $p['id'] ? 'Fixed after creation.' : 'Built into the app; cannot change later.') .
            V::input('key_prefix', 'License key prefix', (string) $p['key_prefix'], 'text', $p['id'] ? ['readonly' => true] : ['required' => true, 'pattern' => '[A-Z0-9]{2,8}'], 'Start of every key, e.g. PHM.') .
            V::input('version', 'Current version', (string) $p['version']) .
            V::select('status', 'Status', ['active' => 'Active (can be sold)', 'retired' => 'Retired (existing licenses keep working)'], (string) $p['status']) . '</div>';

        if ($isServer) {
            // Server products take their limits from Plans; keep the product-level values unchanged.
            $policy = '<p class="gx-hint">Installations, limits, modules, offline tolerance, grace and trial length are set per plan. ' .
                ($p['id'] ? V::link('/admin/plans', ['product_id' => $p['id']], 'Manage this product\'s plans') : 'Add plans after saving the product.') . '</p>';
            foreach (['default_max_devices', 'default_offline_days', 'update_entitlement_months', 'trial_max_devices', 'trial_default_minutes'] as $k) {
                $policy .= '<input type="hidden" name="' . $k . '" value="' . V::e((string) $p[$k]) . '">';
            }
            foreach (array_map('intval', explode(',', (string) $p['trial_options'])) as $m) {
                $policy .= '<input type="hidden" name="trial_opt[]" value="' . $m . '">';
            }
            $server = '<div class="grid gap-4 md:grid-cols-2">' .
                V::input('min_version', 'Minimum supported version', (string) ($p['min_version'] ?? ''), 'text', [], 'Optional. Older installations are asked to update.') .
                V::input('release_notes_url', 'Release notes link', (string) ($p['release_notes_url'] ?? ''), 'url', [], 'Optional, https://') .
                V::input('renew_url_template', 'Renew / upgrade link', (string) ($p['renew_url_template'] ?? ''), 'url', [], 'Optional. {license_id} is replaced with the license.') .
                V::input('download_path', 'Update file name', (string) ($p['download_path'] ?? ''), 'text', [], 'Optional. File in storage/releases/<product code>/.') . '</div>';
        } else {
            $durations = self::trialDurations('device');
            $opts = array_map('intval', explode(',', (string) $p['trial_options']));
            $checks = '';
            foreach ($durations as $m => $l) {
                $checks .= '<label class="flex items-center gap-2"><input class="gx-check" type="checkbox" name="trial_opt[]" value="' . $m . '"' . (in_array($m, $opts, true) ? ' checked' : '') . '> ' . $l . '</label>';
            }
            $policy = '<div class="grid gap-4 md:grid-cols-3">' .
                V::input('default_max_devices', 'Devices per license', (string) $p['default_max_devices'], 'number', ['min' => '1', 'max' => '10'], 'Default for new paid licenses (1–10).') .
                V::input('default_offline_days', 'Offline grace (days)', (string) $p['default_offline_days'], 'number', ['min' => '0', 'max' => '365'], 'How long it works without an online check.') .
                V::input('update_entitlement_months', 'Free updates (months)', (string) $p['update_entitlement_months'], 'number', ['min' => '0', 'max' => '240']) .
                V::input('trial_max_devices', 'Devices per trial', (string) $p['trial_max_devices'], 'number', ['min' => '1', 'max' => '3']) .
                '<fieldset><legend class="gx-label">Trial lengths offered</legend><div class="flex flex-wrap gap-4 pt-2 text-sm">' . $checks . '</div></fieldset>' .
                V::select('trial_default_minutes', 'Default trial length', $durations, (string) $p['trial_default_minutes']) . '</div>';
            $server = Catalog::platformsReady() ? V::input('download_url', 'Download link (optional)', (string) ($p['download_url'] ?? ''), 'url', [],
                $platform === Catalog::ANDROID ? 'APK or Google Play link. Shown next to new keys so you can send it with the key. https://' : 'Installer or workbook download. Shown next to new keys so you can send it with the key. https://') : '';
        }
        $f = '<input type="hidden" name="id" value="' . (int) $p['id'] . '"><input type="hidden" name="cat" value="' . V::e($isServer ? (string) $hosting : (string) $platform) . '">' .
            '<h3 class="text-sm font-semibold text-gx-green">Category</h3>' . $catField .
            '<h3 class="pt-2 text-sm font-semibold text-gx-green">Basics</h3>' . $basics .
            '<h3 class="pt-2 text-sm font-semibold text-gx-green">License defaults · ' . V::e($isServer ? 'Server Policy' : Catalog::policyName($p)) . '</h3>' . $policy .
            ($server !== '' ? '<h3 class="pt-2 text-sm font-semibold text-gx-green">' . ($isServer ? 'Updates' : 'Download') . '</h3>' . $server : '') .
            V::textarea('description', 'Description', (string) $p['description']) .
            '<div class="flex gap-2">' . V::button('Save product') . V::btnLink('/admin/products', $isServer ? [] : ['cat' => (string) $platform], 'Cancel', 'secondary') . '</div>';
        echo V::page($p['id'] ? 'Edit product: ' . $p['name'] : 'Register product', V::card(V::form('/admin/products/save', $f, 'space-y-4')), $u);
    }

    /** Trial lengths offered per product kind (server-installed products add 14 days). */
    private static function trialDurations(string $kind): array
    {
        $d = [1440 => '24 hours', 4320 => '72 hours', 10080 => '7 days'];

        return $kind === 'installation' ? $d + [20160 => '14 days'] : $d;
    }

    private static function productSave(): void
    {
        $u = Auth::require('products.edit');
        $id = Http::int('id');
        $prev = $id ? (Db::one('SELECT * FROM products WHERE id = ?', [$id]) ?? throw new ApiError('NOT_FOUND', 'Product not found', 404)) : null;
        $cat = Http::post('cat');
        $kind = $prev ? (string) (($prev['kind'] ?? null) ?: 'device') : (Catalog::isDeviceCategory($cat) ? 'device' : 'installation');
        $platform = null;
        if ($kind === 'device') {
            $pl = Http::post('platform') ?: $cat;
            $platform = Catalog::isDeviceCategory($pl) ? $pl : Catalog::EXCEL;
        }
        $hosting = null;
        if ($kind === 'installation') {
            $h = Http::post('hosting') ?: $cat;
            $hosting = array_key_exists($h, Catalog::HOSTING) ? $h : Catalog::SELF_HOSTED;
        }
        $opts = array_values(array_intersect(array_keys(self::trialDurations($kind)), array_map('intval', (array) ($_POST['trial_opt'] ?? []))));
        if (!$opts) {
            throw new ApiError('VALIDATION', 'Enable at least one trial length.');
        }
        $def = (int) Http::post('trial_default_minutes');
        if (!in_array($def, $opts, true)) {
            throw new ApiError('VALIDATION', 'The default trial length must be one of the enabled lengths.');
        }
        $row = ['name' => Http::post('name'), 'description' => Http::post('description') ?: null, 'version' => Http::post('version') ?: '1.0.0',
            'status' => Http::post('status') === 'retired' ? 'retired' : 'active',
            'default_max_devices' => max(1, min(10, (int) Http::post('default_max_devices'))), 'default_offline_days' => max(0, min(365, (int) Http::post('default_offline_days'))),
            'update_entitlement_months' => max(0, min(240, (int) Http::post('update_entitlement_months'))), 'trial_max_devices' => max(1, min(3, (int) Http::post('trial_max_devices'))),
            'trial_options' => implode(',', $opts), 'trial_default_minutes' => $def, 'updated_at' => Util::now(),
            'min_version' => Http::post('min_version') ?: null, 'release_notes_url' => Http::post('release_notes_url') ?: null,
            'renew_url_template' => Http::post('renew_url_template') ?: null, 'download_path' => basename((string) Http::post('download_path')) ?: null];
        if ($kind === 'device') {                       // server-only fields are not on the Excel form: keep what is stored
            foreach (['min_version', 'release_notes_url', 'renew_url_template', 'download_path'] as $k) {
                $row[$k] = $prev[$k] ?? null;
            }
        }
        if (Catalog::ready()) {
            $row['hosting'] = $hosting;
        }
        if (Catalog::platformsReady()) {
            $row['platform'] = $platform;
            $row['download_url'] = $kind === 'device' ? (Http::post('download_url') ?: null) : ($prev['download_url'] ?? null);
            if ($row['download_url'] !== null && !preg_match('#^https://#i', (string) $row['download_url'])) {
                throw new ApiError('VALIDATION', 'The download link must start with https://.');
            }
        }
        // Until Admin → Database Updates has run, the v2 columns do not exist yet: save the v1 fields only.
        $hasV2 = !in_array('2026_11_10_001_products_release_info', Migrator::pending(), true);
        if (!$hasV2) {
            unset($row['min_version'], $row['release_notes_url'], $row['renew_url_template'], $row['download_path']);
        }
        foreach (array_intersect(['release_notes_url', 'renew_url_template'], array_keys($row)) as $urlField) {
            if ($row[$urlField] !== null && !preg_match('#^https://#i', (string) $row[$urlField])) {
                throw new ApiError('VALIDATION', 'Links must start with https://.');
            }
        }
        if ($row['name'] === '') {
            throw new ApiError('VALIDATION', 'Product name is required.');
        }
        if ($prev) {
            $policyFields = ['default_max_devices', 'default_offline_days', 'update_entitlement_months', 'trial_options', 'trial_max_devices'];
            if (array_filter($policyFields, fn($f) => (string) $prev[$f] !== (string) $row[$f])) {
                $row['policy_version'] = (int) $prev['policy_version'] + 1;
            }
            Db::update('products', $row, 'id = ?', [$id]);
            Util::event('admin', (string) $u['id'], null, null, 'product.updated', ['product' => $prev['code'], 'policy_version' => $row['policy_version'] ?? $prev['policy_version'], 'hosting' => $hosting, 'platform' => $platform]);
        } else {
            $code = Http::post('code');
            $code = $kind === 'device' ? strtoupper($code) : $code;
            $prefix = strtoupper(Http::post('key_prefix'));
            if (!preg_match($kind === 'device' ? '/^[A-Z0-9]{2,16}$/' : '/^[A-Za-z0-9-]{2,16}$/', $code) || !preg_match('/^[A-Z0-9]{2,8}$/', $prefix)) {
                throw new ApiError('VALIDATION', 'Code and key prefix: letters and digits only (2–16 and 2–8 characters).');
            }
            if (Db::one('SELECT id FROM products WHERE code = ?', [$code])) {
                throw new ApiError('VALIDATION', 'Another product already uses the code ' . $code . '.');
            }
            $id = Db::insert('products', $row + ['code' => $code, 'key_prefix' => $prefix, 'policy_version' => 1, 'created_at' => Util::now()] + ($hasV2 ? ['kind' => $kind] : []));
            Util::event('admin', (string) $u['id'], null, null, 'product.created', ['product' => $code, 'kind' => $kind, 'hosting' => $hosting, 'platform' => $platform]);
        }
        Http::flash('Product saved.');
        if (!$prev && $kind === 'installation') {
            Http::flash('Product saved. Next, add at least one plan so it can be sold.');
            Http::redirect('/admin/plans/edit', ['product_id' => $id]);
        }
        Http::redirect('/admin/products', ['cat' => $kind === 'device' ? (string) $platform : ($hosting === 'cloud' ? Catalog::CLOUD : Catalog::SELF_HOSTED)]);
    }

    /** Remove a product that was added by mistake. Only while no license uses it; its (unused) plans go with it. */
    private static function productDelete(): void
    {
        $u = Auth::require('products.edit');
        $p = Catalog::find(Http::int('id')) ?? throw new ApiError('NOT_FOUND', 'Product not found', 404);
        $n = Catalog::licenseCount((int) $p['id']);
        if ($n > 0) {
            throw new ApiError('VALIDATION', $p['name'] . ' is used by ' . $n . ' license(s) and cannot be deleted. Set its status to Retired instead.');
        }
        $plans = Db::all('SELECT code FROM plans WHERE product_id = ?', [(int) $p['id']]);
        Db::tx(function () use ($p) {
            Db::q('DELETE FROM plans WHERE product_id = ?', [(int) $p['id']]);
            Db::q('DELETE FROM products WHERE id = ?', [(int) $p['id']]);
        });
        Util::event('admin', (string) $u['id'], null, null, 'product.deleted', ['product' => $p['code'], 'name' => $p['name'], 'plans_deleted' => array_column($plans, 'code')]);
        Util::security('warning', 'admin.product_deleted', ['product' => $p['code']], (int) $u['id']);
        Http::flash('Product "' . $p['name'] . '" deleted' . ($plans ? ' with ' . count($plans) . ' plan(s)' : '') . '.');
        $cat = Http::post('cat');
        Http::redirect('/admin/products', Catalog::valid($cat) ? ['cat' => $cat] : []);
    }

    // ================================================================== licenses & trials
    /** Device-based paid licenses (Excel, Desktop, Android; lifetime and fixed period). Server products are under Subscriptions. */
    private static function licenses(): void
    {
        $u = Auth::require('view');
        $cat = Catalog::isDeviceCategory(Http::get('cat')) ? Http::get('cat') : '';
        [$rows, $pager, $filters] = self::licenseList('paid', '/admin/licenses');
        $head = self::exportLink($u, 'licenses') . (Auth::can($u, 'licenses.create') ? V::btnLink('/admin/customers/assign', ['cat' => $cat ?: Catalog::EXCEL], 'Issue license', 'primary', 'plus') : '');
        $tabs = ['' => 'All device-based'];
        foreach (Catalog::DEVICE as $k) {
            $tabs[$k] = V::e(Catalog::label($k));
        }
        echo V::page('Licenses', V::tabs('/admin/licenses', 'cat', $tabs, $cat) .
            V::card($filters . V::table(['License', 'Key ends', 'Customer', 'Product', 'Type', 'Period', 'Status', 'Devices', 'Ends', 'Last verified'], $rows, 'No licenses match.') . $pager, $cat ? Catalog::label($cat) . ' licenses' : 'Device-based licenses', $head), $u,
            'Lifetime and fixed-period licenses for Excel, Desktop and Android products, activated per device. Server products (Cloud Server, Self-Hosted) are sold as ' . V::link('/admin/subscriptions', [], 'Subscriptions') . '.');
    }

    /** Product filter options from the shared catalog. */
    private static function productFilter(?string $cat, string $selected): string
    {
        $opts = ['' => 'All products'];
        foreach (Catalog::grouped($cat ?: null, false) as $group => $items) {
            $opts[$group] = $items;
        }

        return V::select('product_id', 'Product', $opts, $selected);
    }

    private static function licenseList(string $type, string $path): array
    {
        $q = Http::get('q');
        $status = Http::get('status');
        $page = max(1, (int) Http::get('page', '1'));
        $kind = Http::get('kind');
        $productId = Http::get('product_id');
        // ?ending=N: only licenses still running that end within N days (the dashboard tile and the bell link here)
        $ending = in_array(Http::get('ending'), ['1', '7', '30', '90'], true) ? Http::get('ending') : '';
        $cat = Catalog::valid(Http::get('cat')) ? Http::get('cat') : '';
        if ($type === 'trial') {
            $w = ['l.type = ?'];
            $p = ['trial'];
        } elseif (in_array($kind, ['lifetime', 'term'], true)) {
            $w = ['l.type = ?'];
            $p = [$kind];
        } else {
            $w = ["l.type IN ('lifetime','term')"];
            $p = [];
        }
        if ($type !== 'trial' && !Catalog::isDeviceCategory($cat)) {
            $cat = '';
        }
        [$cw] = Catalog::licenseWhere($cat !== '' ? $cat : ($type === 'trial' ? 'all' : 'device'));
        $w[] = $cw;
        if (ctype_digit($productId)) {
            $w[] = 'l.product_id = ?';
            $p[] = (int) $productId;
        }
        if ($q !== '') {
            $w[] = '(l.public_id LIKE ? OR l.key_hint LIKE ? OR c.name LIKE ? OR c.pharmacy_name LIKE ? OR c.mobile LIKE ? OR c.email LIKE ?)';
            array_push($p, ...array_fill(0, 6, '%' . $q . '%'));
        }
        $now = Util::now();
        if ($status === 'expired' && $type === 'trial') {
            $w[] = "(l.status = 'expired' OR (l.status = 'active' AND l.trial_expires_at > 0 AND l.trial_expires_at <= $now))";
        } elseif ($status === 'active' && $type === 'trial') {
            $w[] = "l.status = 'active' AND (l.trial_expires_at = 0 OR l.trial_expires_at > $now)";
        } elseif ($status === 'expired') {
            $w[] = "(l.status = 'expired' OR (l.status = 'active' AND l.type = 'term' AND l.expires_at > 0 AND l.expires_at <= $now))";
        } elseif ($status === 'active' && $type !== 'trial') {
            $w[] = "l.status = 'active' AND (l.type = 'lifetime' OR l.expires_at = 0 OR l.expires_at > $now)";
        } elseif ($status !== '') {
            $w[] = 'l.status = ?';
            $p[] = $status;
        }
        if ($ending !== '') {
            $col = $type === 'trial' ? 'l.trial_expires_at' : 'l.expires_at';
            $w[] = "l.status = 'active' AND $col > ? AND $col <= ?" . ($type === 'trial' ? '' : " AND l.type = 'term'");
            array_push($p, $now, $now + (int) $ending * 86400);
        }
        $where = implode(' AND ', $w);
        $from = 'FROM licenses l JOIN customers c ON c.id = l.customer_id JOIN products p ON p.id = l.product_id';
        $total = (int) Db::val("SELECT COUNT(*) $from WHERE $where", $p);
        $endCol = $type === 'trial' ? 'l.trial_expires_at' : 'l.expires_at';
        $order = $ending !== '' ? "$endCol ASC" : ($status === 'expired' ? "$endCol DESC, l.id DESC" : 'l.id DESC');   // soonest / most recently ended first
        $list = Db::all("SELECT l.*, c.name AS cname, c.pharmacy_name, p.name AS product, p.kind, " . (Catalog::ready() ? 'p.hosting AS product_hosting' : 'NULL AS product_hosting') .
            " $from WHERE $where ORDER BY $order LIMIT " . self::PER . ' OFFSET ' . (($page - 1) * self::PER), $p);
        $rows = [];
        foreach ($list as $l) {
            $prod = ['kind' => $l['kind'], 'hosting' => $l['product_hosting']];
            [$lp, $lq] = self::licenseUrl($l, $prod);
            $base = [V::link($lp, $lq, $l['public_id']), '<code class="gx-code">…' . V::e($l['key_hint']) . '</code>',
                V::link('/admin/customers/view', ['id' => $l['customer_id']], $l['cname']) . '<div class="text-xs text-gx-muted">' . V::e($l['pharmacy_name']) . '</div>',
                V::e($l['product']) . '<div class="mt-1">' . V::category(Catalog::licenseCategory($l, $prod)) . '</div>'];
            if ($type === 'trial') {
                $exp = (int) $l['trial_expires_at'];
                $st = ($l['status'] === 'active' && $exp > 0 && $exp <= $now) ? 'expired' : $l['status'];
                $remain = $l['status'] === 'active' ? ($exp === 0 ? 'Not started (' . self::duration((int) $l['trial_minutes']) . ')' : ($exp > $now ? self::remaining($exp - $now) : '-')) : '-';
                $rows[] = array_merge($base, [V::badge($st), V::e(self::duration((int) $l['trial_minutes'])), V::e(Util::dt($l['trial_started_at'])), V::e(Util::dt($exp)), V::e($remain)]);
            } else {
                $ends = $l['type'] === 'term' ? ((int) $l['expires_at'] ? Util::dt($l['expires_at'], false) : 'starts at activation') : '—';
                $st = ($l['type'] === 'term' && $l['status'] === 'active' && (int) $l['expires_at'] > 0 && (int) $l['expires_at'] <= $now) ? 'expired' : $l['status'];
                $rows[] = array_merge($base, [V::badge($l['type']), V::e(LicenseService::periodLabel($l)), V::badge($st), V::e(LicenseService::activeCount((int) $l['id']) . ' / ' . $l['max_devices']),
                    V::e($ends), V::e(Util::dt($l['last_verified_at']))]);
            }
        }
        $statuses = $type === 'trial' ? ['' => 'All', 'active' => 'Active', 'expired' => 'Expired', 'converted' => 'Converted', 'suspended' => 'Suspended', 'revoked' => 'Revoked']
            : ['' => 'All', 'active' => 'Active', 'expired' => 'Ended (period over)', 'suspended' => 'Suspended', 'revoked' => 'Revoked'];
        $kindSel = $type === 'trial' ? '' : V::select('kind', 'Type', ['' => 'All', 'lifetime' => 'Lifetime', 'term' => 'Fixed period'], $kind);
        $endSel = V::select('ending', 'Ends within', $type === 'trial' ? ['' => 'Any time', '1' => '24 hours', '7' => '7 days'] : ['' => 'Any time', '7' => '7 days', '30' => '30 days', '90' => '90 days'], $ending);
        $filters = '<form method="get" class="mb-4 flex flex-wrap items-end gap-3">' . ($cat !== '' ? '<input type="hidden" name="cat" value="' . V::e($cat) . '">' : '') .
            V::input('q', 'Search license, key ending, customer, mobile', $q) . self::productFilter($cat !== '' ? $cat : ($type === 'trial' ? null : 'device'), $productId) . V::select('status', 'Status', $statuses, $status) . $kindSel . $endSel . V::button('Filter', 'secondary') . '</form>';
        // Say plainly which shortcut is on, with the count and a way back to everything
        $what = $ending !== '' ? ($type === 'trial' ? 'Trials ending within ' : 'Licenses ending within ') . ($ending === '1' ? '24 hours' : $ending . ' days')
            : ($status === 'expired' ? ($type === 'trial' ? 'Expired trials' : 'Licenses whose period is over') : '');
        if ($what !== '') {
            $filters .= '<div class="mb-4 flex flex-wrap items-center gap-3 rounded-xl border border-gx-line bg-gx-mint/60 px-4 py-2.5 text-sm"><span class="font-semibold text-gx-forest">' . V::e($what) . ': ' . $total . '</span>' .
                '<a class="gx-link" href="' . V::e(Http::url($path, $cat !== '' ? ['cat' => $cat] : [])) . '">Show all</a></div>';
        }

        return [$rows, V::pager($page, $total, self::PER, ['q' => $q, 'status' => $status, 'kind' => $kind, 'product_id' => $productId, 'cat' => $cat, 'ending' => $ending], $path), $filters];
    }

    private static function remaining(int $s): string
    {
        $d = intdiv($s, 86400);
        $h = intdiv($s % 86400, 3600);
        $m = intdiv($s % 3600, 60);

        return ($d ? $d . 'd ' : '') . $h . 'h ' . $m . 'm';
    }

    private static function trials(): void
    {
        $u = Auth::require('view');
        $cat = Catalog::valid(Http::get('cat')) ? Http::get('cat') : '';
        [$rows, $pager, $filters] = self::licenseList('trial', '/admin/trials');
        $c = fn(string $sql, array $p = []) => (int) Db::val($sql, $p);
        $now = Util::now();
        [$cw] = $cat !== '' ? Catalog::licenseWhere($cat) : ['1 = 1'];
        $from = "FROM licenses l JOIN products p ON p.id = l.product_id WHERE l.type = 'trial' AND $cw";
        $total = $c("SELECT COUNT(*) $from");
        $converted = $c("SELECT COUNT(*) $from AND l.status = 'converted'");
        $stats = '<div class="mb-6 grid grid-cols-2 gap-3 md:grid-cols-5">' . V::kpi('Trials issued', $total, 'slate', 'clock') .
            V::kpi('Active', $c("SELECT COUNT(*) $from AND l.status = 'active' AND (l.trial_expires_at = 0 OR l.trial_expires_at > ?)", [$now]), 'green') .
            V::kpi('Expired', $c("SELECT COUNT(*) $from AND (l.status = 'expired' OR (l.status = 'active' AND l.trial_expires_at > 0 AND l.trial_expires_at <= ?))", [$now]), 'slate') .
            V::kpi('Converted', $converted, 'green') . V::kpi('Trial → paid', $total ? round(100 * $converted / $total, 1) . '%' : '-', 'green') . '</div>';
        $byProd = array_map(fn($r) => [V::e($r['name']), V::e($r['n']), V::e($r['conv'])],
            Db::all("SELECT p.name, COUNT(*) AS n, SUM(CASE WHEN l.status = 'converted' THEN 1 ELSE 0 END) AS conv $from GROUP BY p.name ORDER BY p.name"));
        $byDur = array_map(fn($r) => [V::e(self::duration((int) $r['trial_minutes'])), V::e($r['n']), V::e($r['conv'])],
            Db::all("SELECT l.trial_minutes, COUNT(*) AS n, SUM(CASE WHEN l.status = 'converted' THEN 1 ELSE 0 END) AS conv $from GROUP BY l.trial_minutes ORDER BY l.trial_minutes"));
        $hist = array_map(fn($e) => [V::e(Util::dt($e['at'])), V::e($e['public_id']), V::e($e['action']), V::json($e['detail'])],
            Db::all("SELECT e.*, l.public_id FROM events e JOIN licenses l ON l.id = e.license_id JOIN products p ON p.id = l.product_id WHERE l.type = 'trial' AND $cw AND e.action LIKE 'device.%' ORDER BY e.id DESC LIMIT 15"));
        $tabs = ['' => 'All'];
        foreach (Catalog::CATEGORIES as $k => [$label]) {
            $tabs[$k] = V::e($label);
        }
        $head = Auth::can($u, 'trials.manage') ? V::btnLink('/admin/customers/assign', ['mode' => 'trial'] + ($cat ? ['cat' => $cat] : []), 'Issue trial', 'primary', 'plus') : '';
        echo V::page('Trials', V::tabs('/admin/trials', 'cat', $tabs, $cat) . $stats . V::card($filters . V::table(['Trial', 'Key ends', 'Customer', 'Product', 'Status', 'Length', 'Started', 'Expires', 'Remaining'], $rows, 'No trials match.') . $pager, 'Trials', $head) .
            '<div class="grid gap-6 lg:grid-cols-2">' . V::card(V::table(['Product', 'Trials', 'Converted'], $byProd), 'By product') . V::card(V::table(['Length', 'Trials', 'Converted'], $byDur), 'By length') . '</div>' .
            V::card(V::table(['Time', 'Trial', 'Event', 'Detail'], $hist, 'No trial activations yet.'), 'Recent trial activations'), $u,
            'Every trial across all products, one per customer per product. Issue one from the customer\'s page with “Assign product”.');
    }

    /** License period choices for forms: 'lifetime' or a number of months. */
    private static function periodOptions(bool $withLifetime = true): array
    {
        $o = $withLifetime ? ['lifetime' => 'Lifetime (no expiry)'] : [];
        foreach (LicenseService::TERM_MONTHS as $m) {
            $o[(string) $m] = LicenseService::monthsLabel($m);
        }

        return $o;
    }

    /** Device-based (Excel, Desktop, Android) license or trial from the assign form. Server products go through Subscriptions. */
    private static function licenseCreate(): void
    {
        $type = Http::post('type') === 'trial' ? 'trial' : 'lifetime';
        $u = Auth::require($type === 'trial' ? 'trials.manage' : 'licenses.create');
        $product = Catalog::find(Http::int('product_id')) ?? throw new ApiError('VALIDATION', 'Choose a product.');
        if (Catalog::isServer($product)) {
            throw new ApiError('VALIDATION', $product['name'] . ' is a server-based product: issue a subscription or trial from its plans instead.');
        }
        if (!Http::int('customer_id')) {
            throw new ApiError('VALIDATION', 'Choose the customer.');
        }
        $opt = ['notes' => Http::post('notes') ?: null];
        if ($type === 'trial') {
            $opt['trial_minutes'] = (int) Http::post('trial_minutes');
            $opt['override_reason'] = Http::post('override_reason');
            if ($opt['override_reason'] !== '') {
                $opt['notes'] = trim(($opt['notes'] ?? '') . "\nAdditional trial approved by " . $u['name'] . ': ' . $opt['override_reason']);
            }
        } else {
            $max = (int) Http::post('max_devices');
            if ($max > 3 && !Auth::can($u, 'licenses.policy')) {
                throw new ApiError('VALIDATION', 'Only a Super Admin can issue more than three devices.');
            }
            if (Http::post('purchase_ref') === '') {
                throw new ApiError('VALIDATION', 'Purchase reference is required for a paid license.');
            }
            $opt['max_devices'] = $max;
            $period = Http::post('period');
            if ($period !== '' && $period !== 'lifetime') {
                $type = 'term';
                $opt['term_months'] = (int) $period;
            }
            $pd = self::dateParamPost('purchase_date');
            $opt['purchase_date'] = $pd ?: Util::now();
            Util::customerUpdatePurchase(Http::int('customer_id'), Http::post('purchase_ref'));
        }
        [$lic, $key] = LicenseService::create(Http::int('customer_id'), (int) $product['id'], $type, $opt, (int) $u['id']);
        self::showKeyOnce($u, $lic, $key, $type === 'trial' ? 'Trial created' : LicenseService::periodLabel($lic) . ' license created');
    }

    private static function dateParamPost(string $k): int
    {
        $v = Http::post($k);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return 0;
        }

        return (new \DateTimeImmutable($v . ' 12:00:00', new \DateTimeZone((string) Config::get('display_timezone', 'Asia/Dhaka'))))->getTimestamp();
    }

    /** The one-time key screen, shared by licenses, trials and subscriptions. */
    public static function keyCard(string $key, string $summary, string $openPath, array $openQ, string $customerId = ''): string
    {
        return V::card('<p class="mb-3 text-sm text-gx-muted">Copy this key now and send it to the customer. <b class="text-gx-ink">It is shown only once</b> — the server keeps only a one-way hash. If it is lost, use “Replace key”.</p>
            <div class="mb-4">' . V::copyBox($key, 'xl', 'Copy key') . '</div>
            <p class="text-sm">' . $summary . '</p><div class="mt-4 flex flex-wrap gap-2">' . V::btnLink($openPath, $openQ, 'Open license') .
            ($customerId !== '' ? V::btnLink('/admin/customers/view', ['id' => $customerId], 'Back to customer', 'secondary') : '') . '</div>');
    }

    private static function showKeyOnce(array $u, array $lic, string $key, string $title): void
    {
        $c = Db::one('SELECT * FROM customers WHERE id = ?', [(int) $lic['customer_id']]);
        $p = Catalog::find((int) $lic['product_id']) ?? [];
        $summary = 'License <b>' . V::e($lic['public_id']) . '</b> · ' . V::e($p['name'] ?? '') . ' · ' . V::e($c['name'] ?? '') . ' (' . V::e($c['pharmacy_name'] ?? '') . ')' .
            ($lic['type'] === 'trial' ? ' · ' . V::e(self::duration((int) $lic['trial_minutes'])) . ' from first activation'
                : ' · ' . V::e(LicenseService::periodLabel($lic)) . ($lic['type'] === 'term' ? ' from first activation' : '') . ' · up to ' . (int) $lic['max_devices'] . ' ' . Catalog::deviceNoun(Catalog::platform($p ?: ['kind' => 'device']), true));
        if (!empty($p['download_url'])) {
            $summary .= '<div class="mt-4"><p class="mb-2 text-sm text-gx-muted">Send the download link with the key:</p>' . V::copyBox((string) $p['download_url'], 'sm', 'Copy link') . '</div>';
        }
        self::out($title, self::keyCard($key, $summary, '/admin/licenses/view', ['id' => $lic['id']], (string) $lic['customer_id']), $u);
    }

    private static function monthsText(int $m): string
    {
        return LicenseService::monthsLabel($m) . ' from first activation';
    }

    private static function licenseView(): void
    {
        $u = Auth::require('view');
        $l = Db::one('SELECT l.*, c.name AS cname, c.pharmacy_name, c.mobile, p.name AS product, p.code FROM licenses l JOIN customers c ON c.id = l.customer_id JOIN products p ON p.id = l.product_id WHERE l.id = ?', [Http::int('id')])
            ?? throw new ApiError('NOT_FOUND', 'License not found', 404);
        $product = Catalog::find((int) $l['product_id']) ?? [];
        $cat = Catalog::licenseCategory($l, $product);
        $now = Util::now();
        $isTrial = $l['type'] === 'trial';
        $st = ($isTrial && $l['status'] === 'active' && (int) $l['trial_expires_at'] > 0 && (int) $l['trial_expires_at'] <= $now) ? 'expired' : $l['status'];
        $info = ['License ID' => $l['public_id'], 'Key ends with' => '…' . $l['key_hint'], 'Type' => ['lifetime' => 'Lifetime', 'term' => 'Fixed period', 'trial' => 'Trial'][$l['type']] ?? $l['type'], 'Product' => $l['product'], 'Category' => Catalog::label($cat), 'Customer' => $l['cname'], 'Business' => $l['pharmacy_name'],
            'Device limit' => $l['max_devices'], 'Active devices' => LicenseService::activeCount((int) $l['id']), 'Policy' => Catalog::policyText($product, $l),
            'Offline grace' => $isTrial ? 'None (retry window only)' : $l['offline_days'] . ' days', 'Created' => Util::dt($l['created_at']), 'First activation' => Util::dt($l['activated_at']),
            'Last verification' => Util::dt($l['last_verified_at'])];
        if ($isTrial) {
            $info += ['Trial duration' => self::duration((int) $l['trial_minutes']), 'Trial started' => Util::dt($l['trial_started_at']), 'Trial expires' => Util::dt($l['trial_expires_at']),
                'Remaining' => (int) $l['trial_expires_at'] > $now ? self::remaining((int) $l['trial_expires_at'] - $now) : ((int) $l['trial_started_at'] ? 'Ended' : 'Not started')];
            if ($l['converted_to_id']) {
                $info['Converted to'] = (string) Db::val('SELECT public_id FROM licenses WHERE id = ?', [(int) $l['converted_to_id']]);
            }
        } else {
            $info += ['Period' => LicenseService::periodLabel($l), 'Purchase date' => Util::dt($l['purchase_date'], false), 'Updates until' => Util::dt($l['update_until'], false)];
            if ($l['type'] === 'term') {
                $exp = (int) $l['expires_at'];
                $info += ['Period ends' => $exp ? Util::dt($exp) : 'Starts at first activation', 'Remaining' => $exp > $now ? self::remaining($exp - $now) : ($exp ? 'Ended' : self::monthsText((int) $l['term_months']))];
                if ($l['status'] === 'active' && $exp > 0 && $exp <= $now) {
                    $st = 'expired';
                }
            }
            if ($l['converted_from_id']) {
                $info['Converted from trial'] = (string) Db::val('SELECT public_id FROM licenses WHERE id = ?', [(int) $l['converted_from_id']]);
            }
        }
        $serverNote = Catalog::isServer($product) ? '<div class="gx-hint mb-4">This is a ' . V::e(Catalog::label($cat)) . ' license. Payments, plan and installations are on the ' .
            V::link('/admin/subscriptions/view', ['id' => $l['id']], 'subscription page') . '.</div>' : '';
        $dl = $serverNote . '<div class="mb-4 flex flex-wrap gap-2">' . V::badge($st) . ' ' . V::badge($l['type']) . ' ' . V::category($cat) . '</div>' . V::facts($info, 'md:grid-cols-4') .
            ($l['notes'] ? '<p class="mt-4 whitespace-pre-line rounded-lg bg-gx-canvas p-3 text-sm">' . V::e($l['notes']) . '</p>' : '');
        $id = (int) $l['id'];
        $actions = '';
        $act = fn(string $a, string $label, string $kind, string $extra = '') => V::form('/admin/licenses/action', '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="action" value="' . $a . '">' .
            $extra . V::input('reason', 'Reason (recorded)', '', 'text', ['required' => true]) . V::button($label, $kind), 'gx-panel space-y-3');
        $grid = [];
        if (Auth::can($u, 'licenses.status') && $l['status'] !== 'converted') {
            if ($l['status'] !== 'suspended' && $l['status'] !== 'revoked' && $st !== 'expired') {
                $grid[] = $act('suspend', 'Suspend', 'secondary');
            }
            if ($l['status'] !== 'revoked') {
                $grid[] = $act('revoke', 'Revoke', 'secondary');
            }
            if (in_array($l['status'], ['suspended', 'revoked'], true)) {
                $grid[] = $act('restore', 'Restore / Activate', 'success');
            }
        }
        if (Auth::can($u, 'licenses.key_replace') && $l['status'] !== 'converted') {
            $grid[] = $act('replace_key', 'Replace key (old key stops working)', 'secondary');
        }
        if ($isTrial && Auth::can($u, 'trials.manage') && !in_array($l['status'], ['converted', 'revoked'], true)) {
            $grid[] = $act('extend', 'Extend trial', 'primary', V::select('add_minutes', 'Extend by', [1440 => '24 hours', 4320 => '72 hours', 10080 => '7 days'], '1440'));
            $grid[] = V::form('/admin/licenses/action', '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="action" value="convert">' .
                V::select('period', 'Convert to', self::periodOptions(), 'lifetime') .
                V::input('purchase_ref', 'Purchase reference (order / payment ID)', '', 'text', ['required' => true]) . V::button('Convert to paid license', 'success'),
                'gx-panel space-y-3 !border-gx-accent/50 !bg-gx-mint');
        }
        if ($l['type'] === 'term' && Auth::can($u, 'licenses.status') && !in_array($l['status'], ['revoked', 'converted'], true)) {
            $grid[] = $act('renew', 'Renew / extend', 'success', V::select('renew_months', 'Add', self::periodOptions(false) + ['0' => 'Make it Lifetime'], '12'));
        }
        if (!$isTrial && Auth::can($u, 'licenses.policy')) {
            $grid[] = $act('policy', 'Change ' . Catalog::policyName($product, $l) . ' (Super Admin)', 'secondary', '<div class="grid grid-cols-2 gap-2">' . V::input('max_devices', 'Device limit', (string) $l['max_devices'], 'number', ['min' => '1', 'max' => '10']) .
                V::input('offline_days', 'Offline days', (string) $l['offline_days'], 'number', ['min' => '0', 'max' => '365']) . '</div>');
        }
        if (Auth::can($u, 'licenses.notes')) {
            $grid[] = V::form('/admin/licenses/action', '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="action" value="notes">' .
                V::textarea('notes', 'Admin notes', (string) $l['notes']) . V::button('Save notes', 'secondary'), 'gx-panel space-y-3');
        }
        if (Auth::can($u, 'licenses.move')) {
            $grid[] = $act('move', 'Move to this customer', 'secondary', V::input('to_customer', 'Give to customer (ID, mobile or e-mail)', '', 'text', ['required' => true]) .
                '<p class="gx-help">Registered devices keep working. Use it after a sale or when a business changes hands.</p>');
        }
        if ($grid) {
            $actions = V::card('<div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">' . implode('', $grid) . '</div>', 'Actions');
        }
        $shop = Db::all('SELECT * FROM shop_orders WHERE license_id = ? ORDER BY id', [(int) $l['id']]);
        foreach ([Store::SOURCE => 'GeckoX orders', Shop::SOURCE => 'WooCommerce orders'] as $src => $label) {
            $mine = array_filter($shop, fn($r) => $r['source'] === $src);
            if ($mine) {
                $actions .= V::card(V::table(['Time', 'Order', 'Item', 'Action', 'Status', 'Message'], array_map(fn($r) => [V::e(Util::dt($r['created_at'])), V::e('#' . $r['order_number']),
                    V::e($r['item_name']), V::e(self::shopAction((string) $r['action'])), V::badge($r['status']), V::e($r['message'])], array_values($mine))), $label);
            }
        }

        $devs = Db::all('SELECT * FROM devices WHERE license_id = ? ORDER BY status, id DESC', [$id]);
        $dr = array_map(function ($d) use ($u) {
            $btn = $d['status'] === 'active' && Auth::can($u, 'devices.reset') ? V::form('/admin/devices/deactivate', '<input type="hidden" name="id" value="' . (int) $d['id'] . '">' .
                '<input class="gx-input !w-40 !py-1 text-xs" name="reason" placeholder="Reason" required> ' . V::button('Reset slot', 'secondary'), 'flex items-center gap-2') : '';
            return [V::e($d['device_name']), '<code class="gx-code">' . V::e($d['device_id']) . '</code>', V::badge($d['status']), V::e($d['app_version']), V::e(Util::dt($d['registered_at'])),
                V::e(Util::dt($d['last_verified_at'])), $d['fingerprint_changed'] ? '<span class="text-xs text-amber-700">changed ×' . (int) $d['fingerprint_changed'] . '</span>' : '<span class="text-xs text-gx-muted">stable</span>',
                V::e($d['deactivated_reason']), $btn];
        }, $devs);
        $events = array_map(fn($e) => [V::e(Util::dt($e['at'])), V::e($e['actor_type'] . ($e['actor_type'] === 'admin' ? ' #' . $e['actor_id'] : '')), V::e($e['action']), V::json($e['detail'])],
            Db::all('SELECT * FROM events WHERE license_id = ? ORDER BY id DESC LIMIT 100', [$id]));
        self::out(($isTrial ? 'Trial ' : 'License ') . $l['public_id'], V::card($dl) . $actions .
            V::card(V::table(['Device', 'Device ID', 'Status', 'App', 'Registered', 'Last verified', 'Fingerprint', 'Note', ''], $dr, 'No devices registered yet.'), 'Devices') .
            V::card(V::table(['Time', 'By', 'Event', 'Detail'], $events, 'No history.'), 'License history') .
            (Auth::can($u, 'records.delete') ? self::dangerCard('/admin/licenses/action', $id, 'Delete license permanently',
                'Deletes this ' . ($isTrial ? 'trial' : 'license') . ' with its ' . count($devs) . ' device record(s). The key stops working at the next online check and cannot be restored (except from a backup). ' .
                'The event history is kept. To stop it but keep the record, use <b>Revoke</b>.', '<input type="hidden" name="action" value="delete">') : ''), $u);
    }

    private static function licenseAction(): void
    {
        $u = Auth::user() ?? Http::redirect('/admin/login');
        $id = Http::int('id');
        $a = Http::post('action');
        $reason = Http::post('reason');
        $needReason = !in_array($a, ['notes', 'convert', 'delete'], true);
        if ($needReason && mb_strlen($reason) < 3) {
            throw new ApiError('VALIDATION', 'Enter a reason (it is recorded in the license history).');
        }
        switch ($a) {
            case 'suspend':
            case 'revoke':
            case 'restore':
                Auth::require('licenses.status');
                LicenseService::setStatus($id, ['suspend' => 'suspended', 'revoke' => 'revoked', 'restore' => 'active'][$a], (int) $u['id'], $reason);
                Http::flash('License status updated. Connected devices apply it at their next online verification.');
                break;
            case 'replace_key':
                Auth::require('licenses.key_replace');
                $key = LicenseService::replaceKey($id, (int) $u['id'], $reason);
                self::showKeyOnce($u, Db::one('SELECT * FROM licenses WHERE id = ?', [$id]), $key, 'New license key');
                return;
            case 'extend':
                Auth::require('trials.manage');
                LicenseService::extendTrial($id, (int) Http::post('add_minutes'), (int) $u['id'], $reason);
                Http::flash('Trial extended.');
                break;
            case 'convert':
                Auth::require('trials.manage');
                $period = Http::post('period');
                [$lic, $key] = LicenseService::convertTrial($id, (int) $u['id'], Http::post('purchase_ref'), ($period !== '' && $period !== 'lifetime') ? (int) $period : 0);
                if ($key === null) {
                    Http::flash('This trial was already converted to ' . $lic['public_id'] . '. No new license was created.', 'error');
                    Http::redirect('/admin/licenses/view', ['id' => $lic['id']]);
                }
                self::showKeyOnce($u, $lic, $key, 'Trial converted to ' . LicenseService::periodLabel($lic) . ' license');
                return;
            case 'renew':
                Auth::require('licenses.status');
                LicenseService::renewTerm($id, (int) Http::post('renew_months'), (int) $u['id'], $reason);
                Http::flash((int) Http::post('renew_months') === 0 ? 'The license is now a Lifetime License.' : 'License renewed. The customer\'s device picks up the new end date at its next online check.');
                break;
            case 'policy':
                Auth::require('licenses.policy');
                LicenseService::changePolicy($id, ['max_devices' => Http::post('max_devices'), 'offline_days' => Http::post('offline_days')], (int) $u['id'], $reason);
                Http::flash('Policy updated (a new revision was recorded).');
                break;
            case 'move':
                Auth::require('licenses.move');
                $to = self::findCustomer(Http::post('to_customer')) ?? throw new ApiError('VALIDATION', 'No customer found with that ID, mobile number or e-mail. Add the customer first.');
                [$c] = LicenseService::moveLicense($id, (int) $to['id'], (int) $u['id'], $reason);
                Http::flash('License moved to ' . $c['name'] . ' (' . $c['pharmacy_name'] . ').');
                break;
            case 'delete':
                Auth::require('records.delete');
                $reason = self::confirmDelete();
                $lic = LicenseService::deleteLicense($id, (int) $u['id'], $reason);
                Util::security('warning', 'admin.license_deleted', ['license' => $lic['public_id']], (int) $u['id']);
                Http::flash('License ' . $lic['public_id'] . ' deleted permanently.');
                if (Db::one('SELECT id FROM customers WHERE id = ?', [(int) $lic['customer_id']])) {
                    Http::redirect('/admin/customers/view', ['id' => (int) $lic['customer_id']]);
                }
                Http::redirect('/admin/licenses');
            case 'notes':
                Auth::require('licenses.notes');
                Db::update('licenses', ['notes' => mb_substr(Http::post('notes'), 0, 4000) ?: null, 'updated_at' => Util::now()], 'id = ?', [$id]);
                Util::event('admin', (string) $u['id'], $id, null, 'license.notes', []);
                Http::flash('Notes saved.');
                break;
            default:
                throw new ApiError('VALIDATION', 'Unknown action');
        }
        Http::redirect('/admin/licenses/view', ['id' => $id]);
    }

    // ================================================================== devices
    private static function devices(): void
    {
        $u = Auth::require('view');
        $q = Http::get('q');
        $status = Http::get('status', 'active');
        $page = max(1, (int) Http::get('page', '1'));
        $w = ['1=1'];
        $p = [];
        if ($status !== '') {
            $w[] = 'd.status = ?';
            $p[] = $status;
        }
        if ($q !== '') {
            $w[] = '(d.device_id LIKE ? OR d.device_name LIKE ? OR l.public_id LIKE ? OR c.name LIKE ? OR c.pharmacy_name LIKE ?)';
            array_push($p, ...array_fill(0, 5, '%' . $q . '%'));
        }
        $where = implode(' AND ', $w);
        $from = 'FROM devices d JOIN licenses l ON l.id = d.license_id JOIN customers c ON c.id = l.customer_id';
        $total = (int) Db::val("SELECT COUNT(*) $from WHERE $where", $p);
        $list = Db::all("SELECT d.*, l.public_id, l.type, c.pharmacy_name $from WHERE $where ORDER BY d.last_verified_at DESC LIMIT " . self::PER . ' OFFSET ' . (($page - 1) * self::PER), $p);
        $stale = Util::now() - 30 * 86400;
        $rows = array_map(fn($d) => [V::e($d['device_name']), '<code class="text-xs">' . V::e($d['device_id']) . '</code>', V::link('/admin/licenses/view', ['id' => $d['license_id']], $d['public_id']),
            V::badge($d['type']), V::e($d['pharmacy_name']), V::badge($d['status']), V::e($d['app_version']), V::e(Util::dt($d['registered_at'])),
            V::e(Util::dt($d['last_verified_at'])) . ($d['status'] === 'active' && (int) $d['last_verified_at'] < $stale ? ' <span class="text-xs text-amber-700">(offline > 30 days)</span>' : ''),
            $d['fingerprint_changed'] ? '<span class="text-xs text-amber-700">×' . (int) $d['fingerprint_changed'] . '</span>' : ''], $list);
        $filters = '<form method="get" class="mb-4 flex flex-wrap items-end gap-3">' . V::input('q', 'Search device, license, business', $q) .
            V::select('status', 'Status', ['' => 'All', 'active' => 'Active', 'deactivated' => 'Deactivated'], $status) . V::button('Filter', 'secondary') . '</form>';
        self::out('Device Management', V::card($filters . V::table(['Device', 'Device ID', 'License', 'Type', 'Business', 'Status', 'App', 'Registered', 'Last verified', 'Fingerprint changes'], $rows, 'No devices.') .
            V::pager($page, $total, self::PER, ['q' => $q, 'status' => $status], '/admin/devices') . '<p class="mt-3 text-xs text-gx-muted">Open the license to reset a device slot.</p>'), $u);
    }

    private static function deviceDeactivate(): void
    {
        $u = Auth::require('devices.reset');
        $reason = Http::post('reason');
        if (mb_strlen($reason) < 3) {
            throw new ApiError('VALIDATION', 'Enter a reason.');
        }
        $d = Db::one('SELECT license_id FROM devices WHERE id = ?', [Http::int('id')]) ?? throw new ApiError('NOT_FOUND', 'Device not found', 404);
        LicenseService::adminDeactivateDevice(Http::int('id'), (int) $u['id'], $reason);
        Http::flash('Device slot freed. That device will lose access at its next online check (paid licenses stay usable offline until their token expires).');
        Http::redirect('/admin/licenses/view', ['id' => $d['license_id']]);
    }

    // ================================================================== logs & reports
    private static function apiLogPage(string $title, array $endpoints, string $path): void
    {
        $u = Auth::require('view');
        $page = max(1, (int) Http::get('page', '1'));
        $result = Http::get('result');
        $in = implode(',', array_fill(0, count($endpoints), '?'));
        $w = "a.endpoint IN ($in)";
        $p = $endpoints;
        if ($result === 'ok') {
            $w .= " AND a.result = 'ok'";
        } elseif ($result === 'failed') {
            $w .= " AND a.result <> 'ok'";
        }
        $total = (int) Db::val("SELECT COUNT(*) FROM api_log a WHERE $w", $p);
        $list = Db::all("SELECT a.*, l.public_id FROM api_log a LEFT JOIN licenses l ON l.id = a.license_id WHERE $w ORDER BY a.id DESC LIMIT " . self::PER . ' OFFSET ' . (($page - 1) * self::PER), $p);
        $rows = array_map(fn($r) => [V::e(Util::dt($r['at'])), V::e($r['endpoint']), $r['result'] === 'ok' ? V::badge('ok') : V::badge($r['result']),
            $r['license_id'] ? V::link('/admin/licenses/view', ['id' => $r['license_id']], (string) $r['public_id']) : '', '<code class="text-xs">' . V::e($r['device_id']) . '</code>',
            V::e($r['app_version']), V::e($r['ip']), '<code class="text-xs">' . V::e($r['request_id']) . '</code>'], $list);
        $filters = '<form method="get" class="mb-4 flex items-end gap-3">' . V::select('result', 'Result', ['' => 'All', 'ok' => 'Successful', 'failed' => 'Failed / blocked'], $result) . V::button('Filter', 'secondary') . '</form>';
        self::out($title, V::card($filters . V::table(['Time', 'Endpoint', 'Result', 'License', 'Device', 'App', 'IP', 'Request ID'], $rows, 'No records.') .
            V::pager($page, $total, self::PER, ['result' => $result], $path)), $u);
    }

    private static function activations(): void
    {
        self::apiLogPage('Activations', ['activate', 'replace', 'deactivate'], '/admin/activations');
    }

    private static function verificationLogs(): void
    {
        self::apiLogPage('License Verification Logs', ['verify', 'refresh', 'status', 'challenge'], '/admin/verification-logs');
    }

    private static function conversions(): void
    {
        $u = Auth::require('view');
        $list = Db::all('SELECT n.id, n.public_id AS lifetime, n.created_at AS converted_at, t.id AS tid, t.public_id AS trial, t.created_at AS trial_created, t.trial_minutes, c.name, c.pharmacy_name, c.purchase_ref
            FROM licenses n JOIN licenses t ON t.id = n.converted_from_id JOIN customers c ON c.id = n.customer_id ORDER BY n.id DESC LIMIT 200');
        $rows = array_map(fn($r) => [V::e(Util::dt($r['converted_at'])), V::link('/admin/licenses/view', ['id' => $r['tid']], $r['trial']), V::link('/admin/licenses/view', ['id' => $r['id']], $r['lifetime']),
            V::e($r['name']), V::e($r['pharmacy_name']), V::e(self::duration((int) $r['trial_minutes'])), V::e(self::remaining((int) $r['converted_at'] - (int) $r['trial_created'])), V::e($r['purchase_ref'])], $list);
        self::out('Trial Conversion Reports', V::card(V::table(['Converted', 'Trial', 'Paid license', 'Customer', 'Business', 'Trial length', 'Time to convert', 'Purchase ref'], $rows, 'No conversions yet.')), $u);
    }

    private static function securityLogs(): void
    {
        $u = Auth::require('logs.security');
        $page = max(1, (int) Http::get('page', '1'));
        $sev = Http::get('severity');
        $w = $sev !== '' ? 'severity = ?' : '1=1';
        $p = $sev !== '' ? [$sev] : [];
        $total = (int) Db::val("SELECT COUNT(*) FROM security_log WHERE $w", $p);
        $list = Db::all("SELECT s.*, a.email FROM security_log s LEFT JOIN admins a ON a.id = s.admin_id WHERE $w ORDER BY s.id DESC LIMIT " . self::PER . ' OFFSET ' . (($page - 1) * self::PER), $p);
        $rows = array_map(fn($r) => [V::e(Util::dt($r['at'])), V::badge($r['severity']), V::e($r['kind']), V::json($r['detail']), V::e($r['email']), V::e($r['ip'])], $list);
        $filters = '<form method="get" class="mb-4 flex items-end gap-3">' . V::select('severity', 'Severity', ['' => 'All', 'info' => 'Info', 'warning' => 'Warning', 'critical' => 'Critical'], $sev) . V::button('Filter', 'secondary') . '</form>';
        $admin = Db::all('SELECT e.*, a.email FROM events e LEFT JOIN admins a ON e.actor_type = \'admin\' AND a.id = e.actor_id WHERE e.actor_type = \'admin\' ORDER BY e.id DESC LIMIT 30');
        $ar = array_map(fn($e) => [V::e(Util::dt($e['at'])), V::e($e['email']), V::e($e['action']), V::json($e['detail']), V::e($e['ip'])], $admin);
        self::out('Security Logs', V::card($filters . V::table(['Time', 'Severity', 'Event', 'Detail', 'Admin', 'IP'], $rows, 'No security events.') .
            V::pager($page, $total, self::PER, ['severity' => $sev], '/admin/security')) . V::card(V::table(['Time', 'Admin', 'Action', 'Detail', 'IP'], $ar, 'No admin actions.'), 'Recent administrative actions'), $u);
    }

    // ================================================================== reset requests
    private static function resetRequests(): void
    {
        $u = Auth::require('view');
        $status = Http::get('status', 'open');
        $list = Db::all('SELECT r.*, l.public_id, c.name, c.pharmacy_name FROM reset_requests r JOIN licenses l ON l.id = r.license_id JOIN customers c ON c.id = l.customer_id' .
            ($status !== '' ? ' WHERE r.status = ?' : '') . ' ORDER BY r.id DESC LIMIT 100', $status !== '' ? [$status] : []);
        $rows = array_map(function ($r) use ($u) {
            $act = '';
            if ($r['status'] === 'open' && Auth::can($u, 'resets.handle')) {
                $act = V::form('/admin/reset-requests/handle', '<input type="hidden" name="id" value="' . (int) $r['id'] . '">' .
                    '<input class="gx-input !w-44 !py-1 text-xs" name="note" placeholder="Note (verification done)" required>' .
                    '<button name="decision" value="approve" class="gx-btn gx-btn-primary gx-btn-sm">Approve</button>' .
                    '<button name="decision" value="reject" class="gx-btn gx-btn-secondary gx-btn-sm">Reject</button>', 'flex flex-wrap items-center gap-2');
            }
            return [V::e(Util::dt($r['created_at'])), V::link('/admin/licenses/view', ['id' => $r['license_id']], $r['public_id']), V::e($r['name'] . ' · ' . $r['pharmacy_name']),
                V::e($r['contact']), V::e($r['reason']), '<code class="text-xs">' . V::e($r['device_id']) . '</code>', V::badge($r['status']), V::e($r['admin_note']), $act];
        }, $list);
        $filters = '<form method="get" class="mb-4 flex items-end gap-3">' . V::select('status', 'Status', ['open' => 'Open', 'approved' => 'Approved', 'used' => 'Used', 'rejected' => 'Rejected', '' => 'All'], $status) . V::button('Filter', 'secondary') . '</form>';
        self::out('Device Reset Requests', V::card($filters . V::table(['Requested', 'License', 'Customer', 'Contact', 'Reason', 'Old device', 'Status', 'Admin note', ''], $rows, 'No requests.') .
            '<p class="mt-3 text-xs text-gx-muted">Before approving, confirm the customer by calling the registered mobile number. Approval produces a one-time replacement code (valid 48 hours) that the customer enters on the new computer.</p>'), $u);
    }

    private static function resetHandle(): void
    {
        $u = Auth::require('resets.handle');
        $r = Db::one('SELECT r.*, l.public_id, l.customer_id FROM reset_requests r JOIN licenses l ON l.id = r.license_id WHERE r.id = ? AND r.status = ?', [Http::int('id'), 'open'])
            ?? throw new ApiError('NOT_FOUND', 'Request not found or already handled.', 404);
        $note = Http::post('note');
        if (mb_strlen($note) < 3) {
            throw new ApiError('VALIDATION', 'Enter a note describing how the customer was verified.');
        }
        if (Http::post('decision') === 'approve') {
            $code = Crypto::randomCode(10);
            Db::update('reset_requests', ['status' => 'approved', 'code_hash' => Crypto::secretHash($code), 'code_expires' => Util::now() + 172800, 'handled_by' => (int) $u['id'],
                'handled_at' => Util::now(), 'admin_note' => $note], 'id = ?', [(int) $r['id']]);
            Util::event('admin', (string) $u['id'], (int) $r['license_id'], (int) $r['customer_id'], 'device.reset_approved', ['request' => (int) $r['id'], 'note' => $note]);
            $pretty = implode('-', str_split($code, 5));
            self::out('Replacement code', V::card('<p class="mb-3 text-sm">Give this one-time code to the customer by phone/WhatsApp. On the new device they choose <b>Replace device</b> and enter it with their license key. It expires in 48 hours and is shown only once.</p>
                ' . V::copyBox($pretty, 'lg', 'Copy code') . '
                <p class="mt-3 text-sm">License ' . V::e($r['public_id']) . '</p>'), $u);
            return;
        }
        Db::update('reset_requests', ['status' => 'rejected', 'handled_by' => (int) $u['id'], 'handled_at' => Util::now(), 'admin_note' => $note], 'id = ?', [(int) $r['id']]);
        Util::event('admin', (string) $u['id'], (int) $r['license_id'], (int) $r['customer_id'], 'device.reset_rejected', ['request' => (int) $r['id'], 'note' => $note]);
        Http::flash('Request rejected.');
        Http::redirect('/admin/reset-requests');
    }

    // ================================================================== admin users & settings
    private static function users(): void
    {
        $u = Auth::require('users.manage');
        $rows = array_map(fn($a) => [V::e($a['name']), V::e($a['email']), V::e(Auth::ROLES[$a['role']] ?? $a['role']), V::badge($a['status']), V::e(Util::dt($a['last_login_at'])),
            (int) $a['locked_until'] > Util::now() ? '<span class="text-xs font-semibold text-amber-800">locked</span>' : ''], Db::all('SELECT * FROM admins ORDER BY id'));
        $roles = Auth::ROLES;
        $form = V::form('/admin/users/save', '<div class="grid gap-4 md:grid-cols-4">' . V::input('email', 'E-mail (existing user = update)', '', 'email', ['required' => true]) .
            V::input('name', 'Name', '') . V::select('role', 'Role', $roles, 'support_agent') . V::select('status', 'Status', ['active' => 'Active', 'disabled' => 'Disabled'], 'active') . '</div>' .
            '<label class="flex items-center gap-2 text-sm"><input type="checkbox" name="reset_password" value="1"> Set a new temporary password (shown once)</label>' . V::button('Save admin user'));
        self::out('Admin Users', V::card(V::table(['Name', 'E-mail', 'Role', 'Status', 'Last login', ''], $rows)) . V::card($form, 'Add or update an admin') .
            V::card('<ul class="list-disc space-y-1 pl-5 text-sm"><li><b>Super Admin</b>: everything, including products, license policies, admin users and settings.</li>
                <li><b>License Manager</b>: customers, lifetime licenses, trials (generate, extend, suspend, revoke, convert), device resets.</li>
                <li><b>Support Agent</b>: view everything, handle device reset requests, reset device slots, add notes.</li><li><b>Read-only Admin</b>: view only.</li></ul>', 'Roles'), $u);
    }

    private static function userSave(): void
    {
        $u = Auth::require('users.manage');
        $email = strtolower(Http::post('email'));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ApiError('VALIDATION', 'Enter a valid e-mail.');
        }
        $role = array_key_exists(Http::post('role'), Auth::ROLES) ? Http::post('role') : throw new ApiError('VALIDATION', 'Unknown role.');
        $status = Http::post('status') === 'disabled' ? 'disabled' : 'active';
        $existing = Db::one('SELECT * FROM admins WHERE email = ?', [$email]);
        if ($existing && (int) $existing['id'] === (int) $u['id'] && ($role !== 'super_admin' || $status !== 'active')) {
            throw new ApiError('VALIDATION', 'You cannot remove your own Super Admin access.');
        }
        $temp = null;
        if (!$existing || isset($_POST['reset_password'])) {
            $temp = Crypto::randomCode(6) . '-' . Crypto::randomCode(6) . '-' . random_int(10, 99);
        }
        $now = Util::now();
        if ($existing) {
            $set = ['role' => $role, 'status' => $status, 'updated_at' => $now];
            if (Http::post('name') !== '') {
                $set['name'] = Http::post('name');
            }
            if ($temp) {
                $set['password_hash'] = Auth::hash($temp);
                $set['failed_logins'] = 0;
                $set['locked_until'] = 0;
            }
            Db::update('admins', $set, 'id = ?', [(int) $existing['id']]);
            Util::security('info', 'admin.user_updated', ['email' => $email, 'role' => $role, 'status' => $status, 'password_reset' => (bool) $temp], (int) $u['id']);
        } else {
            if (Http::post('name') === '') {
                throw new ApiError('VALIDATION', 'Enter a name for the new admin.');
            }
            Db::insert('admins', ['email' => $email, 'name' => Http::post('name'), 'role' => $role, 'status' => $status, 'password_hash' => Auth::hash((string) $temp), 'created_at' => $now, 'updated_at' => $now]);
            Util::security('info', 'admin.user_created', ['email' => $email, 'role' => $role], (int) $u['id']);
        }
        if ($temp) {
            self::out('Temporary password', V::card('<p class="mb-3 text-sm">Give this temporary password to <b>' . V::e($email) . '</b> privately. Ask them to change it under “My account” after signing in. It is shown only once.</p>
                ' . V::copyBox($temp, 'xl', 'Copy password')), $u);
            return;
        }
        Http::flash('Admin user saved.');
        Http::redirect('/admin/users');
    }

    private const SETTINGS = [
        'support_phone' => ['Support phone / WhatsApp', '+8801XXXXXXXXX'],
        'support_email' => ['Support e-mail', 'support@example.com'],
        'support_website' => ['Website / purchase page', 'https://'],
        'trial_verify_minutes' => ['Trial: online check interval (minutes)', '240'],
        'trial_retry_minutes' => ['Trial: offline retry window (minutes, never extends the trial)', '120'],
        'paid_verify_days' => ['Lifetime: online re-check interval when connected (days)', '7'],
        'rl_activate_per_hour' => ['Rate limit: activations per IP per hour', '20'],
        'require_2fa' => ['Two-step sign-in required for every admin (1 = yes, 0 = no)', '0'],
        'admin_ip_allowlist' => ['Admin sign-in only from these IPs (comma separated, empty = any)', ''],
    ];

    private static function settings(): void
    {
        $u = Auth::require('settings.edit');
        $f = '<div class="grid gap-4 md:grid-cols-2">';
        foreach (self::SETTINGS as $k => [$label, $def]) {
            $f .= V::input($k, $label, Util::setting($k, $def));
        }
        $f .= '</div>' . V::button('Save settings');
        $kid = Crypto::signingKid();
        $info = Crypto::publicKeyInfo($kid);
        $keyCard = '<p class="mb-2 text-sm">Token signing algorithm: <b>ES256</b> (ECDSA P-256 / SHA-256). Key ID: <code>' . V::e($kid) . '</code>. The private key never leaves the server.</p>
            <p class="mb-1 text-sm">Public key (embedded in every app build — Excel: <code>Build-Workbook.ps1 -PublicKey</code>; Desktop and Android apps: the same value):</p>' . V::copyBox($kid . ':' . $info['xy_b64u'], 'sm', 'Copy public key');
        self::out('System Settings', V::card(V::form('/admin/settings/save', $f), 'Licensing and support') . self::wooCard() . V::card($keyCard, 'Signing key'), $u);
    }

    private static function wooCard(string $newSecret = ''): string
    {
        $hint = Util::setting('woo_secret_hint', '');
        $seen = (int) Util::setting('woo_last_seen', '0');
        $server = rtrim((string) Config::get('app_url', ''), '/') . Http::base();
        $status = $hint !== '' ? '<span class="inline-flex items-center rounded-full bg-gx-mint px-2.5 py-0.5 text-xs font-semibold text-gx-forest">connected</span> <span class="text-sm text-gx-muted">secret ending <code>…' . V::e($hint) .
            '</code>, created ' . V::e(Util::dt((int) Util::setting('woo_secret_created', '0'))) . ' · last shop request: ' . V::e($seen ? Util::dt($seen) : 'none yet') . '</span>'
            : '<span class="inline-flex items-center rounded-full bg-gx-canvas px-2.5 py-0.5 text-xs font-semibold text-gx-ink">not set up</span>';
        $html = '<div class="mb-4">' . $status . '</div>';
        if ($newSecret !== '') {
            $html .= '<div class="mb-4 rounded-xl border-2 border-dashed border-gx-accent bg-gx-mint p-4"><p class="mb-2 text-sm font-semibold text-gx-forest">New shop secret — copy it now, it is shown only once:</p>' .
                V::copyBox($newSecret, 'sm', 'Copy secret') .
                '<p class="mt-2 text-xs text-gx-forest">Paste it in WordPress → WooCommerce → GeckoX License → Shop secret. The old secret (if any) stopped working.</p></div>';
        }
        $html .= '<ol class="mb-4 list-decimal space-y-1 pl-5 text-sm text-gx-ink"><li>Install the plugin <b>GeckoX License for WooCommerce</b> in WordPress (Plugins → Add New → Upload).</li>' .
            '<li>In WooCommerce → GeckoX License enter the license server address <code class="gx-code cursor-pointer" data-copy="' . V::e($server) . '" title="Click to copy">' . V::e($server) . '</code> and the shop secret.</li>' .
            '<li>On each product, choose the <b>GeckoX license</b> type (Lifetime, 1/3/6/12/24 months, Free trial or Renewal).</li>' .
            '<li>When an order is <b>Completed</b>, the key is created here and shown in the order e-mail and My Account. Refunds and cancellations suspend the license.</li></ol>';
        $html .= '<div class="flex flex-wrap gap-3">' . V::form('/admin/settings/woo', '<input type="hidden" name="do" value="generate">' . V::button($hint !== '' ? 'Generate a new secret' : 'Generate shop secret', $hint !== '' ? 'secondary' : 'primary'), '') .
            ($hint !== '' ? V::form('/admin/settings/woo', '<input type="hidden" name="do" value="disconnect">' . V::button('Disconnect shop', 'secondary'), '') : '') . '</div>';
        return V::card($html, 'WooCommerce shop connection');
    }

    private static function wooSecret(): void
    {
        $u = Auth::require('settings.edit');
        if (Http::post('do') === 'disconnect') {
            Shop::disconnect((int) $u['id']);
            Http::flash('The shop is disconnected. Orders are no longer accepted until you generate a new secret.');
            Http::redirect('/admin/settings');
        }
        $secret = Shop::newSecret((int) $u['id']);
        self::out('WooCommerce shop secret', self::wooCard($secret) . '<p class="text-sm">' . V::link('/admin/settings', [], '← Back to System Settings') . '</p>', $u);
    }

    // ================================================================== Orders (GeckoX and WooCommerce, kept apart)
    private static function shopAction(string $a): string
    {
        if ($a === 'lifetime') {
            return 'Lifetime';
        }
        [$k, $n] = array_pad(explode(':', $a, 2), 2, '0');
        return match ($k) {
            'term' => self::monthsText((int) $n),
            'renew' => 'Renewal +' . self::monthsText((int) $n),
            'trial' => 'Trial ' . self::duration((int) $n),
            default => $a,
        };
    }

    /** WooCommerce orders: never mixed with GeckoX (geckox.net) orders. */
    private static function shopOrders(): void
    {
        $u = Auth::require('view');
        $hint = Util::setting('woo_secret_hint', '');
        $note = $hint === '' ? '<div class="mb-4 rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-900">The shop is not connected yet. ' .
            (Auth::can($u, 'settings.edit') ? V::link('/admin/settings', [], 'Set it up in System Settings') . '.' : 'A Super Admin sets it up in System Settings.') . '</div>' : '';
        self::orderList($u, Shop::SOURCE, '/admin/shop', 'WooCommerce Orders', 'Orders from the WooCommerce shop only. Orders placed on the geckox.net website are in ' .
            V::link('/admin/website-orders', [], 'GeckoX orders') . '.', $note, 'No shop orders yet.');
    }

    /** Orders placed on the geckox.net website (Store API): never mixed with WooCommerce orders. */
    private static function websiteOrders(): void
    {
        $u = Auth::require('view');
        $note = Store::ready() && (int) Db::val("SELECT COUNT(*) FROM api_clients WHERE status = 'active'") > 0 ? '' :
            '<div class="mb-4 rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-900">geckox.net is not connected yet. ' .
            (Auth::can($u, 'settings.edit') ? V::link('/admin/integrations', [], 'Create an API key in geckox.net Store') . '.' : 'A Super Admin sets it up in Settings → geckox.net Store.') . '</div>';
        self::orderList($u, Store::SOURCE, '/admin/website-orders', 'GeckoX Orders', 'Orders placed on the geckox.net website only. Orders from the WooCommerce shop are in ' .
            V::link('/admin/shop', [], 'WooCommerce orders') . '.', $note, 'No GeckoX orders yet.');
    }

    private static function orderList(array $u, string $source, string $path, string $title, string $intro, string $note, string $empty): void
    {
        $q = Http::get('q');
        $deleted = Http::get('show') === 'deleted';
        $page = max(1, (int) Http::get('page', '1'));
        $w = 's.source = ? AND s.status ' . ($deleted ? "= 'deleted'" : "NOT IN ('deleted','purged')");
        $p = [$source];
        if ($q !== '') {
            $w .= ' AND (s.order_number LIKE ? OR s.order_ref = ? OR c.name LIKE ? OR c.pharmacy_name LIKE ? OR c.email LIKE ? OR c.mobile LIKE ?)';
            array_push($p, '%' . $q . '%', $q, '%' . $q . '%', '%' . $q . '%', '%' . $q . '%', '%' . $q . '%');
        }
        $total = (int) Db::val("SELECT COUNT(*) FROM shop_orders s LEFT JOIN customers c ON c.id = s.customer_id WHERE $w", $p);
        $list = Db::all("SELECT s.*, l.public_id, c.name AS cname, c.pharmacy_name FROM shop_orders s LEFT JOIN licenses l ON l.id = s.license_id LEFT JOIN customers c ON c.id = s.customer_id
            WHERE $w ORDER BY s.id DESC LIMIT " . self::PER . ' OFFSET ' . (($page - 1) * self::PER), $p);
        $canDelete = !$deleted && Auth::can($u, 'records.delete');
        $canRestore = $deleted && Auth::can($u, 'records.delete');
        $back = '<input type="hidden" name="back" value="' . V::e($path) . '">';
        $modals = '';
        $rows = array_map(function ($r) use ($canDelete, $canRestore, $back, &$modals) {
            $row = [V::e(Util::dt($r['created_at'])), '<span class="font-semibold">#' . V::e($r['order_number']) . '</span>', V::e($r['item_name']), V::e(self::shopAction((string) $r['action'])),
                V::badge($r['status']), $r['license_id'] ? V::link('/admin/licenses/view', ['id' => $r['license_id']], (string) $r['public_id']) : '-',
                $r['customer_id'] && $r['cname'] !== null ? V::link('/admin/customers/view', ['id' => $r['customer_id']], $r['cname'] . ($r['pharmacy_name'] ? ' · ' . $r['pharmacy_name'] : '')) : '-', V::e($r['message'])];
            if ($canDelete) {
                $lic = $r['license_id'] ? '<label class="mb-4 flex items-start gap-3 text-sm"><input type="checkbox" name="with_license" value="1" class="mt-0.5 h-4 w-4"> <span>Also delete license <b>' .
                    V::e((string) $r['public_id']) . '</b> and its devices permanently (for a fake order).</span></label>' : '';
                [$link, $modal] = V::confirmModal('order-' . $r['id'], 'Delete', 'Delete order #' . $r['order_number'] . '?',
                    'It moves to the Deleted tab, where you can restore it. While deleted, the same order can never issue a license. ' .
                    ($r['license_id'] ? 'Its license keeps working unless you tick the box below (a deleted license cannot be restored).' : 'It has no license.'),
                    V::form('/admin/orders/delete', '<input type="hidden" name="ids[]" value="' . (int) $r['id'] . '">' . $back .
                        V::input('reason', 'Reason', 'Fake order', 'text', ['required' => true, 'maxlength' => 150]) . $lic .
                        '<div class="flex justify-end gap-2">' . V::modalCancel() . V::button('Delete order', 'danger') . '</div>', 'space-y-3'));
                $modals .= $modal;
                array_unshift($row, '<input type="checkbox" form="gx-bulk-del" name="ids[]" value="' . (int) $r['id'] . '" class="h-4 w-4" aria-label="Select order #' . V::e($r['order_number']) . '">');
                $row[] = '<div class="flex justify-end">' . $link . '</div>';
            } elseif ($canRestore) {
                $was = self::deletedFrom((string) $r['message']);
                array_unshift($row, '<input type="checkbox" form="gx-bulk-deleted" name="ids[]" value="' . (int) $r['id'] . '" class="h-4 w-4" aria-label="Select order #' . V::e($r['order_number']) . '">');
                [$plink, $pmodal] = V::confirmModal('purge-' . $r['id'], 'Delete forever', 'Delete order #' . $r['order_number'] . ' forever?',
                    'Its details are erased and it cannot be restored. A license it issued is not touched. Only a blank marker of the order line stays, so this order can never issue a license again.',
                    V::form('/admin/orders/purge', '<input type="hidden" name="ids[]" value="' . (int) $r['id'] . '">' . $back .
                        '<div class="flex justify-end gap-2">' . V::modalCancel() . V::button('Delete forever', 'danger') . '</div>', ''));
                $modals .= $pmodal;
                $row[] = '<div class="flex justify-end gap-1.5">' . ($was ? V::form('/admin/orders/restore', '<input type="hidden" name="ids[]" value="' . (int) $r['id'] . '">' . $back .
                    V::button('Restore', 'secondary gx-btn-sm'), '') : '') . $plink . '</div>';
            }
            return $row;
        }, $list);
        $c = fn(string $and = '') => (int) Db::val("SELECT COUNT(*) FROM shop_orders WHERE source = ? AND status NOT IN ('deleted','purged')" . $and, [$source]);
        $kpi = '<div class="mb-6 grid grid-cols-2 gap-4 lg:grid-cols-5">' .
            V::kpi('Order lines', $c(), 'indigo', 'cart') .
            V::kpi('Keys issued', $c(" AND status = 'issued'"), 'green', 'key') .
            V::kpi('Renewals', $c(" AND status = 'renewed'"), 'sky', 'refresh') .
            V::kpi('Trials refused', $c(" AND status = 'refused'"), 'amber', 'alert', 'already had a trial') .
            V::kpi('Refunded / cancelled', $c(" AND status IN ('refunded','cancelled')"), 'red', 'trend') . '</div>';
        $nDeleted = (int) Db::val("SELECT COUNT(*) FROM shop_orders WHERE source = ? AND status = 'deleted'", [$source]);
        $tabs = '<div class="mb-4 flex flex-wrap gap-2 text-sm">' .
            '<a class="gx-btn gx-btn-sm ' . ($deleted ? 'gx-btn-secondary' : 'gx-btn-primary') . '" href="' . V::e(Http::url($path)) . '">Orders</a>' .
            '<a class="gx-btn gx-btn-sm ' . ($deleted ? 'gx-btn-primary' : 'gx-btn-secondary') . '" href="' . V::e(Http::url($path, ['show' => 'deleted'])) . '">Deleted (' . $nDeleted . ')</a></div>';
        $bulk = '';
        if ($canRestore && $list) {
            [$plink, $pmodal] = V::confirmModal('purge-bulk', 'Delete selected forever', 'Delete the selected orders forever?',
                'Tick the orders first. Their details are erased and they cannot be restored. Licenses are not touched.',
                '<div class="flex justify-end gap-2">' . V::modalCancel() . '<button form="gx-bulk-deleted" formaction="' . V::e(Http::url('/admin/orders/purge')) . '" class="gx-btn gx-btn-danger">Delete forever</button></div>');
            $modals .= $pmodal;
            $bulk = '<form id="gx-bulk-deleted" method="post" action="' . V::e(Http::url('/admin/orders/restore')) . '" class="ml-auto flex items-center gap-2 self-end">' . V::csrf() . $back .
                V::button('Restore selected', 'secondary gx-btn-sm') . $plink . '</form>';
        }
        if ($canDelete && $list) {
            [$blink, $bmodal] = V::confirmModal('orders-bulk', 'Delete selected', 'Delete the selected orders?',
                'Tick the orders in the list first. They move to the Deleted tab, where you can restore them. Their licenses keep working.',
                '<form id="gx-bulk-del" method="post" action="' . V::e(Http::url('/admin/orders/delete')) . '" class="space-y-3">' . V::csrf() . $back .
                    V::input('reason', 'Reason', 'Fake order', 'text', ['required' => true, 'maxlength' => 150]) .
                    '<div class="flex justify-end gap-2">' . V::modalCancel() . V::button('Delete selected', 'danger') . '</div></form>');
            $bulk = '<div class="ml-auto self-end">' . $blink . '</div>';
            $modals .= $bmodal;
        }
        $filters = '<div class="mb-4 flex flex-wrap items-end gap-3"><form method="get" class="flex flex-wrap items-end gap-3">' . ($deleted ? '<input type="hidden" name="show" value="deleted">' : '') .
            V::input('q', 'Order number, customer, e-mail or mobile', $q) . V::button('Search', 'secondary') . '</form>' . $bulk . '</div>';
        $head = ['Time', 'Order', 'Item', 'License type', 'Status', 'License', 'Customer', 'Note'];
        if ($canDelete || $canRestore) {
            array_unshift($head, '');
            $head[] = '';
        }
        self::out($title, '<p class="mb-4 text-sm text-gx-muted">' . $intro . '</p>' . $kpi . $note . $tabs . V::card($filters . V::table($head, $rows, $deleted ? 'No deleted orders.' : $empty) .
            V::pager($page, $total, self::PER, array_filter(['q' => $q, 'show' => $deleted ? 'deleted' : '']), $path)) . $modals, $u);
    }

    /**
     * Removes fake or test order lines from the order lists. The row stays (status "deleted") so the shop or geckox.net
     * can never get a license for the same order line again; its stored key is wiped. Optionally deletes the license too.
     */
    private static function ordersDelete(): void
    {
        $u = Auth::require('records.delete');
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))));
        $back = in_array(Http::post('back'), ['/admin/shop', '/admin/website-orders'], true) ? Http::post('back') : '/admin/shop';
        $reason = trim(Http::post('reason'));
        if (!$ids) {
            throw new ApiError('VALIDATION', 'Tick at least one order to delete.');
        }
        if (mb_strlen($reason) < 3) {
            throw new ApiError('VALIDATION', 'Enter a reason (it is recorded in the security log).');
        }
        $withLicense = Http::post('with_license') === '1' && count($ids) === 1;
        $done = 0;
        $licenses = [];
        foreach ($ids as $id) {
            $row = Db::one("SELECT * FROM shop_orders WHERE id = ? AND status <> 'deleted'", [$id]);
            if (!$row) {
                continue;
            }
            if ($withLicense && $row['license_id']) {
                $lic = LicenseService::deleteLicense((int) $row['license_id'], (int) $u['id'], 'Fake order #' . $row['order_number'] . ': ' . $reason);
                $licenses[] = $lic['public_id'];
            }
            $was = $withLicense && $row['license_id'] ? 'cancelled' : (string) $row['status'];        // its license is gone: restoring brings it back as cancelled
            Db::update('shop_orders', ['status' => 'deleted', 'key_enc' => null, 'message' => mb_substr('Deleted by an admin (was ' . $was . '): ' . $reason, 0, 255), 'updated_at' => Util::now()], 'id = ?', [$id]);
            $done++;
        }
        Util::security('warning', 'admin.orders_deleted', ['ids' => $ids, 'deleted' => $done, 'licenses_deleted' => $licenses, 'reason' => mb_substr($reason, 0, 150)], (int) $u['id']);
        Http::flash($done . ' order line' . ($done === 1 ? '' : 's') . ' deleted' . ($licenses ? ', with license ' . implode(', ', $licenses) : '') . '.');
        Http::redirect($back);
    }

    /** The status an order line had before an admin deleted it ("Deleted by an admin (was issued): …"), or null. */
    private static function deletedFrom(string $message): ?string
    {
        return preg_match('/^Deleted by an admin \(was (issued|renewed|refused|refunded|cancelled|pending|error)\)/', $message, $m) ? $m[1] : null;
    }

    /** Brings deleted order lines back to the list with the status they had. */
    private static function ordersRestore(): void
    {
        $u = Auth::require('records.delete');
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))));
        $back = in_array(Http::post('back'), ['/admin/shop', '/admin/website-orders'], true) ? Http::post('back') : '/admin/shop';
        if (!$ids) {
            throw new ApiError('VALIDATION', 'Tick at least one order to restore.');
        }
        $done = 0;
        foreach ($ids as $id) {
            $row = Db::one("SELECT * FROM shop_orders WHERE id = ? AND status = 'deleted'", [$id]);
            $was = $row ? self::deletedFrom((string) $row['message']) : null;
            if ($was === null) {
                continue;
            }
            Db::update('shop_orders', ['status' => $was, 'message' => 'Restored by an admin', 'updated_at' => Util::now()], 'id = ?', [$id]);
            $done++;
        }
        Util::security('info', 'admin.orders_restored', ['ids' => $ids, 'restored' => $done], (int) $u['id']);
        Http::flash($done . ' order line' . ($done === 1 ? '' : 's') . ' restored.');
        Http::redirect($back, ['show' => 'deleted']);
    }

    /**
     * "Delete forever" from the Deleted tab: erases the line's details (name, customer, note, key, license link). The
     * bare order/line reference stays as status "purged", hidden everywhere, so the same order line can never issue a
     * license again. Licenses are not touched.
     */
    private static function ordersPurge(): void
    {
        $u = Auth::require('records.delete');
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))));
        $back = in_array(Http::post('back'), ['/admin/shop', '/admin/website-orders'], true) ? Http::post('back') : '/admin/shop';
        if (!$ids) {
            throw new ApiError('VALIDATION', 'Tick at least one order to delete forever.');
        }
        $done = 0;
        foreach ($ids as $id) {
            $done += Db::q("UPDATE shop_orders SET status = 'purged', order_number = NULL, item_name = NULL, customer_id = NULL, license_id = NULL, key_enc = NULL, message = NULL, updated_at = ?
                WHERE id = ? AND status = 'deleted'", [Util::now(), $id])->rowCount();
        }
        Util::security('warning', 'admin.orders_purged', ['ids' => $ids, 'purged' => $done], (int) $u['id']);
        Http::flash($done . ' order line' . ($done === 1 ? '' : 's') . ' deleted forever.');
        Http::redirect($back, ['show' => 'deleted']);
    }

    private static function settingsSave(): void
    {
        $u = Auth::require('settings.edit');
        $num = ['trial_verify_minutes' => [30, 1440], 'trial_retry_minutes' => [0, 720], 'paid_verify_days' => [1, 30], 'rl_activate_per_hour' => [3, 500], 'require_2fa' => [0, 1]];
        foreach (array_filter(array_map('trim', explode(',', Http::post('admin_ip_allowlist')))) as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                throw new ApiError('VALIDATION', '"' . $ip . '" is not an IP address.');
            }
        }
        if (Http::post('admin_ip_allowlist') !== '' && !in_array(Util::ip(), array_map('trim', explode(',', Http::post('admin_ip_allowlist'))), true)) {
            throw new ApiError('VALIDATION', 'Your own IP (' . Util::ip() . ') is not in the admin IP list: saving it would lock you out.');
        }
        if (Http::post('require_2fa') === '1' && TwoFactor::ready() && !TwoFactor::enabled($u)) {
            throw new ApiError('VALIDATION', 'Turn on two-step sign-in for your own account first (My account), then require it for everyone.');
        }
        $changed = [];
        foreach (self::SETTINGS as $k => $_) {
            $v = mb_substr(Http::post($k), 0, 190);
            if (isset($num[$k])) {
                [$lo, $hi] = $num[$k];
                if (!ctype_digit($v) || (int) $v < $lo || (int) $v > $hi) {
                    throw new ApiError('VALIDATION', self::SETTINGS[$k][0] . " must be between $lo and $hi.");
                }
            }
            if ($v !== Util::setting($k, self::SETTINGS[$k][1])) {
                $changed[$k] = ['from' => Util::setting($k, self::SETTINGS[$k][1]), 'to' => $v];
            }
            Util::saveSetting($k, $v);
        }
        Util::security('info', 'admin.settings_changed', $changed, (int) $u['id']);
        Http::flash('Settings saved.');
        Http::redirect('/admin/settings');
    }
}

final class Mailer
{
    /** Sends a plain-text e-mail with PHP mail() (works on Hostinger once the domain mailbox exists). */
    public static function send(string $to, string $subject, string $body): bool
    {
        $from = (string) Config::get('mail_from', '');
        if ($from === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $headers = 'From: GeckoX Technology <' . $from . ">\r\nContent-Type: text/plain; charset=UTF-8\r\nX-Mailer: GeckoX-License";
        return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers);
    }
}
