<?php
/**
 * Server-rendered admin UI helpers. GeckoX theme: flat, light, green and white.
 * Stylesheet is prebuilt into public/assets/app.css from assets-src/ (Tailwind 3.4;
 * the gx-* component classes live in assets-src/app.css).
 * Every dynamic value goes through e(). No inline script or style (CSP).
 */
declare(strict_types=1);

namespace GeckoX;

final class View
{
    public static function e(mixed $v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Sidebar, arranged like the geckox.net admin: a few top links, then groups (Catalog, Sales, Devices, People, Settings).
     * [group title, items, collapsed by default]. An item is [path, query, label, permission, icon, children?];
     * children show under their parent while the parent or one of them is open, like the geckox.net admin.
     */
    private const NAV = [
        ['', [
            ['/admin', [], 'Dashboard', 'view', 'home'],
        ], false],
        ['Catalog', [
            ['/admin/products', [], 'Products', 'view', 'box', [
                ['/admin/products', ['cat' => 'excel'], 'Excel-based', 'view', 'sheet'],
                ['/admin/products', ['cat' => 'desktop'], 'Desktop software', 'view', 'monitor'],
                ['/admin/products', ['cat' => 'android'], 'Android apps', 'view', 'android'],
                ['/admin/products', ['cat' => 'cloud'], 'Cloud server', 'view', 'cloud'],
                ['/admin/products', ['cat' => 'self_hosted'], 'Self-hosted', 'view', 'server'],
            ]],
            ['/admin/plans', [], 'Plans', 'view', 'layers'],
        ], false],
        ['Sales', [
            ['/admin/conversions', [], 'Reports', 'view', 'chart'],
            ['/admin/licenses', [], 'Licenses', 'view', 'key'],
            ['/admin/subscriptions', [], 'Subscriptions', 'view', 'refresh'],
            ['/admin/trials', [], 'Trials', 'view', 'clock'],
            ['/admin/website-orders', [], 'geckox.net orders', 'view', 'globe'],
            ['/admin/shop', [], 'E-commerce orders', 'view', 'cart'],
        ], false],
        ['Devices', [
            ['/admin/devices', [], 'Devices', 'view', 'monitor'],
            ['/admin/reset-requests', [], 'Reset requests', 'view', 'swap'],
            ['/admin/activations', [], 'Activations', 'view', 'bolt'],
            ['/admin/verification-logs', [], 'Verification logs', 'view', 'check'],
        ], false],
        ['People', [
            ['/admin/customers', [], 'Customers', 'view', 'users'],
            ['/admin/users', [], 'Admin users', 'users.manage', 'user'],
        ], false],
        ['Settings', [
            ['/admin/settings', [], 'Settings', 'settings.edit', 'cog'],
            ['/admin/integrations', [], 'geckox.net Store', 'settings.edit', 'link'],
            ['/admin/security', [], 'Security logs', 'logs.security', 'shield'],
            ['/admin/database', [], 'Database updates', 'settings.edit', 'database'],
        ], true],
    ];

    /** Inline SVG icons (stroke style, 24px grid). */
    public static function icon(string $name, string $cls = 'h-5 w-5'): string
    {
        $p = [
            'home' => 'M3 10.5 12 3l9 7.5V21a1 1 0 0 1-1 1h-5v-7h-6v7H4a1 1 0 0 1-1-1z',
            'users' => 'M16 19v-1a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v1M9 10a3 3 0 1 0 0-6 3 3 0 0 0 0 6zm13 9v-1a4 4 0 0 0-3-3.9M16 4.1a3 3 0 0 1 0 5.8',
            'key' => 'M15 7a4 4 0 1 1-3.9 4.9L3 20v-3l1-1h2v-2h2l1.1-1.1A4 4 0 0 1 15 7zm1 1.5h.01',
            'clock' => 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20zm0-14v4l3 2',
            'layers' => 'm12 2 10 5-10 5L2 7zm-10 10 10 5 10-5M2 17l10 5 10-5',
            'monitor' => 'M3 4h18v12H3zm5 16h8m-4-4v4',
            'phone' => 'M8 2h8a2 2 0 0 1 2 2v16a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2zm3 17h2',
            'android' => 'M5 10h14v7a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2zm2-1a5 5 0 0 1 10 0M8 4 9.5 6.5M16 4l-1.5 2.5M2.5 11v5m19-5v5M9 19v3m6-3v3M10 7.5h.01m3.99 0h.01',
            'refresh' => 'M21 12a9 9 0 0 1-15.5 6.3L3 16m0 5v-5h5M3 12a9 9 0 0 1 15.5-6.3L21 8m0-5v5h-5',
            'swap' => 'M7 16V4m0 0L3 8m4-4 4 4m6 0v12m0 0 4-4m-4 4-4-4',
            'bolt' => 'M13 2 4 14h7l-1 8 9-12h-7z',
            'check' => 'M9 12l2 2 4-4m6 2a9 9 0 1 1-18 0 9 9 0 0 1 18 0z',
            'tick' => 'm5 12.5 4.5 4.5L19 7.5',
            'trend' => 'm3 17 6-6 4 4 8-8m0 0v6m0-6h-6',
            'box' => 'M21 8 12 3 3 8v8l9 5 9-5zM3 8l9 5 9-5m-9 5v8',
            'grid' => 'M4 4h16v16H4zM4 9.3h16M4 14.6h16M9.3 4v16M14.6 4v16',
            'sheet' => 'M6 3h9l4 4v14H6zM14 3v5h5M9.5 11l5 6m0-6-5 6',
            'server' => 'M4 4h16v6H4zm0 10h16v6H4zm3-7h.01M7 17h.01',
            'cloud' => 'M7 18a4.5 4.5 0 0 1-.6-9 6 6 0 0 1 11.6 1.5A3.75 3.75 0 0 1 17.5 18z',
            'shield' => 'M12 3 4 6v6c0 5 3.4 8.5 8 9 4.6-.5 8-4 8-9V6z',
            'shieldok' => 'M12 3 4 6v6c0 5 3.4 8.5 8 9 4.6-.5 8-4 8-9V6zm-3.5 9 2.5 2.5 4.5-5',
            'user' => 'M20 21a8 8 0 0 0-16 0m8-10a4 4 0 1 0 0-8 4 4 0 0 0 0 8z',
            'cog' => 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6zm7.4-3a7.4 7.4 0 0 0-.1-1.2l2-1.6-2-3.4-2.4 1a7.4 7.4 0 0 0-2-1.2L14.5 3h-5l-.4 2.6a7.4 7.4 0 0 0-2 1.2l-2.4-1-2 3.4 2 1.6a7.4 7.4 0 0 0 0 2.4l-2 1.6 2 3.4 2.4-1a7.4 7.4 0 0 0 2 1.2l.4 2.6h5l.4-2.6a7.4 7.4 0 0 0 2-1.2l2.4 1 2-3.4-2-1.6c.1-.4.1-.8.1-1.2z',
            'database' => 'M4 6c0-1.7 3.6-3 8-3s8 1.3 8 3-3.6 3-8 3-8-1.3-8-3zm0 0v12c0 1.7 3.6 3 8 3s8-1.3 8-3V6M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3',
            'alert' => 'M12 9v4m0 4h.01M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z',
            'info' => 'M12 16v-4m0-4h.01M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0z',
            'plus' => 'M12 5v14M5 12h14',
            'download' => 'M12 3v12m0 0-4-4m4 4 4-4M4 17v3h16v-3',
            'cart' => 'M3 4h2l2.4 11.2a2 2 0 0 0 2 1.6h7.7a2 2 0 0 0 2-1.5L21 8H6.2M10 20.5h.01M17 20.5h.01',
            'trash' => 'M4 7h16M10 11v6m4-6v6M6 7l1 13a1 1 0 0 0 1 1h8a1 1 0 0 0 1-1l1-13M9 7V4h6v3',
            'logout' => 'M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4M10 17l5-5-5-5m5 5H3',
            'chevron' => 'm9 6 6 6-6 6',
            'down' => 'm6 9 6 6 6-6',
            'up' => 'M12 19V5m-6 6 6-6 6 6',
            'chevronup' => 'm18 15-6-6-6 6',
            'globe' => 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20zM2 12h20M12 2a15 15 0 0 1 0 20 15 15 0 0 1 0-20z',
            'right' => 'M5 12h14m-5-5 5 5-5 5',
            'edit' => 'M4 20h4L19 9l-4-4L4 16zm9-13 4 4',
            'copy' => 'M9 9h10a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1H9a1 1 0 0 1-1-1V10a1 1 0 0 1 1-1zM5 15H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v1',
            'menu' => 'M4 6h16M4 12h16M4 18h16',
            'arrow' => 'M5 12h14m-6-6 6 6-6 6',
            'search' => 'm21 21-4.3-4.3M10.5 18a7.5 7.5 0 1 0 0-15 7.5 7.5 0 0 0 0 15z',
            'bell' => 'M6 8a6 6 0 1 1 12 0c0 7 3 8 3 8H3s3-1 3-8m4 12a2 2 0 0 0 4 0',
            'calendar' => 'M4 6h16v15H4zm0 5h16M8 3v4m8-4v4',
            'wallet' => 'M3 7h16a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2zm0 0 2.5-3H17v3m-1 7h.01',
            'chart' => 'M5 20V10m7 10V4m7 16v-7',
            'pie' => 'M12 3a9 9 0 1 0 9 9h-9zm3-1v7h7a7 7 0 0 0-7-7z',
            'link' => 'M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1',
            'lock' => 'M6 11h12v10H6zm2 0V8a4 4 0 1 1 8 0v3m-4 4v2',
            'x' => 'M6 6l12 12M18 6 6 18',
        ][$name] ?? 'M12 12h.01';

        return '<svg class="' . self::e($cls) . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . $p . '"/></svg>';
    }

    /** The GeckoX mark: an open hexagon that closes into a G. */
    public static function logoMark(string $cls = 'h-10 w-10'): string
    {
        // Each mark gets its own gradient id: when two share one and the first sits in a hidden block, Chrome paints the second blank.
        static $n = 0;
        $id = 'gxm' . ++$n;

        return '<svg class="' . self::e($cls) . '" viewBox="0 0 40 40" aria-hidden="true"><defs><linearGradient id="' . $id . '" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#2BD58F"/><stop offset="1" stop-color="#0F8F62"/></linearGradient></defs>' .
            '<path d="M31.5 11.2 20 4.6 7.6 11.7v14.6L20 33.4l12.4-7.1v-7.6H21.2" fill="none" stroke="url(#' . $id . ')" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"/></svg>';
    }

    /** Which nav entry is active: longest matching path, then the most matching query values. */
    private static function activeKey(): string
    {
        $current = (string) strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?');
        $best = '';
        $score = -1;
        $walk = function (array $items) use (&$walk, $current, &$best, &$score): void {
            foreach ($items as $it) {
                if (isset($it[5])) {
                    $walk($it[5]);
                }
                [$path, $q] = $it;
                $u = Http::url($path);
                $pathOk = $current === $u || ($path !== '/admin' && str_starts_with($current, $u . '/'));
                if (!$pathOk) {
                    continue;
                }
                $match = 0;
                foreach ($q as $k => $v) {
                    if ((string) ($_GET[$k] ?? '') !== $v) {
                        continue 2;
                    }
                    $match++;
                }
                $s = strlen($u) * 10 + $match;
                if ($s > $score) {
                    $score = $s;
                    $best = $path . '?' . http_build_query($q);
                }
            }
        };
        foreach (self::NAV as [, $items]) {
            $walk($items);
        }

        return $best;
    }

    private static function navHtml(array $user): string
    {
        $active = self::activeKey();
        $key = fn (array $it): string => $it[0] . '?' . http_build_query($it[1]);
        $link = function (array $it) use ($active, $key): string {
            $on = $active === $key($it);

            return '<a class="gx-nav-item' . ($on ? ' is-active' : '') . '"' . ($on ? ' aria-current="page"' : '') . ' href="' . self::e(Http::url($it[0], $it[1])) . '">' .
                self::icon($it[4], 'h-6 w-6 shrink-0') . '<span>' . self::e($it[2]) . '</span></a>';
        };
        $html = '';
        foreach (self::NAV as [$section, $items, $collapsed]) {
            $inner = '';
            $hasActive = false;
            foreach ($items as $it) {
                if (!Auth::can($user, $it[3])) {
                    continue;
                }
                $kids = array_values(array_filter($it[5] ?? [], fn ($c) => Auth::can($user, $c[3])));
                $open = $active === $key($it) || in_array($active, array_map($key, $kids), true);
                $hasActive = $hasActive || $open;
                $inner .= $link($it);
                if ($kids && $open) {
                    $inner .= '<div class="gx-nav-sub">' . implode('', array_map($link, $kids)) . '</div>';
                }
            }
            if ($inner === '') {
                continue;
            }
            if ($section === '' && Store::websiteSignInOn()) {     // like "License server" in the geckox.net admin
                // In the GeckoX Admin's own colour (spark), so it reads as "go to the other admin".
                $inner .= '<a class="gx-nav-switch" href="' . self::e(Http::url('/admin/to-website')) . '" target="_blank" rel="noopener">' . self::icon('globe', 'h-6 w-6 shrink-0') .
                    '<span class="flex-1">Open GeckoX Admin</span>' . self::icon('arrow', 'h-4 w-4 shrink-0 -rotate-45') . '</a>';
            }
            $list = '<div class="gx-nav-list">' . $inner . '</div>';
            $html .= $section === ''
                ? '<div class="gx-nav-group-sec">' . $list . '</div>'
                : '<details class="gx-nav-group-sec"' . ($collapsed && !$hasActive ? '' : ' open') . '><summary class="gx-nav-section"><span>' . self::e($section) . '</span>' .
                    self::icon('chevronup', 'h-5 w-5 shrink-0') . '</summary>' . $list . '</details>';
        }

        return $html;
    }

    /**
     * Things that need a person: open device-reset requests, licenses about to end, flagged
     * subscriptions, recent security warnings, store deliveries that keep failing.
     * Each entry: [icon, tone, text, path, query]. A handful of indexed COUNT queries per page.
     */
    public static function notifications(array $u): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $now = Util::now();
        $out = [];
        $n = fn (string $sql, array $p = []) => (int) Db::val($sql, $p);
        try {
            if (Auth::can($u, 'resets.handle') && ($c = $n("SELECT COUNT(*) FROM reset_requests WHERE status = 'open'"))) {
                $out[] = ['swap', 'sun', $c . ' device reset request(s) waiting', '/admin/reset-requests', []];
            }
            if ($c = $n("SELECT COUNT(*) FROM licenses WHERE type = 'term' AND status = 'active' AND expires_at > ? AND expires_at <= ?", [$now, $now + 7 * 86400])) {
                $out[] = ['calendar', 'sun', $c . ' license(s) end within 7 days', '/admin/licenses', ['ending' => '7']];
            }
            // Ended in the last 30 days and not renewed: these are the ones to call
            if ($c = $n("SELECT COUNT(*) FROM licenses WHERE type = 'term' AND (status = 'expired' OR status = 'active') AND expires_at > ? AND expires_at <= ?", [$now - 30 * 86400, $now])) {
                $out[] = ['alert', 'coral', $c . ' license(s) ended in the last 30 days', '/admin/licenses', ['status' => 'expired']];
            }
            if ($c = $n("SELECT COUNT(*) FROM licenses WHERE type = 'trial' AND status = 'active' AND trial_expires_at > ? AND trial_expires_at <= ?", [$now, $now + 86400])) {
                $out[] = ['clock', 'leaf', $c . ' trial(s) end within 24 hours', '/admin/trials', ['ending' => '1']];
            }
            if ($c = $n('SELECT COUNT(*) FROM licenses WHERE flagged_at > 0')) {
                $out[] = ['alert', 'coral', $c . ' subscription(s) flagged for review', '/admin/subscriptions', ['flagged' => '1']];
            }
            if (Auth::can($u, 'logs.security') && ($c = $n("SELECT COUNT(*) FROM security_log WHERE severity <> 'info' AND at > ?", [$now - 86400]))) {
                $out[] = ['shield', 'coral', $c . ' security warning(s) in the last 24 hours', '/admin/security', []];
            }
            if (Auth::can($u, 'settings.edit') && Store::ready() && ($c = $n("SELECT COUNT(*) FROM webhook_outbox WHERE status = 'failed'"))) {
                $out[] = ['link', 'coral', $c . ' webhook(s) to geckox.net failed', '/admin/integrations', []];
            }
        } catch (\Throwable) {
            // a missing column on a half-migrated database must never break the page
        }

        return $cache = $out;
    }

    private static function asset(string $file): string
    {
        $f = GECKOX_APP_ROOT . '/public/assets/' . $file;

        return Http::url('/assets/' . $file) . '?v=' . (is_file($f) ? substr(md5((string) filemtime($f) . filesize($f)), 0, 8) : '1');   // new version = new URL
    }

    private static function head(string $title): string
    {
        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">' .
            '<meta name="robots" content="noindex, nofollow"><meta name="theme-color" content="#0A211F"><title>License Server · ' . self::e($title) . '</title>' .
            '<link rel="preload" href="' . self::e(Http::url('/assets/fonts/outfit-latin-500-normal.woff2')) . '" as="font" type="font/woff2" crossorigin>' .
            '<link rel="preload" href="' . self::e(Http::url('/assets/fonts/outfit-latin-600-normal.woff2')) . '" as="font" type="font/woff2" crossorigin>' .
            '<link rel="stylesheet" href="' . self::e(self::asset('app.css')) . '"><link rel="icon" type="image/svg+xml" href="' . self::e(Http::url('/assets/favicon.svg')) . '">' .
            '<script src="' . self::e(self::asset('app.js')) . '" defer></script></head>';
    }

    private static function flashHtml(): string
    {
        $f = Http::flash();
        if (!$f) {
            return '';
        }
        $cls = $f[0] === 'ok' ? 'border-gx-accent/40 bg-gx-mint text-gx-forest' : 'border-amber-300 bg-amber-50 text-amber-900';

        return '<div role="status" class="mb-5 flex items-start gap-3 rounded-xl border px-4 py-3 text-sm ' . $cls . '">' . self::icon($f[0] === 'ok' ? 'check' : 'alert', 'mt-0.5 h-5 w-5 shrink-0') . '<div>' . self::e($f[1]) . '</div></div>';
    }

    /**
     * Full page. $actions is shown on the right of the page heading (filters, period picker, main buttons).
     */
    public static function page(string $title, string $body, ?array $user, string $lead = '', string $actions = ''): string
    {
        if (!$user) {
            return self::authPage($title, $body, $lead);
        }
        $nav = self::navHtml($user);
        $tz = (string) Config::get('display_timezone', 'Asia/Dhaka');
        $side = '<aside class="gx-side" id="gx-side" aria-label="Sidebar"><div class="gx-side-scroll">' .
            '<a href="' . self::e(Http::url('/admin')) . '" class="gx-logo">' . self::logoMark('h-11 w-11 shrink-0') .
            '<div><div class="gx-logo-word">geckox</div><div class="gx-app-tag">License Server</div></div></a>' .
            '<nav aria-label="Main">' . $nav . '</nav></div>' .
            '<div class="gx-side-foot">© ' . date('Y') . ' GeckoX Technology<div class="mt-1 flex items-center gap-2"><span class="gx-dot"></span>Times shown in ' . self::e($tz) . '</div></div></aside>' .
            '<div class="gx-scrim" data-nav-close></div>';

        $initials = strtoupper(implode('', array_map(fn ($w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/', trim((string) $user['name'])) ?: ['A'], 0, 2))));
        $notes = self::notifications($user);
        $noteHtml = '';
        foreach ($notes as [$ic, $tone, $text, $path, $q]) {
            $noteHtml .= '<a href="' . self::e(Http::url($path, $q)) . '"><span class="grid h-8 w-8 shrink-0 place-items-center rounded-full gx-tone-' . $tone . '">' . self::icon($ic, 'h-4 w-4') . '</span><span>' . self::e($text) . '</span></a>';
        }
        $bell = '<details class="gx-menu"><summary class="gx-iconbtn" aria-label="Notifications">' . self::icon('bell', 'h-[22px] w-[22px]') .
            ($notes ? '<span class="gx-count">' . count($notes) . '</span>' : '') . '</summary><div class="gx-pop w-80"><div class="gx-pop-head">Needs attention</div>' .
            ($noteHtml ?: '<p class="px-4 py-6 text-center text-sm text-gx-muted">All clear. Nothing needs you right now.</p>') . '</div></details>';
        $new = '';
        if (Auth::can($user, 'customers.edit') || Auth::can($user, 'licenses.create')) {
            $new = '<details class="gx-menu hidden sm:block"><summary class="gx-btn gx-btn-primary gx-btn-sm !py-2">' . self::icon('plus', 'h-4 w-4') . 'New</summary><div class="gx-pop w-60">' .
                (Auth::can($user, 'customers.edit') ? '<a href="' . self::e(Http::url('/admin/customers/edit')) . '">' . self::icon('users', 'h-4 w-4') . 'Customer</a>' : '') .
                (Auth::can($user, 'licenses.create') ? '<a href="' . self::e(Http::url('/admin/customers/assign', ['cat' => Catalog::EXCEL])) . '">' . self::icon('key', 'h-4 w-4') . 'Device license</a>' .
                    '<a href="' . self::e(Http::url('/admin/customers/assign', ['mode' => 'trial'])) . '">' . self::icon('clock', 'h-4 w-4') . 'Trial</a>' .
                    '<a href="' . self::e(Http::url('/admin/customers/assign', ['cat' => Catalog::CLOUD])) . '">' . self::icon('refresh', 'h-4 w-4') . 'Subscription</a>' : '') . '</div></details>';
        }
        $who = '<details class="gx-menu"><summary class="flex cursor-pointer items-center gap-3 rounded-full py-1 pl-1 pr-2 hover:bg-white">' .
            '<span class="gx-avatar">' . self::e($initials) . '</span><span class="hidden text-left leading-tight md:block"><span class="block text-sm font-semibold text-gx-ink">' . self::e($user['name']) .
            '</span><span class="block text-xs text-gx-muted">' . self::e(Auth::ROLES[$user['role']] ?? $user['role']) . '</span></span>' . self::icon('down', 'hidden h-4 w-4 text-gx-muted md:block') . '</summary>' .
            '<div class="gx-pop w-60"><div class="border-b border-gx-line px-4 py-3"><div class="truncate text-sm font-semibold">' . self::e($user['name']) . '</div><div class="truncate text-xs text-gx-muted">' . self::e($user['email']) . '</div></div>' .
            '<a href="' . self::e(Http::url('/admin/account')) . '">' . self::icon('user', 'h-4 w-4') . 'My account</a>' .
            '<a href="' . self::e(Http::url('/admin/account')) . '#two-step">' . self::icon('lock', 'h-4 w-4') . 'Two-step sign-in' . (empty($user['totp_enabled_at']) ? ' <span class="ml-auto rounded-full bg-gx-sunsoft px-2 py-0.5 text-[10px] font-semibold text-[#B4650A]">Off</span>' : ' <span class="ml-auto rounded-full bg-gx-mint px-2 py-0.5 text-[10px] font-semibold text-gx-green">On</span>') . '</a>' .
            '<form method="post" action="' . self::e(Http::url('/admin/logout')) . '" class="border-t border-gx-line">' . self::csrf() . '<button class="gx-pop-item">' . self::icon('logout', 'h-4 w-4') . 'Log out</button></form></div></details>';
        $top = '<header class="gx-top"><button type="button" class="gx-iconbtn lg:hidden" data-nav-toggle aria-controls="gx-side" aria-label="Open menu">' . self::icon('menu', 'h-6 w-6') . '</button>' .
            '<form method="get" action="' . self::e(Http::url('/admin/search')) . '" class="gx-search" role="search">' . self::icon('search') .
            '<input type="search" name="q" value="' . self::e($_SERVER['REQUEST_URI'] !== null && str_starts_with((string) strtok((string) $_SERVER['REQUEST_URI'], '?'), Http::url('/admin/search')) ? Http::get('q') : '') . '" placeholder="Search customers, licenses, keys, products…" autocomplete="off" aria-label="Search" data-search>' .
            '<kbd class="gx-kbd">/</kbd></form><div class="ml-auto flex items-center gap-1 sm:gap-2">' . $new . $bell . $who . '</div></header>';
        $head = '<div class="gx-pagehead"><div class="min-w-0"><h1 class="gx-h1">' . self::e($title) . '</h1>' . ($lead !== '' ? '<p class="gx-lead">' . $lead . '</p>' : '') . '</div>' .
            ($actions !== '' ? '<div class="flex flex-wrap items-center gap-2">' . $actions . '</div>' : '') . '</div>';

        return self::head($title) . '<body><div class="gx-shell">' . $side . '<div class="gx-main">' . $top .
            '<main class="gx-content">' . self::flashHtml() . $head . $body . '</main><div id="gx-live" class="sr-only" aria-live="polite"></div>' .
            '<footer class="gx-footer lg:hidden">© ' . date('Y') . ' GeckoX Technology · Times shown in ' . self::e($tz) . '</footer></div></div></body></html>';
    }

    /** Sign-in, password reset and error pages: brand panel on the left, form on the right. */
    private static function authPage(string $title, string $body, string $lead): string
    {
        $side = '<aside class="gx-auth-side"><div class="flex items-center gap-3">' . self::logoMark('h-12 w-12') . '<div><div class="gx-logo-word">geckox</div><div class="gx-app-tag">License Server</div></div></div>' .
            '<div class="max-w-md"><p class="text-3xl font-semibold leading-snug">Every key, device and subscription in one place.</p>' .
            '<p class="mt-4 text-sm leading-relaxed text-white/65">Issue licenses, watch activations and keep geckox.net orders in sync. Signed tokens, hashed keys and a full audit trail behind every click.</p></div>' .
            '<div class="text-xs text-white/45">© ' . date('Y') . ' GeckoX Technology</div>' .
            '<svg class="pointer-events-none absolute -bottom-24 -right-24 h-96 w-96 text-white/[0.04]" viewBox="0 0 40 40" aria-hidden="true"><path d="M31.5 11.2 20 4.6 7.6 11.7v14.6L20 33.4l12.4-7.1v-7.6H21.2" fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"/></svg></aside>';
        $main = '<main class="gx-auth-main"><div class="w-full max-w-sm"><div class="mb-8 flex items-center gap-3 lg:hidden">' . self::logoMark('h-10 w-10') . '<span class="text-2xl font-bold text-gx-ink">geckox</span></div>' .
            '<h1 class="text-2xl font-bold text-gx-ink">' . self::e($title) . '</h1>' . ($lead !== '' ? '<p class="mt-1 text-sm text-gx-muted">' . $lead . '</p>' : '') .
            '<div class="mt-6">' . self::flashHtml() . $body . '</div></div></main>';

        return self::head($title) . '<body><div class="gx-auth">' . $side . $main . '</div></body></html>';
    }

    /**
     * A value the admin must copy (license key, one-time code, secret): click the box or the Copy button.
     * $size: 'xl' for keys, 'lg' for codes, 'sm' for long values (public key, links).
     */
    public static function copyBox(string $value, string $size = 'xl', string $label = 'Copy'): string
    {
        $text = ['xl' => 'text-lg font-semibold tracking-wide sm:text-xl', 'lg' => 'text-2xl font-semibold tracking-widest', 'sm' => 'text-xs'][$size] ?? 'text-base';

        return '<div class="gx-copybox" data-copy="' . self::e($value) . '" role="button" tabindex="0" title="Click to copy">' .
            '<code data-copy-text class="min-w-0 flex-1 select-all break-all font-mono text-gx-forest ' . $text . '">' . self::e($value) . '</code>' .
            '<span class="gx-btn gx-btn-primary gx-btn-sm shrink-0">' . self::icon('copy', 'h-3.5 w-3.5') . '<span data-copy-label="' . self::e($label) . '">' . self::e($label) . '</span></span></div>';
    }

    public static function csrf(): string
    {
        return '<input type="hidden" name="_csrf" value="' . self::e(Auth::csrf()) . '">';
    }

    public static function card(string $inner, string $title = '', string $actions = '', string $icon = '', string $cls = ''): string
    {
        $head = $title !== '' || $actions !== '' ? '<div class="mb-4 flex flex-wrap items-center justify-between gap-3"><h2 class="flex items-center gap-2.5 text-base font-semibold text-gx-ink">' .
            ($icon !== '' ? self::icon($icon, 'h-5 w-5 text-gx-green') : '') . self::e($title) . '</h2>' . ($actions !== '' ? '<div class="flex flex-wrap items-center gap-2">' . $actions . '</div>' : '') . '</div>' : '';

        return '<section class="gx-card' . ($cls !== '' ? ' ' . $cls : '') . '">' . $head . $inner . '</section>';
    }

    /** Small "View all →" pill for card headers. */
    public static function viewAll(string $path, array $q = [], string $text = 'View all'): string
    {
        return '<a class="gx-pill-link" href="' . self::e(Http::url($path, $q)) . '">' . self::e($text) . self::icon('right', 'h-3.5 w-3.5') . '</a>';
    }

    /** $rows: list of lists; cells are already-escaped HTML strings. */
    public static function table(array $headers, array $rows, string $empty = 'Nothing to show.'): string
    {
        if (!$rows) {
            return '<div class="rounded-xl border border-dashed border-gx-line bg-gx-paper/60 px-4 py-8 text-center text-sm text-gx-muted">' . self::e($empty) . '</div>';
        }
        $h = '';
        foreach ($headers as $x) {
            $h .= '<th scope="col">' . self::e($x) . '</th>';
        }
        $b = '';
        foreach ($rows as $r) {
            $b .= '<tr>';
            foreach ($r as $c) {
                $c = (string) $c;
                $b .= '<td' . (preg_match('/^\d{2}-\d{2}-\d{4}( \d{2}:\d{2})?$/', $c) ? ' class="whitespace-nowrap"' : '') . '>' . $c . '</td>';
            }
            $b .= '</tr>';
        }

        return '<div class="-mx-1 overflow-x-auto px-1"><table class="gx-table"><thead><tr>' . $h . '</tr></thead><tbody>' . $b . '</tbody></table></div>';
    }

    private const GOOD = 'bg-gx-mint text-gx-green';
    private const WAIT = 'bg-gx-sunsoft text-[#B4650A] ring-1 ring-inset ring-[#F8D9AE]';
    private const ALERT = 'bg-gx-coralsoft text-[#C2412A] ring-1 ring-inset ring-[#F6CFC4]';
    private const DONE = 'bg-gx-paper text-gx-muted ring-1 ring-inset ring-gx-line';
    private const KIND = 'bg-white text-gx-ink ring-1 ring-inset ring-gx-line';

    public static function badge(string $status): string
    {
        $map = ['active' => self::GOOD, 'ok' => self::GOOD, 'used' => self::GOOD, 'issued' => self::GOOD, 'renewed' => self::GOOD, 'approved' => self::GOOD, 'converted' => self::GOOD,
            'suspended' => self::WAIT, 'open' => self::WAIT, 'grace' => self::WAIT, 'refused' => self::WAIT, 'warning' => self::WAIT, 'pending' => self::WAIT,
            'revoked' => self::ALERT, 'critical' => self::ALERT, 'flagged' => self::ALERT,
            'expired' => self::DONE, 'deactivated' => self::DONE, 'rejected' => self::DONE, 'disabled' => self::DONE, 'refunded' => self::DONE, 'cancelled' => self::DONE,
            'deleted' => self::DONE, 'retired' => self::DONE, 'info' => self::DONE, 'failed' => self::ALERT, 'sent' => self::GOOD, 'queued' => self::WAIT,
            'lifetime' => self::KIND, 'term' => self::KIND, 'subscription' => self::KIND, 'trial' => self::KIND];
        $labels = ['term' => 'fixed period'];

        return '<span class="inline-flex items-center whitespace-nowrap rounded-full px-2.5 py-0.5 text-xs font-semibold ' . ($map[$status] ?? self::DONE) . '">' . self::e($labels[$status] ?? $status) . '</span>';
    }

    /** Category chip: Excel-Based / Cloud Server / Self-Hosted. */
    public static function category(string $cat): string
    {
        return '<span class="gx-chip">' . self::icon(Catalog::icon($cat), 'h-3.5 w-3.5 text-gx-green') . self::e(Catalog::label($cat)) . '</span>';
    }

    /** Chips for every category a product is listed under. */
    public static function productCategories(array $product): string
    {
        return implode(' ', array_map([self::class, 'category'], Catalog::categoriesOf($product)));
    }

    public static function link(string $path, array $q, string $text): string
    {
        return '<a class="gx-link" href="' . self::e(Http::url($path, $q)) . '">' . self::e($text) . '</a>';
    }

    public static function btnLink(string $path, array $q, string $text, string $kind = 'primary', string $icon = ''): string
    {
        return '<a class="gx-btn gx-btn-' . self::e($kind) . '" href="' . self::e(Http::url($path, $q)) . '">' . ($icon !== '' ? self::icon($icon, 'h-4 w-4') : '') . self::e($text) . '</a>';
    }

    private static function help(string $help): string
    {
        return $help !== '' ? '<span class="gx-help">' . self::e($help) . '</span>' : '';
    }

    public static function input(string $name, string $label, string $value = '', string $type = 'text', array $attrs = [], string $help = ''): string
    {
        $a = '';
        foreach ($attrs as $k => $v) {
            $a .= ' ' . $k . ($v === true ? '' : '="' . self::e($v) . '"');
        }

        return '<label class="block"><span class="gx-label">' . self::e($label) . '</span>
            <input class="gx-input" type="' . self::e($type) . '" name="' . self::e($name) . '" value="' . self::e($value) . '"' . $a . '>' . self::help($help) . '</label>';
    }

    public static function textarea(string $name, string $label, string $value = '', bool $required = false, string $help = '', int $rows = 2): string
    {
        return '<label class="block"><span class="gx-label">' . self::e($label) . '</span>
            <textarea class="gx-input" rows="' . $rows . '" name="' . self::e($name) . '"' . ($required ? ' required' : '') . '>' . self::e($value) . '</textarea>' . self::help($help) . '</label>';
    }

    public static function select(string $name, string $label, array $options, string $selected = '', string $help = '', array $attrs = []): string
    {
        $o = '';
        foreach ($options as $v => $t) {
            if (is_array($t)) {                                // optgroup: label => [value => text]
                $o .= '<optgroup label="' . self::e($v) . '">';
                foreach ($t as $gv => $gt) {
                    $o .= '<option value="' . self::e($gv) . '"' . ((string) $gv === $selected ? ' selected' : '') . '>' . self::e($gt) . '</option>';
                }
                $o .= '</optgroup>';
                continue;
            }
            $o .= '<option value="' . self::e($v) . '"' . ((string) $v === $selected ? ' selected' : '') . '>' . self::e($t) . '</option>';
        }
        $a = '';
        foreach ($attrs as $k => $v) {
            $a .= ' ' . $k . ($v === true ? '' : '="' . self::e($v) . '"');
        }

        return '<label class="block"><span class="gx-label">' . self::e($label) . '</span>
            <select class="gx-input" name="' . self::e($name) . '"' . $a . '>' . $o . '</select>' . self::help($help) . '</label>';
    }

    public static function button(string $text, string $kind = 'primary', string $extra = ''): string
    {
        $kind = ['success' => 'primary'][$kind] ?? $kind;

        return '<button class="gx-btn gx-btn-' . self::e($kind) . '"' . $extra . '>' . self::e($text) . '</button>';
    }

    public static function form(string $action, string $inner, string $cls = 'space-y-4'): string
    {
        return '<form method="post" action="' . self::e(Http::url($action)) . '" class="' . $cls . '">' . self::csrf() . $inner . '</form>';
    }

    /**
     * Tabs as links: $options value => label. The current value comes from $param.
     */
    public static function tabs(string $path, string $param, array $options, string $current, array $keep = []): string
    {
        $out = '<nav class="gx-tabs">';
        foreach ($options as $v => $label) {
            $q = array_filter($keep + [$param => (string) $v], fn ($x) => $x !== '' && $x !== null);
            $out .= '<a class="gx-tab' . ((string) $v === $current ? ' is-active' : '') . '" href="' . self::e(Http::url($path, $q)) . '">' . $label . '</a>';
        }

        return $out . '</nav>';
    }

    /**
     * Confirmation modal (CSS :target, no script). Returns [trigger link, modal markup].
     * $form is a complete form (use View::form) whose submit button is the confirm action.
     */
    public static function confirmModal(string $id, string $trigger, string $title, string $message, string $form, string $triggerKind = 'danger-outline'): array
    {
        $id = 'confirm-' . preg_replace('/[^a-z0-9-]/', '-', strtolower($id));
        $link = '<a href="#' . $id . '" class="gx-btn gx-btn-sm gx-btn-' . self::e($triggerKind) . '">' . self::icon('trash', 'h-3.5 w-3.5') . self::e($trigger) . '</a>';
        $modal = '<div id="' . $id . '" class="gx-modal" role="dialog" aria-modal="true" aria-labelledby="' . $id . '-t"><div class="gx-modal-panel">' .
            '<div class="mb-3 flex items-center gap-3"><span class="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-red-50 text-gx-danger">' . self::icon('trash') . '</span>' .
            '<h3 id="' . $id . '-t" class="text-lg font-semibold text-gx-ink">' . self::e($title) . '</h3></div>' .
            '<div class="mb-5 text-sm leading-relaxed text-gx-muted">' . $message . '</div>' . $form . '</div></div>';

        return [$link, $modal];
    }

    /** Cancel link for a confirmation modal. */
    public static function modalCancel(): string
    {
        return '<a href="#" class="gx-btn gx-btn-secondary">Cancel</a>';
    }

    /** Tones for stat cards and icon discs. */
    private const TONE_MAP = ['green' => 'green', 'leaf' => 'leaf', 'sky' => 'sky', 'amber' => 'sun', 'sun' => 'sun', 'slate' => 'green', 'coral' => 'coral', 'teal' => 'teal'];

    /** Compact figure card used on list screens (Trials, Subscriptions…). */
    public static function kpi(string $label, string|int $value, string $tone = 'green', string $icon = '', string $sub = ''): string
    {
        $t = self::TONE_MAP[$tone] ?? 'green';

        return '<div class="rounded-2xl border border-gx-line/70 bg-white p-4 shadow-card"><div class="flex items-center gap-3.5">' .
            ($icon !== '' ? '<div class="grid h-11 w-11 shrink-0 place-items-center rounded-full gx-tone-' . $t . '">' . self::icon($icon, 'h-5 w-5') . '</div>' : '') .
            '<div class="min-w-0"><div class="text-xs font-medium text-gx-muted">' . self::e($label) . '</div>' .
            '<div class="mt-0.5 text-2xl font-bold text-gx-ink">' . self::e($value) . '</div>' . ($sub !== '' ? '<div class="mt-0.5 truncate text-xs text-gx-muted">' . self::e($sub) . '</div>' : '') . '</div></div></div>';
    }

    /** Change against the previous period: "↑ 12%", "↓ 3%" or "→ 0%". */
    public static function delta(?float $pct): string
    {
        if ($pct === null) {
            return '<span class="gx-delta gx-delta-flat" title="No data in the previous period">' . self::icon('right', 'h-3.5 w-3.5') . 'new</span>';
        }
        $r = (int) round($pct);
        [$cls, $ic] = $r > 0 ? ['gx-delta-up', 'up'] : ($r < 0 ? ['gx-delta-down', 'up'] : ['gx-delta-flat', 'right']);

        return '<span class="gx-delta ' . $cls . '" title="Compared with the previous period of the same length">' . self::icon($ic, 'h-3.5 w-3.5' . ($r < 0 ? ' rotate-180' : '')) . abs($r) . '%</span>';
    }

    /**
     * Headline stat card from the overview: tinted card, icon disc, big number, change, sparkline along the bottom.
     * $tone: green | leaf | sky | sun. $series: daily values for the sparkline.
     */
    public static function stat(string $label, string|int $value, string $tone, string $icon, ?float $delta, array $series, string $href = ''): string
    {
        $t = self::TONE_MAP[$tone] ?? 'green';
        $color = ['green' => 'text-gx-leaf', 'leaf' => 'text-gx-leaf', 'sky' => 'text-gx-sky', 'sun' => 'text-gx-sun', 'coral' => 'text-gx-coral', 'teal' => 'text-gx-teal'][$t];
        $tag = $href !== '' ? 'a href="' . self::e($href) . '"' : 'div';

        return '<' . $tag . ' class="gx-stat gx-stat-' . $t . ' block transition hover:shadow-lift"><div class="flex items-start gap-4">' .
            '<div class="gx-stat-icon gx-tone-' . $t . '">' . self::icon($icon, 'h-6 w-6') . '</div>' .
            '<div class="min-w-0 flex-1"><div class="text-[13px] font-medium leading-snug text-gx-ink/80">' . self::e($label) . '</div>' .
            '<div class="mt-1 flex items-end justify-between gap-2"><span class="text-[28px] font-bold leading-none text-gx-ink">' . self::e($value) . '</span>' . self::delta($delta) . '</div></div></div>' .
            self::spark($series, $color) . '</' . ($href !== '' ? 'a' : 'div') . '>';
    }

    /** Sparkline: smooth line with a soft fill, stretched along the bottom edge of a card. */
    public static function spark(array $series, string $colorClass): string
    {
        static $n = 0;
        $n++;
        $raw = array_values($series) ?: [0, 0];
        // A light moving average: a sparkline shows the trend, not every single day.
        $win = max(1, (int) round(count($raw) / 10));
        $vals = [];
        foreach ($raw as $i => $_) {
            $slice = array_slice($raw, max(0, $i - $win), 2 * $win + 1);
            $vals[] = array_sum($slice) / count($slice);
        }
        if (count($vals) === 1) {
            $vals[] = $vals[0];
        }
        $max = max(1, ...$vals);
        $w = 200;
        $h = 40;
        $pts = [];
        foreach ($vals as $i => $v) {
            $pts[] = [$i * $w / (count($vals) - 1), $h - 8 - ($h - 20) * ($v / $max)];
        }
        $d = self::smooth($pts);

        return '<svg class="gx-stat-spark ' . $colorClass . '" viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="none" aria-hidden="true">' .
            '<defs><linearGradient id="sp' . $n . '" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="currentColor" stop-opacity=".28"/><stop offset="1" stop-color="currentColor" stop-opacity="0"/></linearGradient></defs>' .
            '<path d="' . $d . ' L' . $w . ' ' . $h . ' L0 ' . $h . ' Z" fill="url(#sp' . $n . ')"/>' .
            '<path d="' . $d . '" fill="none" stroke="currentColor" stroke-width="2" vector-effect="non-scaling-stroke"/></svg>';
    }

    /** Monotone-ish cubic path through points (no overshoot below the baseline). */
    private static function smooth(array $pts): string
    {
        $d = 'M' . round($pts[0][0], 1) . ' ' . round($pts[0][1], 1);
        for ($i = 1; $i < count($pts); $i++) {
            $cx = ($pts[$i - 1][0] + $pts[$i][0]) / 2;
            $d .= ' C' . round($cx, 1) . ' ' . round($pts[$i - 1][1], 1) . ' ' . round($cx, 1) . ' ' . round($pts[$i][1], 1) . ' ' . round($pts[$i][0], 1) . ' ' . round($pts[$i][1], 1);
        }

        return $d;
    }

    /** Chart colours. Index: 0 text, 1 background, 2 fill, 3 stroke. */
    private const CHART = [
        'green' => ['text-gx-leaf', 'bg-gx-leaf', 'fill-gx-leaf', 'stroke-gx-leaf'],
        'forest' => ['text-gx-green', 'bg-gx-green', 'fill-gx-green', 'stroke-gx-green'],
        'teal' => ['text-gx-teal', 'bg-gx-teal', 'fill-gx-teal', 'stroke-gx-teal'],
        'accent' => ['text-gx-teal', 'bg-gx-teal', 'fill-gx-teal', 'stroke-gx-teal'],
        'sky' => ['text-gx-sky', 'bg-gx-sky', 'fill-gx-sky', 'stroke-gx-sky'],
        'muted' => ['text-gx-sky', 'bg-gx-sky', 'fill-gx-sky', 'stroke-gx-sky'],
        'amber' => ['text-gx-sun', 'bg-gx-sun', 'fill-gx-sun', 'stroke-gx-sun'],
        'coral' => ['text-gx-coral', 'bg-gx-coral', 'fill-gx-coral', 'stroke-gx-coral'],
        'rose' => ['text-[#F59A84]', 'bg-[#F59A84]', 'fill-[#F59A84]', 'stroke-[#F59A84]'],
        'line' => ['text-gx-line', 'bg-gx-line', 'fill-gx-line', 'stroke-gx-line'],
    ];

    private static function chart(string $c, int $i): string
    {
        return (self::CHART[$c] ?? self::CHART['green'])[$i];
    }

    /** Column chart (inline SVG, no JavaScript: allowed by the CSP). */
    public static function bars(array $series, string $label, string $fill = 'fill-gx-leaf'): string
    {
        $max = max(1, ...array_values($series ?: [0]));
        $n = max(1, count($series));
        $w = 640;
        $h = 170;
        $bw = $w / $n;
        $svg = '';
        $i = 0;
        foreach ($series as $k => $v) {
            $bh = (int) round(($v / $max) * ($h - 34));
            $x = (int) round($i * $bw + 2);
            $svg .= '<rect x="' . $x . '" y="' . ($h - 18 - $bh) . '" width="' . max(2, (int) ($bw - 4)) . '" height="' . max(0, $bh) . '" rx="3" class="' . $fill . '"><title>' . self::e($k . ': ' . $v) . '</title></rect>';
            if ($n <= 16 || $i % (int) ceil($n / 12) === 0) {
                $svg .= '<text x="' . ($x + (int) ($bw / 2) - 2) . '" y="' . ($h - 4) . '" font-size="9" text-anchor="middle" class="fill-gx-muted">' . self::e((string) $k) . '</text>';
            }
            $i++;
        }

        return '<figure><svg viewBox="0 0 ' . $w . ' ' . $h . '" class="h-44 w-full" role="img" aria-label="' . self::e($label) . '">' . $svg . '</svg><figcaption class="mt-1 text-xs text-gx-muted">' . self::e($label) . '</figcaption></figure>';
    }

    /** Line chart with soft area fills: [['name', [label => value, ...], 'green'], ...]. */
    public static function area(array $sets, string $id = 'a'): string
    {
        $w = 760;
        $h = 240;
        $padL = 34;
        $padB = 30;
        $labels = array_keys($sets[0][1] ?? []);
        $n = max(2, count($labels));
        $max = 1;
        foreach ($sets as $s) {
            $max = max($max, ...array_values($s[1] ?: [0]));
        }
        $max = max(4, (int) (ceil($max * 1.1 / 4) * 4));          // multiple of 4: whole-number grid labels
        $x = fn (int $i) => $padL + $i * ($w - $padL - 8) / ($n - 1);
        $y = fn (float $v) => 10 + ($h - $padB - 10) * (1 - $v / $max);
        $svg = '';
        for ($g = 0; $g <= 4; $g++) {
            $gy = $y($max * $g / 4);
            $svg .= '<line x1="' . $padL . '" x2="' . $w . '" y1="' . round($gy, 1) . '" y2="' . round($gy, 1) . '" class="stroke-gx-line" stroke-width="1"' . ($g ? ' stroke-dasharray="3 4"' : '') . '/>' .
                '<text x="' . ($padL - 8) . '" y="' . round($gy + 4, 1) . '" font-size="14" text-anchor="end" class="fill-gx-muted">' . (int) round($max * $g / 4) . '</text>';
        }
        $step = (int) max(1, ceil($n / 7));
        foreach ($labels as $i => $l) {
            if ($i % $step === 0) {
                $svg .= '<text x="' . round($x($i), 1) . '" y="' . ($h - 4) . '" font-size="14" text-anchor="middle" class="fill-gx-muted">' . self::e((string) $l) . '</text>';
            }
        }
        $legend = '';
        foreach ($sets as $k => [$name, $data, $color]) {
            $vals = array_values($data);
            $pts = [];
            foreach ($vals as $i => $v) {
                $pts[] = [$x($i), $y((float) $v)];
            }
            $d = self::smooth($pts);
            $base = round($y(0), 1);
            $gid = 'ar' . preg_replace('/\W/', '', $id) . $k;
            $svg .= '<g class="' . self::chart($color, 0) . '"><defs><linearGradient id="' . $gid . '" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="currentColor" stop-opacity=".16"/><stop offset="1" stop-color="currentColor" stop-opacity="0"/></linearGradient></defs>' .
                '<path d="' . $d . ' L' . round(end($pts)[0], 1) . ' ' . $base . ' L' . round($pts[0][0], 1) . ' ' . $base . ' Z" fill="url(#' . $gid . ')"/>' .
                '<path d="' . $d . '" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/>';
            foreach ($pts as $i => [$px, $py]) {
                $svg .= '<circle cx="' . round($px, 1) . '" cy="' . round($py, 1) . '" r="' . ($vals[$i] > 0 ? '3' : '2') . '" fill="white" stroke="currentColor" stroke-width="1.6"><title>' . self::e($name . ' · ' . $labels[$i] . ': ' . $vals[$i]) . '</title></circle>';
            }
            $svg .= '</g>';
            $legend .= '<span class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full ' . self::chart($color, 1) . '"></span>' . self::e($name) . ' <b class="font-semibold text-gx-ink">' . array_sum($vals) . '</b></span>';
        }

        return '<div class="mb-3 flex flex-wrap gap-x-5 gap-y-1 text-sm text-gx-muted">' . $legend . '</div><svg viewBox="0 0 ' . $w . ' ' . $h . '" class="h-64 w-full" role="img" aria-label="Activity chart">' . $svg . '</svg>';
    }

    /** Donut chart with legend: [['Lifetime', 12, 'forest'], ...]. */
    public static function donut(array $parts, string $center = ''): string
    {
        $total = array_sum(array_column($parts, 1));
        $r = 15.915;
        $off = 25;
        $svg = '<circle cx="21" cy="21" r="' . $r . '" fill="none" class="stroke-gx-paper" stroke-width="5.5"/>';
        $legend = '';
        foreach ($parts as [$label, $v, $c]) {
            $pct = $total ? 100 * $v / $total : 0;
            if ($pct > 0) {
                $svg .= '<circle cx="21" cy="21" r="' . $r . '" fill="none" class="' . self::chart($c, 3) . '" stroke-width="5.5" stroke-dasharray="' . round($pct, 2) . ' ' . round(100 - $pct, 2) . '" stroke-dashoffset="' . round($off, 2) . '"><title>' . self::e($label . ': ' . $v) . '</title></circle>';
                $off -= $pct;
            }
            $legend .= '<li class="flex items-center justify-between gap-3 whitespace-nowrap"><span class="flex items-center gap-2"><span class="h-2.5 w-2.5 rounded-full ' . self::chart($c, 1) . '"></span>' . self::e($label) . '</span>' .
                '<span class="font-medium text-gx-ink">' . ($total ? round($pct) : 0) . '%</span></li>';
        }

        return '<div class="flex flex-col items-center gap-6"><div class="relative h-40 w-40 shrink-0"><svg viewBox="0 0 42 42" class="h-full w-full -rotate-90">' . $svg . '</svg>' .
            '<div class="absolute inset-0 grid place-items-center text-center"><div><div class="text-3xl font-bold text-gx-ink">' . (int) $total . '</div><div class="text-xs text-gx-muted">' . self::e($center) . '</div></div></div></div>' .
            '<ul class="w-full space-y-1.5 text-sm text-gx-muted">' . $legend . '</ul></div>';
    }

    /** A thin progress bar (SVG width attribute: no inline styles). */
    public static function progress(float $pct, string $color = 'green', string $cls = 'h-2'): string
    {
        $pct = max(0, min(100, $pct));

        return '<svg viewBox="0 0 100 6" preserveAspectRatio="none" class="w-full ' . self::e($cls) . '" aria-hidden="true"><rect width="100" height="6" rx="3" class="fill-gx-paper"/>' .
            ($pct > 0 ? '<rect width="' . round(max(2, $pct), 1) . '" height="6" rx="3" class="' . self::chart($color, 2) . '"/>' : '') . '</svg>';
    }

    /** Horizontal bars: [['label', value, 'green', 'optional note'], ...]; widths relative to the largest value. */
    public static function hbars(array $rows): string
    {
        $max = max(1, ...array_map(fn ($r) => (int) $r[1], $rows ?: [['', 0]]));
        $out = '';
        foreach ($rows as $r) {
            $pct = $r[1] > 0 ? 100 * $r[1] / $max : 0;
            $out .= '<div><div class="mb-1.5 flex justify-between text-sm"><span class="text-gx-ink/80">' . self::e($r[0]) . '</span><span class="font-semibold text-gx-ink">' . self::e((string) $r[1]) .
                (isset($r[3]) && $r[3] !== '' ? ' <span class="ml-1 font-medium text-gx-muted">' . self::e($r[3]) . '</span>' : '') . '</span></div>' . self::progress($pct, $r[2]) . '</div>';
        }

        return '<div class="space-y-3.5">' . ($out ?: '<p class="text-sm text-gx-muted">No data yet.</p>') . '</div>';
    }

    public static function json(?string $j): string
    {
        if ($j === null || $j === '') {
            return '';
        }
        $d = json_decode($j, true);
        if (!is_array($d)) {
            return self::e($j);
        }
        $parts = [];
        foreach ($d as $k => $v) {
            if ($v === null || $v === '') {
                continue;
            }
            if (is_int($v) && $v > 1_000_000_000 && str_contains((string) $k, 'expir')) {
                $v = Util::dt($v);
            }
            $text = is_scalar($v) ? (string) $v : (string) json_encode($v, JSON_UNESCAPED_UNICODE);
            $parts[] = '<span class="text-gx-muted">' . self::e($k) . ':</span> ' . self::e(mb_strlen($text) > 80 ? mb_substr($text, 0, 77) . '…' : $text);
        }

        return '<span class="text-xs">' . implode(' · ', $parts) . '</span>';
    }

    /** A definition list: [label => value] (values escaped here). */
    public static function facts(array $info, string $cols = 'md:grid-cols-3'): string
    {
        $dl = '<dl class="grid gap-x-6 gap-y-3 text-sm ' . $cols . '">';
        foreach ($info as $k => $v) {
            $dl .= '<div><dt class="text-xs text-gx-muted">' . self::e($k) . '</dt><dd class="mt-0.5 font-medium text-gx-ink">' . self::e($v === null || $v === '' ? '—' : $v) . '</dd></div>';
        }

        return $dl . '</dl>';
    }

    public static function pager(int $page, int $total, int $per, array $q, string $path): string
    {
        $pages = max(1, (int) ceil($total / $per));
        if ($pages <= 1) {
            return '<p class="mt-3 text-xs text-gx-muted">' . $total . ' record(s)</p>';
        }
        $q = array_filter($q, fn ($v) => $v !== '' && $v !== null);
        $out = '<div class="mt-4 flex items-center gap-3 text-sm"><span class="text-gx-muted">' . $total . ' records · page ' . $page . ' of ' . $pages . '</span>';
        if ($page > 1) {
            $out .= self::link($path, ['page' => $page - 1] + $q, '← Previous');
        }
        if ($page < $pages) {
            $out .= self::link($path, ['page' => $page + 1] + $q, 'Next →');
        }

        return $out . '</div>';
    }
}
