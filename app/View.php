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
     * Sidebar: [section title, items]. An item is [path, query, label, permission, icon]
     * or a submenu [label, permission, icon, items].
     */
    private const NAV = [
        ['', [
            ['/admin', [], 'Overview', 'view', 'home'],
        ]],
        ['Customers', [
            ['/admin/customers', [], 'Customers', 'view', 'users'],
        ]],
        ['Products', [
            ['Device-Based Products', 'view', 'monitor', [
                ['/admin/products', ['cat' => 'excel'], 'Excel-Based', 'view', 'grid'],
                ['/admin/products', ['cat' => 'desktop'], 'Desktop Software', 'view', 'monitor'],
                ['/admin/products', ['cat' => 'android'], 'Android Apps', 'view', 'phone'],
            ]],
            ['Server-Based Products', 'view', 'server', [
                ['/admin/products', ['cat' => 'cloud'], 'Cloud Server', 'view', 'cloud'],
                ['/admin/products', ['cat' => 'self_hosted'], 'Self-Hosted', 'view', 'server'],
            ]],
            ['/admin/products', [], 'All Products', 'view', 'box'],
            ['/admin/plans', [], 'Plans', 'view', 'layers'],
        ]],
        ['Licensing', [
            ['/admin/licenses', [], 'Licenses', 'view', 'key'],
            ['/admin/subscriptions', [], 'Subscriptions', 'view', 'refresh'],
            ['/admin/trials', [], 'Trials', 'view', 'clock'],
        ]],
        ['Devices & Activity', [
            ['/admin/devices', [], 'Devices', 'view', 'monitor'],
            ['/admin/reset-requests', [], 'Reset Requests', 'view', 'swap'],
            ['/admin/activations', [], 'Activations', 'view', 'bolt'],
            ['/admin/verification-logs', [], 'Verification Logs', 'view', 'check'],
        ]],
        ['Reports', [
            ['/admin/conversions', [], 'Trial Conversions', 'view', 'trend'],
            ['/admin/shop', [], 'WooCommerce Orders', 'view', 'cart'],
        ]],
        ['System', [
            ['/admin/security', [], 'Security Logs', 'logs.security', 'shield'],
            ['/admin/users', [], 'Admin Users', 'users.manage', 'user'],
            ['/admin/settings', [], 'Settings', 'settings.edit', 'cog'],
            ['/admin/database', [], 'Database Updates', 'settings.edit', 'database'],
        ]],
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
            'refresh' => 'M21 12a9 9 0 0 1-15.5 6.3L3 16m0 5v-5h5M3 12a9 9 0 0 1 15.5-6.3L21 8m0-5v5h-5',
            'swap' => 'M7 16V4m0 0L3 8m4-4 4 4m6 0v12m0 0 4-4m-4 4-4-4',
            'bolt' => 'M13 2 4 14h7l-1 8 9-12h-7z',
            'check' => 'M9 12l2 2 4-4m6 2a9 9 0 1 1-18 0 9 9 0 0 1 18 0z',
            'trend' => 'm3 17 6-6 4 4 8-8m0 0v6m0-6h-6',
            'box' => 'M21 8 12 3 3 8v8l9 5 9-5zM3 8l9 5 9-5m-9 5v8',
            'grid' => 'M4 4h16v16H4zM4 9.3h16M4 14.6h16M9.3 4v16M14.6 4v16',
            'server' => 'M4 4h16v6H4zm0 10h16v6H4zm3-7h.01M7 17h.01',
            'cloud' => 'M7 18a4.5 4.5 0 0 1-.6-9 6 6 0 0 1 11.6 1.5A3.75 3.75 0 0 1 17.5 18z',
            'shield' => 'M12 3 4 6v6c0 5 3.4 8.5 8 9 4.6-.5 8-4 8-9V6z',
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
            'edit' => 'M4 20h4L19 9l-4-4L4 16zm9-13 4 4',
            'copy' => 'M9 9h10a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1H9a1 1 0 0 1-1-1V10a1 1 0 0 1 1-1zM5 15H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v1',
            'menu' => 'M4 6h16M4 12h16M4 18h16',
            'arrow' => 'M5 12h14m-6-6 6 6-6 6',
        ][$name] ?? 'M12 12h.01';

        return '<svg class="' . self::e($cls) . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . $p . '"/></svg>';
    }

    /** Which nav entry is active: longest matching path, then the most matching query values. */
    private static function activeKey(): string
    {
        $current = (string) strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?');
        $best = '';
        $score = -1;
        $walk = function (array $items) use (&$walk, $current, &$best, &$score): void {
            foreach ($items as $it) {
                if (is_array($it[3] ?? null)) {
                    $walk($it[3]);
                    continue;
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
        $item = function (array $it, string $active) use ($user): string {
            [$path, $q, $label, $perm, $ic] = $it;
            if (!Auth::can($user, $perm)) {
                return '';
            }
            $on = $active === $path . '?' . http_build_query($q);

            return '<a class="gx-nav-item' . ($on ? ' is-active' : '') . '"' . ($on ? ' aria-current="page"' : '') . ' href="' . self::e(Http::url($path, $q)) . '">' .
                self::icon($ic, 'h-[18px] w-[18px] shrink-0') . '<span>' . self::e($label) . '</span></a>';
        };
        $html = '';
        foreach (self::NAV as [$section, $items]) {
            $inner = '';
            foreach ($items as $it) {
                if (is_array($it[3] ?? null)) {                 // submenu
                    [$label, $perm, $ic, $children] = $it;
                    if (!Auth::can($user, $perm)) {
                        continue;
                    }
                    $kids = '';
                    $open = false;
                    foreach ($children as $c) {
                        $kids .= $item($c, $active);
                        $open = $open || $active === $c[0] . '?' . http_build_query($c[1]);
                    }
                    $inner .= '<details class="gx-nav-group" open><summary class="gx-nav-item' . ($open ? ' text-gx-green' : '') . '">' .
                        self::icon($ic, 'h-[18px] w-[18px] shrink-0') . '<span class="flex-1">' . self::e($label) . '</span>' .
                        self::icon('chevron', 'gx-caret h-4 w-4 shrink-0 transition-transform') . '</summary><div class="gx-nav-sub">' . $kids . '</div></details>';
                    continue;
                }
                $inner .= $item($it, $active);
            }
            if ($inner !== '') {
                $html .= ($section !== '' ? '<div class="gx-nav-section">' . self::e($section) . '</div>' : '') . '<div class="space-y-0.5">' . $inner . '</div>';
            }
        }

        return $html;
    }

    public static function page(string $title, string $body, ?array $user, string $lead = ''): string
    {
        $cssFile = GECKOX_APP_ROOT . '/public/assets/app.css';
        $css = Http::url('/assets/app.css') . '?v=' . (is_file($cssFile) ? substr(md5((string) filemtime($cssFile) . filesize($cssFile)), 0, 8) : '1');   // new version = new URL
        $jsFile = GECKOX_APP_ROOT . '/public/assets/app.js';
        $js = Http::url('/assets/app.js') . '?v=' . (is_file($jsFile) ? substr(md5((string) filemtime($jsFile) . filesize($jsFile)), 0, 8) : '1');
        $nav = $user ? self::navHtml($user) : '';
        $flash = '';
        if ($f = Http::flash()) {
            $cls = $f[0] === 'ok' ? 'border-gx-accent/40 bg-gx-mint text-gx-forest' : 'border-amber-300 bg-amber-50 text-amber-900';
            $flash = '<div role="status" class="mb-5 flex items-start gap-3 rounded-xl border px-4 py-3 text-sm ' . $cls . '">' . self::icon($f[0] === 'ok' ? 'check' : 'alert', 'mt-0.5 h-5 w-5 shrink-0') . '<div>' . self::e($f[1]) . '</div></div>';
        }
        $logo = '<div class="grid h-10 w-10 shrink-0 place-items-center rounded-2xl bg-gradient-to-br from-gx-bright to-gx-green text-sm font-bold tracking-tight text-white shadow-soft">GX</div>';
        $brand = '<a href="' . self::e(Http::url('/admin')) . '" class="mb-3 flex items-center gap-3 px-3 py-1">' . $logo .
            '<div class="leading-tight"><div class="gx-brand text-xl font-bold tracking-tight">geckox</div><div class="text-xs text-gx-muted">License Admin</div></div></a>';
        $side = $user ? '<aside class="hidden w-72 shrink-0 border-r border-gx-line/80 bg-white/90 backdrop-blur lg:block"><div class="sticky top-0 h-screen overflow-y-auto px-3 py-5">' . $brand .
            '<nav aria-label="Main">' . $nav . '</nav></div></aside>' : '';
        $initials = $user ? strtoupper(implode('', array_map(fn ($w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/', trim((string) $user['name'])) ?: ['A'], 0, 2)))) : '';
        $top = $user ? '<header class="sticky top-0 z-20 flex flex-wrap items-center justify-between gap-3 border-b border-gx-line/80 bg-white/80 px-4 py-3 backdrop-blur sm:px-8">
              <div class="flex min-w-0 items-center gap-3"><details class="relative lg:hidden"><summary class="gx-btn gx-btn-secondary gx-btn-sm cursor-pointer list-none">' . self::icon('menu', 'h-4 w-4') . 'Menu</summary>
              <nav aria-label="Main" class="absolute left-0 z-30 mt-2 max-h-[80vh] w-72 overflow-y-auto rounded-2xl border border-gx-line bg-white p-3 shadow-lift">' . $nav . '</nav></details>
              <h1 class="truncate text-lg font-semibold tracking-tight text-gx-ink sm:text-xl">' . self::e($title) . '</h1></div>
              <div class="flex items-center gap-2"><a class="flex items-center gap-2 rounded-lg py-1 pl-1 pr-3 text-sm text-gx-ink hover:bg-gx-canvas" href="' . self::e(Http::url('/admin/account')) . '">
              <span class="grid h-8 w-8 place-items-center rounded-full bg-gx-mint text-xs font-semibold text-gx-green">' . self::e($initials) . '</span>
              <span class="hidden sm:inline"><span class="font-medium">' . self::e($user['name']) . '</span> <span class="text-gx-muted">· ' . self::e(Auth::ROLES[$user['role']] ?? $user['role']) . '</span></span></a>
              <form method="post" action="' . self::e(Http::url('/admin/logout')) . '">' . self::csrf() . '<button class="gx-btn gx-btn-ghost gx-btn-sm">' . self::icon('logout', 'h-4 w-4') . 'Log out</button></form></div></header>' : '';
        $heading = $user ? '' : '<div class="mb-6 mt-8 text-center"><div class="mb-3 flex items-center justify-center gap-3">' . $logo . '<span class="gx-brand text-3xl font-bold tracking-tight">geckox</span></div><h1 class="text-xl font-semibold text-gx-ink">' . self::e($title) . '</h1></div>';
        $leadHtml = $lead !== '' ? '<p class="mb-6 max-w-3xl text-sm text-gx-muted">' . $lead . '</p>' : '';

        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
            <title>' . self::e($title) . ' · GeckoX License Admin</title><link rel="stylesheet" href="' . self::e($css) . '"><script src="' . self::e($js) . '" defer></script></head>
            <body class="gx-bg min-h-screen text-gx-ink antialiased"><div class="flex min-h-screen">' . $side . '<div class="min-w-0 flex-1">' . $top .
            '<main class="mx-auto max-w-[1400px] px-4 py-6 sm:px-8">' . $heading . $flash . $leadHtml . $body .
            '</main><div id="gx-live" class="sr-only" aria-live="polite"></div><footer class="px-8 py-6 text-xs text-gx-muted">© ' . date('Y') . ' GeckoX Technology · Times shown in Asia/Dhaka</footer></div></div></body></html>';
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

    public static function card(string $inner, string $title = '', string $actions = ''): string
    {
        $head = $title !== '' || $actions !== '' ? '<div class="mb-4 flex flex-wrap items-center justify-between gap-3"><h2 class="text-base font-semibold text-gx-ink">' . self::e($title) . '</h2>' . ($actions !== '' ? '<div class="flex flex-wrap items-center gap-2">' . $actions . '</div>' : '') . '</div>' : '';

        return '<section class="gx-card">' . $head . $inner . '</section>';
    }

    /** $rows: list of lists; cells are already-escaped HTML strings. */
    public static function table(array $headers, array $rows, string $empty = 'Nothing to show.'): string
    {
        if (!$rows) {
            return '<div class="rounded-xl border border-dashed border-gx-line bg-gx-canvas/50 px-4 py-8 text-center text-sm text-gx-muted">' . self::e($empty) . '</div>';
        }
        $h = '';
        foreach ($headers as $x) {
            $h .= '<th class="whitespace-nowrap bg-gx-canvas px-3 py-2.5 text-left text-xs font-semibold text-gx-muted first:rounded-l-xl last:rounded-r-xl">' . self::e($x) . '</th>';
        }
        $b = '';
        foreach ($rows as $r) {
            $b .= '<tr class="border-b border-gx-line/70 last:border-0 hover:bg-gx-canvas/70">';
            foreach ($r as $c) {
                $b .= '<td class="px-3 py-2.5 align-top text-sm text-gx-ink' . (preg_match('/^\d{2}-\d{2}-\d{4}( \d{2}:\d{2})?$/', $c) ? ' whitespace-nowrap' : '') . '">' . $c . '</td>';
            }
            $b .= '</tr>';
        }

        return '<div class="overflow-x-auto"><table class="min-w-full"><thead><tr>' . $h . '</tr></thead><tbody>' . $b . '</tbody></table></div>';
    }

    private const GOOD = 'bg-gx-mint text-gx-green';
    private const WAIT = 'bg-amber-50 text-amber-800';
    private const ALERT = 'bg-amber-100 text-amber-900';
    private const DONE = 'bg-gx-canvas text-gx-muted ring-1 ring-inset ring-gx-line';
    private const KIND = 'bg-white text-gx-ink ring-1 ring-inset ring-gx-line';

    public static function badge(string $status): string
    {
        $map = ['active' => self::GOOD, 'ok' => self::GOOD, 'used' => self::GOOD, 'issued' => self::GOOD, 'renewed' => self::GOOD, 'approved' => self::GOOD, 'converted' => self::GOOD,
            'suspended' => self::WAIT, 'open' => self::WAIT, 'grace' => self::WAIT, 'refused' => self::WAIT, 'warning' => self::WAIT, 'pending' => self::WAIT,
            'revoked' => self::ALERT, 'critical' => self::ALERT, 'flagged' => self::ALERT,
            'expired' => self::DONE, 'deactivated' => self::DONE, 'rejected' => self::DONE, 'disabled' => self::DONE, 'refunded' => self::DONE, 'cancelled' => self::DONE,
            'deleted' => self::DONE, 'retired' => self::DONE, 'info' => self::DONE,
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

    private const TONES = [
        'green' => ['bg-gx-mint text-gx-green', 'text-gx-ink'],
        'amber' => ['bg-amber-50 text-amber-700', 'text-amber-800'],
        'slate' => ['bg-gx-canvas text-gx-muted', 'text-gx-ink'],
    ];

    public static function kpi(string $label, string|int $value, string $tone = 'green', string $icon = '', string $sub = ''): string
    {
        [$chip, $txt] = self::TONES[$tone] ?? self::TONES['green'];

        return '<div class="rounded-2xl border border-gx-line/80 bg-white p-4 shadow-soft"><div class="flex items-start justify-between gap-2">' .
            '<div class="min-w-0"><div class="text-xs font-medium text-gx-muted">' . self::e($label) . '</div>' .
            '<div class="mt-1 text-2xl font-bold ' . $txt . '">' . self::e($value) . '</div>' . ($sub !== '' ? '<div class="mt-0.5 text-xs text-gx-muted">' . self::e($sub) . '</div>' : '') . '</div>' .
            ($icon !== '' ? '<div class="grid h-10 w-10 shrink-0 place-items-center rounded-xl ' . $chip . '">' . self::icon($icon, 'h-[18px] w-[18px]') . '</div>' : '') . '</div></div>';
    }

    /** Chart colours: brand greens, neutral grey and amber (for warnings). */
    private const CHART = [
        'green' => ['text-gx-green', 'bg-gx-green', 'fill-gx-green', 'stroke-gx-green'],
        'accent' => ['text-gx-accent', 'bg-gx-accent', 'fill-gx-accent', 'stroke-gx-accent'],
        'forest' => ['text-gx-forest', 'bg-gx-forest', 'fill-gx-forest', 'stroke-gx-forest'],
        'muted' => ['text-gx-muted', 'bg-gx-muted', 'fill-gx-muted', 'stroke-gx-muted'],
        'amber' => ['text-amber-500', 'bg-amber-500', 'fill-amber-500', 'stroke-amber-500'],
        'line' => ['text-gx-line', 'bg-gx-line', 'fill-gx-line', 'stroke-gx-line'],
    ];

    private static function chart(string $c, int $i): string
    {
        return (self::CHART[$c] ?? self::CHART['green'])[$i];
    }

    /** Column chart (inline SVG, no JavaScript: allowed by the CSP). */
    public static function bars(array $series, string $label, string $fill = 'fill-gx-green'): string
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

    /** Line chart with up to three series: [['name', [label => value, ...], 'green'], ...]. */
    public static function area(array $sets, string $id = 'a'): string
    {
        $w = 720;
        $h = 220;
        $padL = 30;
        $padB = 22;
        $labels = array_keys($sets[0][1] ?? []);
        $n = max(2, count($labels));
        $max = 1;
        foreach ($sets as $s) {
            $max = max($max, ...array_values($s[1] ?: [0]));
        }
        $max = max(4, (int) (ceil($max * 1.1 / 4) * 4));          // multiple of 4: whole-number grid labels
        $x = fn (int $i) => $padL + $i * ($w - $padL - 6) / ($n - 1);
        $y = fn (float $v) => 8 + ($h - $padB - 8) * (1 - $v / $max);
        $svg = '';
        for ($g = 0; $g <= 4; $g++) {
            $gy = $y($max * $g / 4);
            $svg .= '<line x1="' . $padL . '" x2="' . $w . '" y1="' . round($gy, 1) . '" y2="' . round($gy, 1) . '" class="stroke-gx-line" stroke-width="1"/>' .
                '<text x="' . ($padL - 6) . '" y="' . round($gy + 3, 1) . '" font-size="9" text-anchor="end" class="fill-gx-muted">' . (int) round($max * $g / 4) . '</text>';
        }
        $step = (int) max(1, ceil($n / 10));
        foreach ($labels as $i => $l) {
            if ($i % $step === 0) {
                $svg .= '<text x="' . round($x($i), 1) . '" y="' . ($h - 6) . '" font-size="9" text-anchor="middle" class="fill-gx-muted">' . self::e((string) $l) . '</text>';
            }
        }
        $legend = '';
        foreach ($sets as $k => [$name, $data, $color]) {
            $vals = array_values($data);
            $pts = [];
            foreach ($vals as $i => $v) {
                $pts[] = [$x($i), $y((float) $v)];
            }
            $d = 'M' . round($pts[0][0], 1) . ' ' . round($pts[0][1], 1);
            for ($i = 1; $i < count($pts); $i++) {
                $cx = ($pts[$i - 1][0] + $pts[$i][0]) / 2;
                $d .= ' C' . round($cx, 1) . ' ' . round($pts[$i - 1][1], 1) . ' ' . round($cx, 1) . ' ' . round($pts[$i][1], 1) . ' ' . round($pts[$i][0], 1) . ' ' . round($pts[$i][1], 1);
            }
            $svg .= '<g class="' . self::chart($color, 0) . '"><path d="' . $d . '" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>';
            foreach ($pts as $i => [$px, $py]) {
                $svg .= '<circle cx="' . round($px, 1) . '" cy="' . round($py, 1) . '" r="2.5" fill="white" stroke="currentColor" stroke-width="1.5"><title>' . self::e($name . ' ' . $labels[$i] . ': ' . $vals[$i]) . '</title></circle>';
            }
            $svg .= '</g>';
            $legend .= '<span class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full ' . self::chart($color, 1) . '"></span>' . self::e($name) . ' <b class="text-gx-ink">' . array_sum($vals) . '</b></span>';
        }

        return '<div class="mb-2 flex flex-wrap gap-4 text-xs text-gx-muted">' . $legend . '</div><svg viewBox="0 0 ' . $w . ' ' . $h . '" class="h-64 w-full" role="img" aria-label="Trend chart">' . $svg . '</svg>';
    }

    /** Donut chart with legend: [['Lifetime', 12, 'green'], ...]. */
    public static function donut(array $parts, string $center = ''): string
    {
        $total = array_sum(array_column($parts, 1));
        $r = 15.915;
        $off = 25;
        $svg = '<circle cx="21" cy="21" r="' . $r . '" fill="none" class="stroke-gx-canvas" stroke-width="5"/>';
        $legend = '';
        foreach ($parts as [$label, $v, $c]) {
            $pct = $total ? 100 * $v / $total : 0;
            if ($pct > 0) {
                $svg .= '<circle cx="21" cy="21" r="' . $r . '" fill="none" class="' . self::chart($c, 3) . '" stroke-width="5" stroke-dasharray="' . round($pct, 2) . ' ' . round(100 - $pct, 2) . '" stroke-dashoffset="' . round($off, 2) . '"><title>' . self::e($label . ': ' . $v) . '</title></circle>';
                $off -= $pct;
            }
            $legend .= '<li class="flex items-center justify-between gap-3 whitespace-nowrap"><span class="flex items-center gap-2"><span class="h-2.5 w-2.5 rounded-full ' . self::chart($c, 1) . '"></span>' . self::e($label) . '</span>' .
                '<span class="font-semibold text-gx-ink">' . (int) $v . ' <span class="text-xs font-normal text-gx-muted">' . ($total ? round($pct) : 0) . '%</span></span></li>';
        }

        return '<div class="flex flex-col items-center gap-5 sm:flex-row xl:flex-col 2xl:flex-row"><div class="relative h-40 w-40 shrink-0"><svg viewBox="0 0 42 42" class="h-full w-full -rotate-90">' . $svg . '</svg>' .
            '<div class="absolute inset-0 grid place-items-center text-center"><div><div class="text-2xl font-bold text-gx-ink">' . (int) $total . '</div><div class="text-[11px] text-gx-muted">' . self::e($center) . '</div></div></div></div>' .
            '<ul class="w-full space-y-2 text-sm text-gx-muted">' . $legend . '</ul></div>';
    }

    /** Horizontal bars: [['label', value, 'green', 'optional note'], ...]; widths relative to the largest value. */
    public static function hbars(array $rows): string
    {
        $max = max(1, ...array_map(fn ($r) => (int) $r[1], $rows ?: [['', 0]]));
        $out = '';
        foreach ($rows as $r) {
            $pct = $r[1] > 0 ? max(2, (int) round(100 * $r[1] / $max)) : 0;     // SVG width attribute: no inline styles (CSP)
            $out .= '<div><div class="mb-1 flex justify-between text-sm"><span class="text-gx-muted">' . self::e($r[0]) . '</span><span class="font-semibold text-gx-ink">' . self::e((string) $r[1]) .
                (isset($r[3]) ? ' <span class="text-xs font-normal text-gx-muted">' . self::e($r[3]) . '</span>' : '') . '</span></div>' .
                '<svg viewBox="0 0 100 6" preserveAspectRatio="none" class="h-2 w-full" aria-hidden="true"><rect width="100" height="6" rx="3" class="fill-gx-canvas"/>' .
                ($pct ? '<rect width="' . $pct . '" height="6" rx="3" class="' . self::chart($r[2], 2) . '"/>' : '') . '</svg></div>';
        }

        return '<div class="space-y-4">' . ($out ?: '<p class="text-sm text-gx-muted">No data yet.</p>') . '</div>';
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
