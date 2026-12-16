<?php
/**
 * Admin screens added in 2.0: global search, the geckox.net store connection (API keys, webhook URL and secret,
 * expiry reminders, delivery log) and, in 2.2, the customer name check. Same auth, CSRF, permissions and
 * error handling as the other admin screens (called from Admin::handle).
 */
declare(strict_types=1);

namespace GeckoX;

use GeckoX\View as V;

final class AdminTools
{
    public static function handle(string $method, string $path): bool
    {
        $route = match ($method . ' ' . $path) {
            'GET /admin/search' => fn () => self::search(),
            'GET /admin/integrations' => fn () => self::integrations(),
            'POST /admin/integrations/keys' => fn () => self::keys(),
            'POST /admin/integrations/webhook' => fn () => self::webhook(),
            'POST /admin/integrations/sso' => fn () => self::ssoSave(),
            'GET /admin/sso' => fn () => self::sso(),
            'GET /admin/to-website' => fn () => self::toWebsite(),
            'GET /admin/customers/names' => fn () => self::names(),
            'POST /admin/customers/names' => fn () => self::namesSave(),
            default => null,
        };
        if ($route === null) {
            return false;
        }
        $route();

        return true;
    }

    // ================================================================== search

    /**
     * One box for everything support asks about: a full license key, LIC-…, the last 4 key characters,
     * a customer's name / business / mobile / e-mail, a geckox.net order number, a product or a device name.
     * A single exact hit opens directly.
     */
    private static function search(): void
    {
        $u = Auth::require('view');
        $q = mb_substr(Http::get('q'), 0, 120);
        if ($q === '') {
            echo V::page('Search', V::card('<p class="text-sm text-gx-muted">Type a license key, LIC- number, customer name, mobile, e-mail or order number in the search box above. Press <kbd class="gx-code">/</kbd> anywhere to jump to it.</p>'), $u);
            return;
        }
        // A full license key: hash it and open the license (keys are stored only as hashes).
        if (preg_match('/^\s*GXT[\s-]*([A-Z0-9]{2,8})[\s-]/i', $q, $m)) {
            foreach (Db::all('SELECT id, key_prefix, kind FROM products') as $p) {
                $body = Crypto::normaliseKey($q, (string) $p['key_prefix']);
                if ($body !== null && ($lic = Db::one('SELECT id, product_id FROM licenses WHERE key_hash = ?', [Crypto::keyHash($body)]))) {
                    Util::security('info', 'admin.key_lookup', ['license_id' => (int) $lic['id']], (int) $u['id']);
                    [$path, $qq] = Admin::licenseUrl($lic, $p);
                    Http::redirect($path, $qq);
                }
            }
            echo V::page('Search', V::card('<p class="text-sm">No license has that key. Check for typing mistakes (the key may also have been replaced).</p>'), $u, 'Search for <b>' . V::e($q) . '</b>');
            return;
        }
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $upper = strtoupper(trim($q));
        $lics = Db::all("SELECT l.id, l.public_id, l.type, l.status, l.key_hint, l.product_id, p.name AS product, p.kind, c.name AS cname, c.id AS cid FROM licenses l
            JOIN products p ON p.id = l.product_id JOIN customers c ON c.id = l.customer_id
            WHERE l.public_id = ? OR l.public_id LIKE ? OR (LENGTH(?) = 4 AND l.key_hint = ?) ORDER BY l.id DESC LIMIT 20", [$upper, $like, $upper, $upper]);
        $mobile = Util::normMobile($q);
        $custs = Db::all('SELECT c.*, (SELECT COUNT(*) FROM licenses l WHERE l.customer_id = c.id) AS n FROM customers c
            WHERE c.name LIKE ? OR c.pharmacy_name LIKE ? OR c.email_norm LIKE ? OR c.purchase_ref LIKE ?' . ($mobile !== null && strlen($mobile) >= 4 ? ' OR c.mobile_norm LIKE ?' : '') . ' ORDER BY c.id DESC LIMIT 20',
            array_merge([$like, $like, strtolower($like), $like], $mobile !== null && strlen($mobile) >= 4 ? ['%' . $mobile . '%'] : []));
        $orders = Db::all('SELECT o.*, l.public_id, l.product_id, p.kind FROM shop_orders o LEFT JOIN licenses l ON l.id = o.license_id LEFT JOIN products p ON p.id = l.product_id
            WHERE (o.order_number = ? OR o.order_ref = ?) AND o.status <> \'purged\' ORDER BY o.id DESC LIMIT 20', [ltrim($q, '#'), ltrim($q, '#')]);
        $prods = Db::all('SELECT * FROM products WHERE name LIKE ? OR code LIKE ? ORDER BY id LIMIT 10', [$like, $like]);
        $devs = Db::all('SELECT d.id, d.device_name, d.status, d.license_id, l.public_id FROM devices d JOIN licenses l ON l.id = d.license_id WHERE d.device_name LIKE ? OR d.device_id = ? ORDER BY d.id DESC LIMIT 10', [$like, $upper]);

        $total = count($lics) + count($custs) + count($orders) + count($prods) + count($devs);
        if ($total === 1) {
            if ($lics) {
                [$path, $qq] = Admin::licenseUrl($lics[0], $lics[0]);
                Http::redirect($path, $qq);
            }
            if ($custs) {
                Http::redirect('/admin/customers/view', ['id' => $custs[0]['id']]);
            }
        }
        $lic = fn ($id, $pid, $kind) => Admin::licenseUrl(['id' => $id], ['kind' => $kind]);
        $body = '';
        if ($lics) {
            $body .= V::card(V::table(['License', 'Product', 'Customer', 'Type', 'Status', 'Key ends'], array_map(function ($l) use ($lic) {
                [$path, $qq] = $lic($l['id'], $l['product_id'], $l['kind']);
                return [V::link($path, $qq, $l['public_id']), V::e($l['product']), V::link('/admin/customers/view', ['id' => $l['cid']], $l['cname']), V::badge($l['type']), V::badge($l['status']), '<code class="gx-code">…' . V::e($l['key_hint']) . '</code>'];
            }, $lics)), 'Licenses', '', 'key');
        }
        if ($custs) {
            $body .= V::card(V::table(['Customer', 'Business', 'Mobile', 'E-mail', 'Licenses'], array_map(fn ($c) => [V::link('/admin/customers/view', ['id' => $c['id']], $c['name']),
                V::e($c['pharmacy_name']), V::e($c['mobile']), V::e($c['email']), (int) $c['n'] . (!empty($c['external_ref']) ? ' <span class="gx-chip">geckox.net</span>' : '')], $custs)), 'Customers', '', 'users');
        }
        if ($orders) {
            $body .= V::card(V::table(['Order', 'From', 'Item', 'Status', 'License'], array_map(function ($o) use ($lic) {
                $l = '';
                if ($o['public_id']) {
                    [$path, $qq] = $lic($o['license_id'], $o['product_id'], $o['kind']);
                    $l = V::link($path, $qq, $o['public_id']);
                }
                return ['#' . V::e($o['order_number']), V::e($o['source'] === Store::SOURCE ? 'geckox.net' : 'Older shop'), V::e($o['item_name'] ?: $o['action']), V::badge($o['status']), $l];
            }, $orders)), 'Orders', '', 'cart');
        }
        if ($prods) {
            $body .= V::card(V::table(['Product', 'Code', 'Category', 'Status'], array_map(fn ($p) => [V::link('/admin/products/edit', ['id' => $p['id']], $p['name']), '<code class="gx-code">' . V::e($p['code']) . '</code>',
                V::productCategories($p), V::badge($p['status'])], $prods)), 'Products', '', 'box');
        }
        if ($devs) {
            $body .= V::card(V::table(['Device', 'Status', 'License'], array_map(fn ($d) => [V::e($d['device_name'] ?: '(unnamed)'), V::badge($d['status']),
                V::link('/admin/licenses/view', ['id' => $d['license_id']], $d['public_id'])], $devs)), 'Devices', '', 'monitor');
        }
        if ($body === '') {
            $body = V::card('<p class="text-sm text-gx-muted">Nothing matches. Try part of the name, the mobile number without +88, the last 4 characters of the key, or paste the whole key.</p>');
        }
        echo V::page('Search', $body, $u, $total . ' result(s) for <b>' . V::e($q) . '</b>');
    }

    // ================================================================== geckox.net store

    private static function integrations(array $newKey = [], string $newSecret = ''): void
    {
        $u = Auth::require('settings.edit');
        if (!Store::ready()) {
            echo V::page('geckox.net Store API', V::card('<div class="gx-note">Apply the 2.0 database update first: ' . V::link('/admin/database', [], 'System → Database updates') . '.</div>'), $u);
            return;
        }
        $base = rtrim((string) Config::get('app_url'), '/') . Http::url(Store::PREFIX);
        $intro = V::card('<div class="grid gap-6 lg:grid-cols-[1fr_340px]"><div class="space-y-3 text-sm leading-relaxed text-gx-muted">' .
            '<p>When a customer buys on <b class="text-gx-ink">geckox.net</b>, the website sends the paid order here. This panel creates the customer (once per geckox.net account), ' .
            'issues the license or subscription and answers with the key, so the website can show it in the customer portal and e-mail it. Renewals, refunds and the portal\'s ' .
            '"my licenses", "new key" and "free a device" buttons use the same connection.</p>' .
            '<p>Then every change (activation, renewal, suspension, expiry…) is pushed back to the website\'s webhook URL, so the portal never shows stale data.</p>' .
            '<p>Requests are signed with an API key below (HMAC-SHA256, 5-minute clock window, one-time nonce). Keys are never sent in webhooks. The full contract for the website developer is in <code class="gx-code">docs/store-api.md</code>.</p></div>' .
            '<div><div class="gx-label">API address</div>' . V::copyBox($base, 'sm') . '</div></div>', 'How the connection works', '', 'link');

        $created = '';
        if ($newKey) {
            $created = '<div class="mb-5 space-y-3 rounded-2xl border border-gx-accent/40 bg-gx-mint/50 p-4"><p class="text-sm font-semibold text-gx-forest">New API key. Copy the secret now: it is shown only once.</p>' .
                '<div class="grid gap-3 md:grid-cols-2"><div><div class="gx-label">Key id (X-GX-Key)</div>' . V::copyBox($newKey[0], 'sm') . '</div><div><div class="gx-label">Secret</div>' . V::copyBox($newKey[1], 'sm') . '</div></div></div>';
        }
        $modals = '';
        $rows = array_map(function ($c) use (&$modals) {
            $id = (int) $c['id'];
            $btns = $c['status'] === 'active' ? V::form('/admin/integrations/keys', '<input type="hidden" name="do" value="revoke"><input type="hidden" name="id" value="' . $id . '">' .
                '<button class="gx-btn gx-btn-sm gx-btn-danger-outline">Revoke</button>', '') : '';
            if ($c['status'] !== 'active' || (int) $c['last_used_at'] === 0) {        // revoked, or never used: may be deleted for good
                [$link, $modal] = V::confirmModal('key-' . $id, 'Delete', 'Delete API key "' . $c['name'] . '"?',
                    'The key <code class="gx-code">' . V::e($c['key_id']) . '</code> is removed for good and cannot be restored. ' .
                    ($c['status'] === 'active' ? 'It was never used, so nothing that is connected stops working.' : 'It is already revoked, so nothing that is connected stops working.') .
                    ' The deletion is written to the security log.',
                    V::form('/admin/integrations/keys', '<input type="hidden" name="do" value="delete"><input type="hidden" name="id" value="' . $id . '">' .
                        '<div class="flex justify-end gap-2">' . V::modalCancel() . V::button('Delete key', 'danger') . '</div>', ''));
                $btns .= $link;
                $modals .= $modal;
            }

            return ['<div class="font-medium">' . V::e($c['name']) . '</div><code class="text-xs text-gx-muted">' . V::e($c['key_id']) . '</code>',
                V::badge($c['status'] === 'active' ? 'active' : 'revoked'), V::e($c['allowed_ips'] ?: 'any'), V::e(Util::dt((int) $c['created_at'])),
                V::e((int) $c['last_used_at'] ? Util::dt((int) $c['last_used_at']) . ' · ' . $c['last_ip'] : 'never'),
                '<div class="flex justify-end gap-1.5">' . $btns . '</div>'];
        }, Db::all('SELECT * FROM api_clients ORDER BY id DESC'));
        $keys = V::card($created . V::table(['Key', 'Status', 'Allowed IPs', 'Created', 'Last used', ''], $rows, 'No API keys yet. Create one for the geckox.net website.') .
            '<div class="mt-5 border-t border-gx-line pt-5">' . V::form('/admin/integrations/keys', '<input type="hidden" name="do" value="create"><div class="grid gap-4 md:grid-cols-[1fr_1fr_auto] md:items-end">' .
                V::input('name', 'Name', 'geckox.net production', 'text', ['required' => true, 'maxlength' => '80']) .
                V::input('allowed_ips', 'Allowed server IPs (optional)', '', 'text', ['placeholder' => 'e.g. 203.0.113.10'], 'Comma separated. Leave empty to allow any IP.') .
                '<div class="md:pt-[30px]">' . V::button('Create API key') . '</div></div>', '') . $modals .
            '<p class="mt-3 text-xs text-gx-muted">Delete removes a revoked or never-used key for good. A key in use must be revoked first.</p>', 'API keys', '', 'key');

        $url = Util::setting('store_webhook_url', '');
        $hint = Util::setting('store_webhook_secret_hint', '');
        $secretBox = $newSecret !== '' ? '<div class="mb-4 space-y-2 rounded-2xl border border-gx-accent/40 bg-gx-mint/50 p-4"><p class="text-sm font-semibold text-gx-forest">New webhook signing secret. Put it in the website\'s settings now: it is shown only once.</p>' . V::copyBox($newSecret, 'sm') . '</div>' : '';
        $hook = V::card($secretBox . V::form('/admin/integrations/webhook', '<input type="hidden" name="do" value="save"><div class="grid gap-4 md:grid-cols-[1fr_220px] md:items-end">' .
            V::input('url', 'Webhook URL on geckox.net', $url, 'url', ['placeholder' => 'https://geckox.net/api/license/webhook', 'maxlength' => '255'], 'HTTPS only. Leave empty to stop sending events.') .
            V::input('self_release', 'Device releases per 30 days', Util::setting('store_self_release_per_30d', '2'), 'number', ['min' => '0', 'max' => '20'], 'How often a customer may free a device slot from the portal.') . '</div>' .
            '<div class="grid gap-4 md:grid-cols-2">' .
            V::input('reminder_days', 'Expiry reminders: days before the end', trim(Util::setting('expiry_reminder_days', Store::REMINDER_DAYS)), 'text', ['maxlength' => '40', 'placeholder' => Store::REMINDER_DAYS],
                'Fixed-period licenses and subscriptions. Comma separated, 1–60; empty = none. Each is sent once as “license.expiring”.') .
            V::input('trial_reminder_days', 'Trial reminders: days before the end', trim(Util::setting('trial_reminder_days', Store::TRIAL_REMINDER_DAYS)), 'text', ['maxlength' => '40', 'placeholder' => Store::TRIAL_REMINDER_DAYS],
                'Only for trials longer than that. geckox.net sends the e-mail / SMS / WhatsApp with a one-click renewal or upgrade link.') . '</div>' .
            (Store::remindersReady() ? '' : '<p class="rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-900">Reminders start after the 2.2 database update (' . V::link('/admin/database', [], 'System → Database updates') . ').</p>') .
            '<div class="flex flex-wrap items-center gap-2">' . V::button('Save') . '</div>', 'space-y-4') .
            '<div class="mt-5 flex flex-wrap items-center gap-2 border-t border-gx-line pt-5 text-sm"><span class="text-gx-muted">Signing secret: ' . ($hint !== '' ? 'ends with <code class="gx-code">' . V::e($hint) . '</code>' : 'not created') . '</span>' .
            V::form('/admin/integrations/webhook', '<input type="hidden" name="do" value="secret">' . V::button($hint !== '' ? 'New secret' : 'Create secret', 'secondary gx-btn-sm'), 'ml-auto') .
            V::form('/admin/integrations/webhook', '<input type="hidden" name="do" value="test">' . V::button('Send test event', 'secondary gx-btn-sm'), '') .
            V::form('/admin/integrations/webhook', '<input type="hidden" name="do" value="retry">' . V::button('Retry failed', 'secondary gx-btn-sm'), '') . '</div>', 'Webhook', '', 'bolt');

        $log = array_map(fn ($w) => [V::e(Util::dt((int) $w['created_at'])), '<code class="text-xs">' . V::e($w['event']) . '</code>', V::badge($w['status']), (int) $w['attempts'],
            '<span class="text-xs text-gx-muted">' . V::e($w['status'] === 'sent' ? 'delivered ' . Util::dt((int) $w['sent_at']) : ($w['last_error'] ?? ($w['status'] === 'queued' ? 'next try ' . Util::dt((int) $w['next_attempt_at']) : ''))) . '</span>'],
            Db::all('SELECT * FROM webhook_outbox ORDER BY id DESC LIMIT 25'));
        $outbox = V::card(V::table(['Queued', 'Event', 'Status', 'Tries', 'Result'], $log, 'Nothing sent yet.'), 'Recent webhook deliveries', '', 'clock');
        $orders = (int) Db::val("SELECT COUNT(*) FROM shop_orders WHERE source = ? AND status NOT IN ('deleted','purged')", [Store::SOURCE]);
        $custs = (int) Db::val("SELECT COUNT(*) FROM customers WHERE external_ref LIKE 'geckox:%'");
        $stats = '<div class="mb-6 grid gap-4 sm:grid-cols-3">' . V::kpi('Store customers', $custs, 'green', 'users') . V::kpi('Order lines delivered', $orders, 'sky', 'cart') .
            V::kpi('Webhooks waiting', (int) Db::val("SELECT COUNT(*) FROM webhook_outbox WHERE status = 'queued'"), 'amber', 'bolt') . '</div>' .
            '<p class="-mt-3 mb-6 text-sm">' . V::link('/admin/orders', [], 'See the orders →') . '</p>';

        $ssoOn = Util::setting('store_sso_enabled', '0') === '1';
        $sso = V::card('<p class="text-sm leading-relaxed text-gx-muted">Lets staff open this panel from the geckox.net admin with one click. The website sends a signed link ' .
            '(signed with an API key above, valid 60 seconds, usable once). It signs in the admin here with the <b class="text-gx-ink">same e-mail</b> as the staff member on the website. ' .
            'Admins with two-step sign-in still type their code. Admins without an account here, or disabled ones, are refused.</p>' .
            '<p class="mt-3 text-sm leading-relaxed text-gx-muted">The other way round, a <b class="text-gx-ink">geckox.net admin</b> link at the top of the sidebar opens the website admin as the staff member with your e-mail. ' .
            'It is signed with the API key the website uses and goes to <span class="font-mono text-xs">' . V::e((Store::websiteUrl() ?? 'the address below') . '/license-sso') . '</span>. Turn on the matching switch in the website’s License settings too.</p>' .
            V::form('/admin/integrations/sso', '<label class="mt-4 flex items-center gap-3 text-sm font-medium"><input type="checkbox" name="enabled" value="1" class="h-4 w-4"' . ($ssoOn ? ' checked' : '') . '> Allow sign-in from the geckox.net admin</label>' .
                '<label class="mt-3 flex items-center gap-3 text-sm font-medium"><input type="checkbox" name="out" value="1" class="h-4 w-4"' . (Util::setting('store_sso_out_enabled', '0') === '1' ? ' checked' : '') . '> Show the one-click “geckox.net admin” button here</label>' .
                '<div class="mt-4 max-w-md">' . V::input('site_url', 'geckox.net address', Util::setting('store_site_url', ''), 'url', ['placeholder' => Store::websiteUrl() ?? 'https://'],
                    Util::setting('store_site_url', '') === '' && Store::websiteUrl() !== null ? 'Empty: the webhook URL’s site is used.' : 'The website the button opens, e.g. its home page address. Only the https:// site part is kept.') . '</div>' .
                (Util::setting('store_sso_out_enabled', '0') === '1' && Store::websiteUrl() === null ? '<p class="mt-3 rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-900">The button is on, but it needs the geckox.net address above to work.</p>' : '') .
                '<div class="mt-4">' . V::button('Save', 'secondary gx-btn-sm') . '</div>', ''), 'Website sign-in', '', 'lock');

        echo V::page('geckox.net Store API', $stats . $intro . $keys . $hook . $sso . $outbox, $u, 'Connect the geckox.net website so purchases issue licenses automatically.');
    }

    private static function keys(): void
    {
        $u = Auth::require('settings.edit');
        if (Http::post('do') === 'create') {
            self::integrations(Store::createClient(Http::post('name'), Http::post('allowed_ips'), (int) $u['id']));
            return;
        }
        if (Http::post('do') === 'revoke') {
            Store::revokeClient(Http::int('id'), (int) $u['id']);
            Http::flash('API key revoked. Requests signed with it are refused from now on.');
        }
        if (Http::post('do') === 'delete') {
            $c = Store::deleteClient(Http::int('id'), (int) $u['id']);
            Http::flash('API key "' . $c['name'] . '" deleted.');
        }
        Http::redirect('/admin/integrations');
    }

    private static function webhook(): void
    {
        $u = Auth::require('settings.edit');
        switch (Http::post('do')) {
            case 'save':
                $url = Http::post('url');
                if ($url !== '' && (!filter_var($url, FILTER_VALIDATE_URL) || (Config::get('require_https', true) && !str_starts_with(strtolower($url), 'https://')))) {
                    throw new ApiError('VALIDATION', 'Enter a full https:// address.');
                }
                Util::saveSetting('store_webhook_url', $url);
                Util::saveSetting('store_self_release_per_30d', (string) max(0, min(20, Http::int('self_release'))));
                foreach (['reminder_days' => 'expiry_reminder_days', 'trial_reminder_days' => 'trial_reminder_days'] as $field => $setting) {
                    $raw = trim(Http::post($field));
                    if ($raw !== '' && !preg_match('/^\s*\d{1,2}(\s*,\s*\d{1,2})*\s*$/', $raw)) {
                        throw new ApiError('VALIDATION', 'Reminder days: whole numbers separated by commas, e.g. 14,7,3,1.');
                    }
                    $days = $raw === '' ? [] : array_values(array_unique(array_filter(array_map('intval', explode(',', $raw)), fn ($d) => $d >= 1 && $d <= 60)));
                    rsort($days);
                    Util::saveSetting($setting, implode(',', $days));                          // saved empty = no reminders (unset = the default)
                }
                Util::security('info', 'store.webhook_saved', ['url' => $url], (int) $u['id']);
                Http::flash('Saved.' . ($url !== '' && Store::webhookSecret() === null ? ' Now create the signing secret.' : ''));
                break;
            case 'secret':
                self::integrations([], Store::newWebhookSecret((int) $u['id']));
                return;
            case 'test':
                if (Util::setting('store_webhook_url', '') === '' || Store::webhookSecret() === null) {
                    throw new ApiError('VALIDATION', 'Save the webhook URL and create the signing secret first.');
                }
                Store::enqueue('ping', ['message' => 'Test event from the GeckoX license panel', 'sent_by' => $u['name']]);
                [$ok, $bad] = Store::deliver(5, 8);
                Http::flash($ok ? 'Test event delivered.' : 'The test event could not be delivered yet. See the result in the table below.', $ok ? 'ok' : 'error');
                break;
            case 'retry':
                $n = Db::q("UPDATE webhook_outbox SET status = 'queued', next_attempt_at = 0, attempts = 0 WHERE status = 'failed'")->rowCount();
                [$ok] = Store::deliver(50, 8);
                Http::flash($n . ' failed event(s) queued again, ' . $ok . ' delivered now.');
                break;
        }
        Http::redirect('/admin/integrations');
    }

    // ================================================================== customer name check (2.2)

    /** Customers whose personal name is probably not a personal name: same as the business, an e-mail, or a placeholder. */
    private const NAME_SUSPECT = "(LOWER(TRIM(c.name)) = LOWER(TRIM(c.pharmacy_name)) OR c.name LIKE '%@%' OR c.name LIKE 'geckox.net customer %')";

    /**
     * GET /admin/customers/names: lists customers whose "name" looks like the business name (or an e-mail / placeholder),
     * so the Licenses list shows the person. Fix one here, or ask geckox.net to send the profiles again (it then re-sends
     * name = person, business = company with PUT /customers/{external_id}).
     */
    private static function names(): void
    {
        $u = Auth::require('customers.edit');
        $page = max(1, (int) Http::get('page', '1'));
        $per = 50;
        $where = self::NAME_SUSPECT;
        $total = (int) Db::val("SELECT COUNT(*) FROM customers c WHERE $where");
        $store = Store::ready() ? (int) Db::val("SELECT COUNT(*) FROM customers c WHERE $where AND c.external_ref LIKE 'geckox:%'") : 0;
        $list = Db::all("SELECT c.* FROM customers c WHERE $where ORDER BY c.id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
        $rows = array_map(fn ($c) => [
            V::link('/admin/customers/view', ['id' => $c['id']], '#' . $c['id']) . (!empty($c['external_ref']) ? ' <span class="gx-chip">geckox.net</span>' : ''),
            '<div class="text-sm">' . V::e($c['email'] ?: $c['mobile']) . '</div>',
            V::form('/admin/customers/names', '<input type="hidden" name="do" value="fix"><input type="hidden" name="id" value="' . (int) $c['id'] . '">' .
                '<input class="gx-input !py-1.5 text-sm" name="name" value="' . V::e($c['name']) . '" maxlength="160" required aria-label="Personal name of customer #' . (int) $c['id'] . '">' .
                '<input class="gx-input !py-1.5 text-sm" name="business" value="' . V::e($c['pharmacy_name']) . '" maxlength="190" required aria-label="Business name of customer #' . (int) $c['id'] . '">' .
                V::button('Save', 'secondary gx-btn-sm'), 'grid gap-2 md:grid-cols-[1fr_1fr_auto] md:items-center'),
        ], $list);
        $sync = '';
        if ($store > 0) {
            $sync = Util::setting('store_webhook_url', '') === ''
                ? '<p class="text-sm text-gx-muted">Set the webhook URL in ' . V::link('/admin/integrations', [], 'geckox.net Store API') . ' to ask the website for these profiles again.</p>'
                : V::form('/admin/customers/names', '<input type="hidden" name="do" value="sync">' . V::button('Ask geckox.net to resend ' . $store . ' profile' . ($store === 1 ? '' : 's'), 'primary gx-btn-sm'), '');
        }
        $intro = V::card('<div class="space-y-2 text-sm leading-relaxed text-gx-muted"><p>The Licenses list shows the <b class="text-gx-ink">personal name</b> with the business under it. ' .
            'These customers have a name that is the same as the business name, an e-mail address or a placeholder, usually because the business name was sent as the name.</p>' .
            '<p>Type the person\'s name and the business name and press Save, or, for geckox.net customers, ask the website to send the profiles again: it re-sends each one with ' .
            'the name and business in the right fields and they are corrected here automatically. A sole trader whose business really is their own name can be left as it is.</p></div>' .
            ($sync !== '' ? '<div class="mt-4 flex flex-wrap items-center gap-3">' . $sync . '</div>' : ''), 'Customer names to check', '', 'users');
        echo V::page('Check customer names', $intro . V::card(V::table(['Customer', 'Contact', 'Personal name · Business name'], $rows, 'Nothing to check: every customer has a separate personal name.') .
            V::pager($page, $total, $per, [], '/admin/customers/names'), $total . ' to check'), $u);
    }

    private static function namesSave(): void
    {
        $u = Auth::require('customers.edit');
        if (Http::post('do') === 'sync') {
            $ids = array_map('intval', array_column(Db::all('SELECT c.id FROM customers c WHERE ' . self::NAME_SUSPECT . " AND c.external_ref LIKE 'geckox:%'"), 'id'));
            $n = Store::requestCustomerSync($ids, (int) $u['id']);
            Http::flash($n ? 'Asked geckox.net to send ' . $n . ' profile(s) again. Names are corrected here as the website answers.' : 'Nothing was sent: no geckox.net customers to check, or the webhook URL is not set.', $n ? 'ok' : 'error');
            Http::redirect('/admin/customers/names');
        }
        $id = Http::int('id');
        $c = Db::one('SELECT * FROM customers WHERE id = ?', [$id]) ?? throw new ApiError('NOT_FOUND', 'Customer not found', 404);
        $name = mb_substr(trim(Http::post('name')), 0, 160);
        $biz = mb_substr(trim(Http::post('business')), 0, 190);
        if ($name === '' || $biz === '') {
            throw new ApiError('VALIDATION', 'Both the personal name and the business name are needed.');
        }
        $set = array_filter(['name' => $name !== $c['name'] ? $name : null, 'pharmacy_name' => $biz !== $c['pharmacy_name'] ? $biz : null], fn ($v) => $v !== null);
        if ($set) {
            Db::update('customers', $set + ['updated_at' => Util::now()], 'id = ?', [$id]);
            Util::event('admin', (string) $u['id'], null, $id, 'customer.updated', ['fields' => implode(',', array_keys($set)), 'via' => 'name check',
                'previous' => array_intersect_key($c, $set)]);
        }
        Http::flash($set ? 'Customer #' . $id . ' saved.' : 'Nothing changed for customer #' . $id . '.');
        Http::redirect('/admin/customers/names', Http::int('page') > 1 ? ['page' => (string) Http::int('page')] : []);
    }

    // ================================================================== website sign-in (SSO)

    private static function ssoSave(): void
    {
        $u = Auth::require('settings.edit');
        $on = Http::post('enabled') === '1';
        $out = Http::post('out') === '1';
        if ($on !== (Util::setting('store_sso_enabled', '0') === '1')) {
            Util::security('warning', $on ? 'store.sso_enabled' : 'store.sso_disabled', [], (int) $u['id']);
        }
        if ($out !== (Util::setting('store_sso_out_enabled', '0') === '1')) {
            Util::security('warning', $out ? 'store.sso_out_enabled' : 'store.sso_out_disabled', [], (int) $u['id']);
        }
        $site = trim(Http::post('site_url'));
        if ($site !== '' && Store::origin($site) === null) {
            throw new ApiError('VALIDATION', 'Enter the geckox.net address as a full https:// address.');
        }
        $site = $site === '' ? '' : (string) Store::origin($site);
        if ($site !== Util::setting('store_site_url', '')) {
            Util::security('warning', 'store.site_url_changed', ['to' => $site], (int) $u['id']);
        }
        Util::saveSetting('store_site_url', $site);
        Util::saveSetting('store_sso_enabled', $on ? '1' : '0');
        Util::saveSetting('store_sso_out_enabled', $out ? '1' : '0');
        Http::flash('Website sign-in saved.');
        Http::redirect('/admin/integrations');
    }

    /** GET /admin/to-website?to=/panel/… : one click from here to the geckox.net admin (see Store::websiteSignInUrl). */
    private static function toWebsite(): void
    {
        $u = Auth::require('view');
        $to = Http::get('to', '/panel');
        if (!preg_match('#^/[A-Za-z0-9/_-]{0,120}$#', $to) || str_contains($to, '//')) {
            $to = '/panel';
        }
        $url = Store::websiteSignInOn() ? Store::websiteSignInUrl((string) $u['email'], $to) : null;
        if ($url === null) {
            $why = !Store::websiteButtonOn() ? 'turn on the button in System → geckox.net Store API → Website sign-in.'
                : (Store::websiteUrl() === null ? 'type the geckox.net address in System → geckox.net Store API → Website sign-in.' : 'create an API key in System → geckox.net Store API.');
            Http::flash('Sign-in to geckox.net is not ready yet: ' . $why, 'error');
            Http::redirect(Auth::can($u, 'settings.edit') ? '/admin/integrations' : '/admin');
        }
        Util::security('info', 'admin.sso_to_website', [], (int) $u['id']);
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store');
        header('Location: ' . $url, true, 303);
        exit;
    }

    /**
     * GET /admin/sso?k=KEY_ID&e=EMAIL&to=PATH&t=TS&n=NONCE&s=SIG
     * s = hex HMAC-SHA256(API key secret, "sso\n" + e + "\n" + to + "\n" + t + "\n" + n), 60-second window, one-time nonce.
     */
    private static function sso(): void
    {
        $fail = function (string $why, string $event, string $level = 'warning'): never {
            Util::security($level, $event, ['ip' => Util::ip()]);
            http_response_code(403);
            echo V::page('Sign-in link not accepted', V::card('<p class="text-sm">' . V::e($why) . '</p><p class="mt-4">' . V::btnLink('/admin/login', [], 'Sign in with your password', 'secondary') . '</p>'), null);
            exit;
        };
        if (!Store::ready() || Util::setting('store_sso_enabled', '0') !== '1') {
            $fail('Sign-in from the geckox.net admin is switched off on this panel (System → geckox.net Store API → Website sign-in).', 'store.sso_off', 'info');
        }
        if (!Util::rateLimit('sso:ip:' . Util::ip(), 30, 3600)) {
            $fail('Too many sign-in links from this network. Try again later.', 'store.sso_rate_limited');
        }
        $kid = Http::get('k');
        $email = strtolower(trim(Http::get('e')));
        $to = Http::get('to', '/admin');
        $ts = Http::get('t');
        $nonce = Http::get('n');
        $sig = strtolower(Http::get('s'));
        if (!preg_match('/^gxk_[A-Za-z0-9]{8,40}$/', $kid) || !filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/^[A-Za-z0-9_-]{16,48}$/', $nonce)
            || !preg_match('/^[0-9a-f]{64}$/', $sig) || !ctype_digit($ts) || strlen($to) > 200) {
            $fail('This sign-in link is incomplete.', 'store.sso_malformed');
        }
        if (abs(Util::now() - (int) $ts) > 60) {
            $fail('This sign-in link has expired. Click the button in the geckox.net admin again (and check that both servers show the right time).', 'store.sso_expired', 'info');
        }
        $c = Db::one("SELECT * FROM api_clients WHERE key_id = ? AND status = 'active'", [$kid]);
        $secret = $c ? Crypto::open($c['secret_enc'], 'api-client') : null;
        $expected = hash_hmac('sha256', "sso\n" . $email . "\n" . $to . "\n" . $ts . "\n" . $nonce, (string) $secret);
        if ($secret === null || !hash_equals($expected, $sig)) {
            $fail('This sign-in link is not valid.', 'store.sso_bad_signature');
        }
        try {
            Db::insert('api_nonces', ['nonce' => 'sso:' . $nonce, 'client_id' => (int) $c['id'], 'expires_at' => Util::now() + 600]);
        } catch (\PDOException) {
            $fail('This sign-in link was already used. Click the button in the geckox.net admin again.', 'store.sso_replay');
        }
        $admin = Db::one('SELECT * FROM admins WHERE email = ?', [$email]);
        if (!$admin) {
            $fail('There is no admin here with the e-mail ' . $email . '. Ask a Super Admin to add you, or sign in with your password.', 'store.sso_unknown_admin', 'info');
        }
        $after = self::safeAdminPath($to);
        $r = Auth::trustedLogin($admin, $to);
        if (isset($r['refused'])) {
            $fail('This admin account is disabled or temporarily locked.', 'store.sso_refused');
        }
        if (isset($r['pending_2fa'])) {
            Http::redirect('/admin/login/verify');
        }
        Http::redirect($after[0], $after[1]);
    }

    /**
     * Only pages inside the admin, never the sign-in pages themselves; an optional ?q= search term is kept.
     *
     * @return array{0:string,1:array<string,string>}
     */
    public static function safeAdminPath(string $to): array
    {
        $path = (string) parse_url($to, PHP_URL_PATH);
        parse_str((string) parse_url($to, PHP_URL_QUERY), $q);
        if (!preg_match('#^/admin(/[A-Za-z0-9/_-]*)?$#', $path) || preg_match('#^/admin/(sso|login|logout|forgot|reset)#', $path) || str_contains($to, '//')) {
            return ['/admin', []];
        }
        $out = [];
        if (isset($q['q']) && is_string($q['q']) && preg_match('/^[A-Za-z0-9@._ -]{1,120}$/', $q['q'])) {
            $out['q'] = $q['q'];
        }

        return [rtrim($path, '/') ?: '/admin', $out];
    }
}
