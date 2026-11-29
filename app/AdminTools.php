<?php
/**
 * Admin screens added in 2.0: global search and the geckox.net store connection
 * (API keys, webhook URL and secret, delivery log). Same auth, CSRF, permissions and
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
            WHERE o.order_number = ? OR o.order_ref = ? ORDER BY o.id DESC LIMIT 20', [ltrim($q, '#'), ltrim($q, '#')]);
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
            $body .= V::card(V::table(['Order', 'Shop', 'Item', 'Status', 'License'], array_map(function ($o) use ($lic) {
                $l = '';
                if ($o['public_id']) {
                    [$path, $qq] = $lic($o['license_id'], $o['product_id'], $o['kind']);
                    $l = V::link($path, $qq, $o['public_id']);
                }
                return ['#' . V::e($o['order_number']), V::e($o['source'] === Store::SOURCE ? 'geckox.net' : 'WooCommerce'), V::e($o['item_name'] ?: $o['action']), V::badge($o['status']), $l];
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
            echo V::page('geckox.net Store', V::card('<div class="gx-note">Apply the 2.0 database update first: ' . V::link('/admin/database', [], 'System → Database Updates') . '.</div>'), $u);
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
        $rows = array_map(fn ($c) => ['<div class="font-medium">' . V::e($c['name']) . '</div><code class="text-xs text-gx-muted">' . V::e($c['key_id']) . '</code>',
            V::badge($c['status'] === 'active' ? 'active' : 'revoked'), V::e($c['allowed_ips'] ?: 'any'), V::e(Util::dt((int) $c['created_at'])),
            V::e((int) $c['last_used_at'] ? Util::dt((int) $c['last_used_at']) . ' · ' . $c['last_ip'] : 'never'),
            $c['status'] === 'active' ? V::form('/admin/integrations/keys', '<input type="hidden" name="do" value="revoke"><input type="hidden" name="id" value="' . (int) $c['id'] . '">' .
                '<button class="gx-btn gx-btn-sm gx-btn-danger-outline">Revoke</button>', '') : ''], Db::all('SELECT * FROM api_clients ORDER BY id DESC'));
        $keys = V::card($created . V::table(['Key', 'Status', 'Allowed IPs', 'Created', 'Last used', ''], $rows, 'No API keys yet. Create one for the geckox.net website.') .
            '<div class="mt-5 border-t border-gx-line pt-5">' . V::form('/admin/integrations/keys', '<input type="hidden" name="do" value="create"><div class="grid gap-4 md:grid-cols-[1fr_1fr_auto] md:items-end">' .
                V::input('name', 'Name', 'geckox.net production', 'text', ['required' => true, 'maxlength' => '80']) .
                V::input('allowed_ips', 'Allowed server IPs (optional)', '', 'text', ['placeholder' => 'e.g. 203.0.113.10'], 'Comma separated. Leave empty to allow any IP.') .
                '<div class="md:pt-[30px]">' . V::button('Create API key') . '</div></div>', ''), 'API keys', '', 'key');

        $url = Util::setting('store_webhook_url', '');
        $hint = Util::setting('store_webhook_secret_hint', '');
        $secretBox = $newSecret !== '' ? '<div class="mb-4 space-y-2 rounded-2xl border border-gx-accent/40 bg-gx-mint/50 p-4"><p class="text-sm font-semibold text-gx-forest">New webhook signing secret. Put it in the website\'s settings now: it is shown only once.</p>' . V::copyBox($newSecret, 'sm') . '</div>' : '';
        $hook = V::card($secretBox . V::form('/admin/integrations/webhook', '<input type="hidden" name="do" value="save"><div class="grid gap-4 md:grid-cols-[1fr_220px] md:items-end">' .
            V::input('url', 'Webhook URL on geckox.net', $url, 'url', ['placeholder' => 'https://geckox.net/wp-json/geckox/v1/license-webhook', 'maxlength' => '255'], 'HTTPS only. Leave empty to stop sending events.') .
            V::input('self_release', 'Device releases per 30 days', Util::setting('store_self_release_per_30d', '2'), 'number', ['min' => '0', 'max' => '20'], 'How often a customer may free a device slot from the portal.') . '</div>' .
            '<div class="flex flex-wrap items-center gap-2">' . V::button('Save') . '</div>', 'space-y-4') .
            '<div class="mt-5 flex flex-wrap items-center gap-2 border-t border-gx-line pt-5 text-sm"><span class="text-gx-muted">Signing secret: ' . ($hint !== '' ? 'ends with <code class="gx-code">' . V::e($hint) . '</code>' : 'not created') . '</span>' .
            V::form('/admin/integrations/webhook', '<input type="hidden" name="do" value="secret">' . V::button($hint !== '' ? 'New secret' : 'Create secret', 'secondary gx-btn-sm'), 'ml-auto') .
            V::form('/admin/integrations/webhook', '<input type="hidden" name="do" value="test">' . V::button('Send test event', 'secondary gx-btn-sm'), '') .
            V::form('/admin/integrations/webhook', '<input type="hidden" name="do" value="retry">' . V::button('Retry failed', 'secondary gx-btn-sm'), '') . '</div>', 'Webhook', '', 'bolt');

        $log = array_map(fn ($w) => [V::e(Util::dt((int) $w['created_at'])), '<code class="text-xs">' . V::e($w['event']) . '</code>', V::badge($w['status']), (int) $w['attempts'],
            '<span class="text-xs text-gx-muted">' . V::e($w['status'] === 'sent' ? 'delivered ' . Util::dt((int) $w['sent_at']) : ($w['last_error'] ?? ($w['status'] === 'queued' ? 'next try ' . Util::dt((int) $w['next_attempt_at']) : ''))) . '</span>'],
            Db::all('SELECT * FROM webhook_outbox ORDER BY id DESC LIMIT 25'));
        $outbox = V::card(V::table(['Queued', 'Event', 'Status', 'Tries', 'Result'], $log, 'Nothing sent yet.'), 'Recent webhook deliveries', '', 'clock');
        $orders = (int) Db::val('SELECT COUNT(*) FROM shop_orders WHERE source = ?', [Store::SOURCE]);
        $custs = (int) Db::val("SELECT COUNT(*) FROM customers WHERE external_ref LIKE 'geckox:%'");
        $stats = '<div class="mb-6 grid gap-4 sm:grid-cols-3">' . V::kpi('Store customers', $custs, 'green', 'users') . V::kpi('Order lines delivered', $orders, 'sky', 'cart') .
            V::kpi('Webhooks waiting', (int) Db::val("SELECT COUNT(*) FROM webhook_outbox WHERE status = 'queued'"), 'amber', 'bolt') . '</div>';

        echo V::page('geckox.net Store', $stats . $intro . $keys . $hook . $outbox, $u, 'Connect the geckox.net website so purchases issue licenses automatically.');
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
}
