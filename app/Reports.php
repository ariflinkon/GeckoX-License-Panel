<?php
/**
 * Admin → Reports (2.2): one page with four reports, each with a date range, a product filter, headline figures
 * and a CSV export of its rows.
 *
 *   Trials             trials issued in the range: activated, still running, ended, upgraded to paid, by product
 *   Licenses           device licenses (lifetime / fixed period) sold in the range, renewals, current state, by product
 *   Subscriptions      server subscriptions: running, in grace, ended (churned), new and renewed in the range, by plan
 *   Trial conversions  trials that became paid in the range, time to convert, by product
 *
 * "In the range" uses the record's own date: when the trial / license / period was created, or when it was converted.
 * Current-state figures (running, ended…) are as of now. Read-only; called from Admin::handle (GET /admin/reports).
 */
declare(strict_types=1);

namespace GeckoX;

use GeckoX\View as V;

final class Reports
{
    public const TABS = ['trials' => 'Trials', 'licenses' => 'Licenses', 'subscriptions' => 'Subscriptions', 'conversions' => 'Trial conversions'];
    private const RANGES = ['7d' => ['Last 7 days', 7], '30d' => ['Last 30 days', 30], '90d' => ['Last 90 days', 90], '365d' => ['Last 12 months', 365], 'all' => ['All time', 0]];

    public static function page(): void
    {
        $u = Auth::require('view');
        $tab = isset(self::TABS[Http::get('tab')]) ? Http::get('tab') : 'trials';
        [$from, $to, $label, $rangeKey] = self::range();
        $pid = ctype_digit(Http::get('product_id')) ? (int) Http::get('product_id') : 0;
        $r = match ($tab) {
            'licenses' => self::licenses($from, $to, $pid),
            'subscriptions' => self::subscriptions($from, $to, $pid),
            'conversions' => self::conversions($from, $to, $pid),
            default => self::trials($from, $to, $pid),
        };
        $keep = array_filter(['range' => $rangeKey === 'custom' ? '' : $rangeKey, 'from' => $rangeKey === 'custom' ? Http::get('from') : '',
            'to' => $rangeKey === 'custom' ? Http::get('to') : '', 'product_id' => $pid ?: ''], fn ($v) => $v !== '' && $v !== null);
        if (Http::get('export') === 'csv') {
            Auth::require('export');
            self::csv($tab, $r['csv'][0], $r['csv'][1], $u);
            return;
        }

        $opts = [];
        foreach (self::RANGES as $k => [$l]) {
            $opts[$k] = $l;
        }
        $opts['custom'] = 'Dates below';
        $products = ['' => 'All products'];
        foreach (Catalog::grouped(null, false) as $group => $items) {
            $products[$group] = $items;
        }
        $filters = '<form method="get" class="flex flex-wrap items-end gap-3"><input type="hidden" name="tab" value="' . V::e($tab) . '">' .
            V::select('range', 'Period', $opts, $rangeKey) .
            V::input('from', 'From', $rangeKey === 'custom' ? Http::get('from') : '', 'date') . V::input('to', 'To', $rangeKey === 'custom' ? Http::get('to') : '', 'date') .
            V::select('product_id', 'Product', $products, $pid ? (string) $pid : '') . V::button('Show', 'secondary') .
            (Auth::can($u, 'export') ? '<div class="ml-auto">' . V::btnLink('/admin/reports', ['tab' => $tab, 'export' => 'csv'] + $keep, 'Export CSV', 'secondary', 'download') . '</div>' : '') . '</form>';

        $kpis = '<div class="mb-6 grid grid-cols-2 gap-4 md:grid-cols-3 xl:grid-cols-6">';
        foreach ($r['kpis'] as $k) {
            $kpis .= V::kpi(...$k);
        }
        $kpis .= '</div>';
        $cards = '';
        foreach ($r['cards'] as [$title, $head, $rows, $empty]) {
            $cards .= V::card(V::table($head, $rows, $empty), $title);
        }
        $note = $r['note'] ?? '';

        echo V::page('Reports', V::tabs('/admin/reports', 'tab', array_map(fn ($t) => V::e($t), self::TABS), $tab, $keep) . V::card($filters) .
            '<p class="-mt-3 mb-4 text-sm text-gx-muted">' . V::e(self::TABS[$tab]) . ' · ' . V::e($label) . ($note !== '' ? ' · ' . $note : '') . '</p>' . $kpis . $cards, $u,
            'Trials, licenses, subscriptions and trial conversions, each with its own figures. Pick a period and a product; Export CSV downloads the rows behind the report.');
    }

    // ================================================================== reports

    private static function trials(int $from, int $to, int $pid): array
    {
        $now = Util::now();
        [$w, $p] = self::where("l.type = 'trial' AND l.created_at BETWEEN ? AND ?", [$from, $to], $pid);
        $sums = "COUNT(*) AS n, SUM(CASE WHEN l.trial_started_at > 0 THEN 1 ELSE 0 END) AS started,
            SUM(CASE WHEN l.status = 'active' AND (l.trial_expires_at = 0 OR l.trial_expires_at > $now) THEN 1 ELSE 0 END) AS live,
            SUM(CASE WHEN l.status = 'expired' OR (l.status = 'active' AND l.trial_expires_at > 0 AND l.trial_expires_at <= $now) THEN 1 ELSE 0 END) AS ended,
            SUM(CASE WHEN l.status = 'converted' THEN 1 ELSE 0 END) AS conv";
        $t = array_map('intval', Db::one("SELECT $sums FROM licenses l WHERE $w", $p) ?? []);
        $byProduct = array_map(fn ($r) => [V::e($r['name']), (int) $r['n'], (int) $r['started'], (int) $r['live'], (int) $r['ended'], (int) $r['conv'], V::e(self::pct((int) $r['conv'], (int) $r['n']))],
            Db::all("SELECT p.name, $sums FROM licenses l JOIN products p ON p.id = l.product_id WHERE $w GROUP BY p.id, p.name ORDER BY n DESC, p.name", $p));
        $byLength = array_map(fn ($r) => [V::e(Admin::duration((int) $r['trial_minutes'])), (int) $r['n'], (int) $r['conv'], V::e(self::pct((int) $r['conv'], (int) $r['n']))],
            Db::all("SELECT l.trial_minutes, $sums FROM licenses l WHERE $w GROUP BY l.trial_minutes ORDER BY l.trial_minutes", $p));
        $rows = Db::all("SELECT l.*, p.name AS product, c.name AS cname, c.pharmacy_name, c.mobile, c.email, n.public_id AS converted_to FROM licenses l JOIN products p ON p.id = l.product_id
            JOIN customers c ON c.id = l.customer_id LEFT JOIN licenses n ON n.id = l.converted_to_id WHERE $w ORDER BY l.id DESC", $p);
        $csv = [['Trial', 'Product', 'Customer', 'Business', 'Mobile', 'E-mail', 'Length', 'Issued', 'Started', 'Ends', 'Status', 'Upgraded to'],
            array_map(fn ($l) => [$l['public_id'], $l['product'], $l['cname'], $l['pharmacy_name'], $l['mobile'], $l['email'], Admin::duration((int) $l['trial_minutes']),
                Util::dt($l['created_at']), Util::dt($l['trial_started_at']), Util::dt($l['trial_expires_at']), self::trialState($l, $now), $l['converted_to']], $rows)];

        return [
            'kpis' => [['Trials issued', $t['n'] ?? 0, 'slate', 'clock'], ['Started', $t['started'] ?? 0, 'sky', 'bolt', 'activated on a device'],
                ['Still running', $t['live'] ?? 0, 'green', 'check'], ['Ended', $t['ended'] ?? 0, 'amber', 'calendar'],
                ['Upgraded to paid', $t['conv'] ?? 0, 'leaf', 'trend'], ['Trial → paid', self::pct($t['conv'] ?? 0, $t['n'] ?? 0), 'teal', 'pie']],
            'cards' => [['By product', ['Product', 'Issued', 'Started', 'Running', 'Ended', 'Upgraded', 'Rate'], $byProduct, 'No trials in this period.'],
                ['By trial length', ['Length', 'Issued', 'Upgraded', 'Rate'], $byLength, 'No trials in this period.'],
                ['Latest trials', ['Trial', 'Product', 'Customer', 'Issued', 'Ends', 'Status'], array_map(fn ($l) => [V::link('/admin/licenses/view', ['id' => $l['id']], $l['public_id']), V::e($l['product']),
                    V::e($l['cname']) . '<div class="text-xs text-gx-muted">' . V::e($l['pharmacy_name']) . '</div>', V::e(Util::dt($l['created_at'], false)), V::e(Util::dt($l['trial_expires_at'], false)),
                    V::badge(self::trialState($l, $now))], array_slice($rows, 0, 25)), 'No trials in this period.']],
            'csv' => $csv,
        ];
    }

    private static function licenses(int $from, int $to, int $pid): array
    {
        $now = Util::now();
        [$w, $p] = self::where("l.type IN ('lifetime','term') AND l.created_at BETWEEN ? AND ?", [$from, $to], $pid);
        [$wAll, $pAll] = self::where("l.type IN ('lifetime','term')", [], $pid);
        [$wRen, $pRen] = self::where("e.action IN ('license.renewed','license.made_lifetime') AND e.at BETWEEN ? AND ? AND l.type IN ('lifetime','term')", [$from, $to], $pid);
        $new = array_map('intval', Db::one("SELECT COUNT(*) AS n, SUM(CASE WHEN l.type = 'lifetime' THEN 1 ELSE 0 END) AS life, SUM(CASE WHEN l.type = 'term' THEN 1 ELSE 0 END) AS term,
            SUM(CASE WHEN l.converted_from_id IS NOT NULL THEN 1 ELSE 0 END) AS from_trial FROM licenses l WHERE $w", $p) ?? []);
        $state = "SUM(CASE WHEN l.status = 'active' AND (l.type = 'lifetime' OR l.expires_at = 0 OR l.expires_at > $now) THEN 1 ELSE 0 END) AS live,
            SUM(CASE WHEN l.status = 'expired' OR (l.status = 'active' AND l.type = 'term' AND l.expires_at > 0 AND l.expires_at <= $now) THEN 1 ELSE 0 END) AS ended,
            SUM(CASE WHEN l.status = 'suspended' THEN 1 ELSE 0 END) AS susp, SUM(CASE WHEN l.status = 'revoked' THEN 1 ELSE 0 END) AS revoked";
        $cur = array_map('intval', Db::one("SELECT $state FROM licenses l WHERE $wAll", $pAll) ?? []);
        $renewals = (int) Db::val("SELECT COUNT(*) FROM events e JOIN licenses l ON l.id = e.license_id WHERE $wRen", $pRen);

        $prod = [];
        foreach (Db::all("SELECT p.id, p.name, SUM(CASE WHEN l.type = 'lifetime' AND l.created_at BETWEEN $from AND $to THEN 1 ELSE 0 END) AS life,
            SUM(CASE WHEN l.type = 'term' AND l.created_at BETWEEN $from AND $to THEN 1 ELSE 0 END) AS term, $state
            FROM licenses l JOIN products p ON p.id = l.product_id WHERE $wAll GROUP BY p.id, p.name ORDER BY p.name", $pAll) as $r) {
            $prod[(int) $r['id']] = $r + ['ren' => 0];
        }
        foreach (Db::all("SELECT l.product_id, COUNT(*) AS n FROM events e JOIN licenses l ON l.id = e.license_id WHERE $wRen GROUP BY l.product_id", $pRen) as $r) {
            if (isset($prod[(int) $r['product_id']])) {
                $prod[(int) $r['product_id']]['ren'] = (int) $r['n'];
            }
        }
        $byProduct = array_map(fn ($r) => [V::e($r['name']), (int) $r['life'], (int) $r['term'], (int) $r['ren'], (int) $r['live'], (int) $r['ended'], (int) $r['susp'] + (int) $r['revoked']], array_values($prod));
        $ren = array_map(function ($e) {
            $d = json_decode((string) $e['detail'], true) ?: [];
            $added = $e['action'] === 'license.made_lifetime' ? 'Made lifetime' : '+' . LicenseService::monthsLabel((int) ($d['added_months'] ?? 0));
            $end = (int) ($d['new']['expires_at'] ?? 0);

            return [V::e(Util::dt($e['at'])), V::link('/admin/licenses/view', ['id' => $e['license_id']], $e['public_id']), V::e($e['product']), V::e($e['cname']), V::e($added),
                V::e($end ? Util::dt($end, false) : ($e['action'] === 'license.made_lifetime' ? 'never' : 'from activation')), V::e($e['actor_type'] === 'store' ? 'geckox.net' : $e['actor_type'])];
        }, Db::all("SELECT e.*, l.public_id, p.name AS product, c.name AS cname FROM events e JOIN licenses l ON l.id = e.license_id JOIN products p ON p.id = l.product_id
            JOIN customers c ON c.id = l.customer_id WHERE $wRen ORDER BY e.id DESC LIMIT 50", $pRen));
        $rows = Db::all("SELECT l.*, p.name AS product, c.name AS cname, c.pharmacy_name, c.mobile, c.email, t.public_id AS from_trial FROM licenses l JOIN products p ON p.id = l.product_id
            JOIN customers c ON c.id = l.customer_id LEFT JOIN licenses t ON t.id = l.converted_from_id WHERE $w ORDER BY l.id DESC", $p);
        $renCount = [];
        if ($rows) {
            foreach (Db::all("SELECT e.license_id, COUNT(*) AS n FROM events e JOIN licenses l ON l.id = e.license_id WHERE e.action IN ('license.renewed','license.made_lifetime')
                AND l.type IN ('lifetime','term') AND l.created_at BETWEEN ? AND ? GROUP BY e.license_id", [$from, $to]) as $r) {
                $renCount[(int) $r['license_id']] = (int) $r['n'];
            }
        }
        $csv = [['License', 'Product', 'Customer', 'Business', 'Mobile', 'E-mail', 'Type', 'Period', 'Status', 'Sold', 'First activation', 'Ends', 'From trial', 'Renewals'],
            array_map(fn ($l) => [$l['public_id'], $l['product'], $l['cname'], $l['pharmacy_name'], $l['mobile'], $l['email'], $l['type'] === 'term' ? 'fixed period' : $l['type'],
                LicenseService::periodLabel($l), self::licenseState($l, $now), Util::dt($l['created_at']), Util::dt($l['activated_at']),
                $l['type'] === 'term' ? ((int) $l['expires_at'] ? Util::dt($l['expires_at']) : 'starts at activation') : 'never', $l['from_trial'],
                $renCount[(int) $l['id']] ?? 0], $rows)];

        return [
            'kpis' => [['Sold in period', $new['n'] ?? 0, 'slate', 'key'], ['Lifetime', $new['life'] ?? 0, 'leaf', 'check'], ['Fixed period', $new['term'] ?? 0, 'sky', 'calendar'],
                ['Renewals in period', $renewals, 'green', 'refresh'], ['From a trial', $new['from_trial'] ?? 0, 'teal', 'trend'],
                ['Running now', $cur['live'] ?? 0, 'green', 'bolt', ($cur['ended'] ?? 0) . ' ended · ' . (($cur['susp'] ?? 0) + ($cur['revoked'] ?? 0)) . ' stopped']],
            'cards' => [['By product', ['Product', 'New lifetime', 'New fixed period', 'Renewals', 'Running now', 'Ended now', 'Suspended / revoked'], $byProduct, 'No device licenses.'],
                ['Renewals in period', ['Time', 'License', 'Product', 'Customer', 'Added', 'Ends now', 'By'], $ren, 'No renewals in this period.']],
            'csv' => $csv,
            'note' => '“Running now”, “Ended now” and “Suspended / revoked” count every device license, not only the ones sold in the period',
        ];
    }

    private static function subscriptions(int $from, int $to, int $pid): array
    {
        $now = Util::now();
        $x = "LEFT JOIN (SELECT license_id, MAX(period_end) AS end_at, MAX(grace_until) AS grace_at FROM subscriptions WHERE status = 'active' GROUP BY license_id) x ON x.license_id = l.id";
        $stateSql = "CASE WHEN l.status = 'revoked' THEN 'revoked' WHEN l.status = 'suspended' THEN 'suspended' WHEN x.end_at IS NULL THEN 'no period'
            WHEN x.end_at > $now THEN 'active' WHEN x.grace_at > $now THEN 'grace' ELSE 'expired' END";
        [$wAll, $pAll] = self::where("l.type = 'subscription'", [], $pid);
        $count = "SUM(CASE WHEN s.st = 'active' THEN 1 ELSE 0 END) AS live, SUM(CASE WHEN s.st = 'grace' THEN 1 ELSE 0 END) AS grace,
            SUM(CASE WHEN s.st = 'expired' THEN 1 ELSE 0 END) AS ended, SUM(CASE WHEN s.st IN ('revoked','suspended') THEN 1 ELSE 0 END) AS stopped,
            SUM(CASE WHEN s.created_at BETWEEN $from AND $to THEN 1 ELSE 0 END) AS new_n,
            SUM(CASE WHEN s.converted_from_id IS NOT NULL AND s.created_at BETWEEN $from AND $to THEN 1 ELSE 0 END) AS from_trial";
        $base = "SELECT l.*, $stateSql AS st, x.end_at, x.grace_at FROM licenses l $x WHERE $wAll";
        $cur = array_map('intval', Db::one("SELECT $count FROM ($base) s", $pAll) ?? []);
        // renewals: paid periods added in the range to a subscription that already had an earlier period
        [$wRen, $pRen] = self::where("l.type = 'subscription' AND s.created_at BETWEEN ? AND ? AND s.source <> 'conversion'
            AND EXISTS (SELECT 1 FROM subscriptions s0 WHERE s0.license_id = s.license_id AND s0.id < s.id)", [$from, $to], $pid);
        $renewals = (int) Db::val("SELECT COUNT(*) FROM subscriptions s JOIN licenses l ON l.id = s.license_id WHERE $wRen", $pRen);
        [$wRef, $pRef] = self::where("e.action = 'subscription.refunded' AND e.at BETWEEN ? AND ?", [$from, $to], $pid);
        $refunds = (int) Db::val("SELECT COUNT(*) FROM events e JOIN licenses l ON l.id = e.license_id WHERE $wRef", $pRef);

        $renBy = [];
        foreach (Db::all("SELECT l.plan_id, COUNT(*) AS n FROM subscriptions s JOIN licenses l ON l.id = s.license_id WHERE $wRen GROUP BY l.plan_id", $pRen) as $r) {
            $renBy[(int) $r['plan_id']] = (int) $r['n'];
        }
        $byPlan = array_map(fn ($r) => [V::e($r['product'] . ' · ' . ($r['plan'] ?? 'no plan')), (int) $r['live'], (int) $r['grace'], (int) $r['ended'], (int) $r['stopped'], (int) $r['new_n'], $renBy[(int) $r['plan_id']] ?? 0],
            Db::all("SELECT s.plan_id, p.name AS product, pl.name AS plan, $count FROM ($base) s JOIN products p ON p.id = s.product_id LEFT JOIN plans pl ON pl.id = s.plan_id
                GROUP BY s.plan_id, p.name, pl.name ORDER BY p.name, pl.name", $pAll));
        $rows = Db::all("SELECT s.*, p.name AS product, pl.name AS plan, c.name AS cname, c.pharmacy_name, c.mobile, c.email FROM ($base) s JOIN products p ON p.id = s.product_id
            LEFT JOIN plans pl ON pl.id = s.plan_id JOIN customers c ON c.id = s.customer_id ORDER BY s.id DESC", $pAll);
        $soon = array_values(array_filter($rows, fn ($r) => in_array($r['st'], ['active', 'grace'], true) && (int) $r['end_at'] <= $now + 30 * 86400));
        usort($soon, fn ($a, $b) => (int) $a['end_at'] <=> (int) $b['end_at']);
        $csv = [['License', 'Product', 'Plan', 'Customer', 'Business', 'Mobile', 'E-mail', 'State', 'Paid until', 'Grace until', 'Created', 'From trial', 'Hosting'],
            array_map(fn ($r) => [$r['public_id'], $r['product'], $r['plan'], $r['cname'], $r['pharmacy_name'], $r['mobile'], $r['email'], $r['st'],
                Util::dt($r['end_at']), Util::dt($r['grace_at']), Util::dt($r['created_at']), $r['converted_from_id'] ? 'yes' : '', $r['hosting'] ?? ''], $rows)];

        return [
            'kpis' => [['Running', $cur['live'] ?? 0, 'green', 'check'], ['In grace period', $cur['grace'] ?? 0, 'amber', 'clock', 'paid time over, still working'],
                ['Ended (churned)', $cur['ended'] ?? 0, 'coral', 'alert'], ['New in period', $cur['new_n'] ?? 0, 'slate', 'plus', ($cur['from_trial'] ?? 0) . ' from a trial'],
                ['Renewals in period', $renewals, 'leaf', 'refresh'], ['Refunds in period', $refunds, 'sky', 'wallet']],
            'cards' => [['By plan', ['Product · plan', 'Running', 'Grace', 'Ended', 'Suspended / revoked', 'New in period', 'Renewals in period'], $byPlan, 'No subscriptions.'],
                ['Ending in the next 30 days or in grace', ['License', 'Product · plan', 'Customer', 'Paid until', 'Grace until', 'State'], array_map(fn ($r) => [
                    V::link('/admin/subscriptions/view', ['id' => $r['id']], $r['public_id']), V::e($r['product'] . ' · ' . ($r['plan'] ?? '')), V::e($r['cname']),
                    V::e(Util::dt($r['end_at'], false)), V::e(Util::dt($r['grace_at'], false)), V::badge($r['st'])], array_slice($soon, 0, 50)), 'Nothing ends in the next 30 days.']],
            'csv' => $csv,
            'note' => '“Running”, “In grace” and “Ended” are as of now, for every subscription',
        ];
    }

    private static function conversions(int $from, int $to, int $pid): array
    {
        [$w, $p] = self::where('n.converted_from_id IS NOT NULL AND n.created_at BETWEEN ? AND ?', [$from, $to], $pid, 'n');
        $list = Db::all("SELECT n.id, n.public_id AS paid, n.type AS paid_type, n.term_months, n.created_at AS converted_at, n.product_id, t.id AS tid, t.public_id AS trial,
            t.created_at AS trial_created, t.trial_minutes, c.name, c.pharmacy_name, c.purchase_ref, p.name AS product, p.kind, " . (Catalog::ready() ? 'p.hosting AS product_hosting' : 'NULL AS product_hosting') . "
            FROM licenses n JOIN licenses t ON t.id = n.converted_from_id JOIN customers c ON c.id = n.customer_id JOIN products p ON p.id = n.product_id WHERE $w ORDER BY n.id DESC", $p);
        $secs = array_map(fn ($r) => max(0, (int) $r['converted_at'] - (int) $r['trial_created']), $list);
        sort($secs);
        $avg = $secs ? (int) (array_sum($secs) / count($secs)) : 0;
        $median = $secs ? $secs[intdiv(count($secs), 2)] : 0;
        [$wT, $pT] = self::where("l.type = 'trial' AND l.created_at BETWEEN ? AND ?", [$from, $to], $pid);
        $issued = (int) Db::val("SELECT COUNT(*) FROM licenses l WHERE $wT", $pT);
        $kinds = ['lifetime' => 0, 'term' => 0, 'subscription' => 0];
        $prod = [];
        foreach ($list as $i => $r) {
            $kinds[$r['paid_type']] = ($kinds[$r['paid_type']] ?? 0) + 1;
            $prod[$r['product']] ??= ['n' => 0, 'secs' => 0];
            $prod[$r['product']]['n']++;
            $prod[$r['product']]['secs'] += max(0, (int) $r['converted_at'] - (int) $r['trial_created']);
        }
        $issuedBy = [];
        foreach (Db::all("SELECT p.name, COUNT(*) AS n FROM licenses l JOIN products p ON p.id = l.product_id WHERE $wT GROUP BY p.name", $pT) as $r) {
            $issuedBy[$r['name']] = (int) $r['n'];
        }
        $byProduct = [];
        foreach ($prod as $name => $d) {
            $byProduct[] = [V::e($name), $issuedBy[$name] ?? 0, $d['n'], V::e(self::duration(intdiv($d['secs'], max(1, $d['n']))))];
        }
        $paidLabel = fn ($r) => $r['paid_type'] === 'term' ? LicenseService::monthsLabel((int) $r['term_months']) : $r['paid_type'];
        $rows = array_map(function ($r) use ($paidLabel) {
            [$path, $q] = Admin::licenseUrl(['id' => $r['id']], ['kind' => $r['kind'], 'hosting' => $r['product_hosting']]);

            return [V::e(Util::dt($r['converted_at'])), V::link('/admin/licenses/view', ['id' => $r['tid']], $r['trial']), V::link($path, $q, $r['paid']), V::e($paidLabel($r)),
                V::e($r['product']), V::e($r['name']), V::e($r['pharmacy_name']), V::e(Admin::duration((int) $r['trial_minutes'])),
                V::e(self::duration((int) $r['converted_at'] - (int) $r['trial_created'])), V::e($r['purchase_ref'])];
        }, array_slice($list, 0, 200));
        $csv = [['Converted', 'Trial', 'Paid license', 'Paid as', 'Product', 'Customer', 'Business', 'Trial length', 'Time to convert (hours)', 'Purchase ref'],
            array_map(fn ($r) => [Util::dt($r['converted_at']), $r['trial'], $r['paid'], $paidLabel($r), $r['product'], $r['name'], $r['pharmacy_name'], Admin::duration((int) $r['trial_minutes']),
                round(max(0, (int) $r['converted_at'] - (int) $r['trial_created']) / 3600, 1), $r['purchase_ref']], $list)];

        return [
            'kpis' => [['Conversions', count($list), 'green', 'trend'], ['Trials issued in period', $issued, 'slate', 'clock'],
                ['Average time to convert', self::duration($avg), 'sky', 'calendar'], ['Median time to convert', self::duration($median), 'teal', 'calendar'],
                ['To lifetime', $kinds['lifetime'], 'leaf', 'check'], ['To fixed period / subscription', $kinds['term'] + $kinds['subscription'], 'amber', 'refresh']],
            'cards' => [['By product', ['Product', 'Trials issued in period', 'Converted in period', 'Average time to convert'], $byProduct, 'No conversions in this period.'],
                ['Conversions', ['Converted', 'Trial', 'Paid license', 'Paid as', 'Product', 'Customer', 'Business', 'Trial length', 'Time to convert', 'Purchase ref'], $rows, 'No conversions in this period.']],
            'csv' => $csv,
        ];
    }

    // ================================================================== helpers

    /** [from, to, label, key] from ?range= or ?from=&to= (dates in the display time zone). */
    private static function range(): array
    {
        $now = Util::now();
        $tz = new \DateTimeZone((string) Config::get('display_timezone', 'Asia/Dhaka'));
        $date = fn (string $k, bool $end) => preg_match('/^\d{4}-\d{2}-\d{2}$/', Http::get($k))
            ? (new \DateTimeImmutable(Http::get($k) . ($end ? ' 23:59:59' : ' 00:00:00'), $tz))->getTimestamp() : null;
        $f = $date('from', false);
        $t = $date('to', true);
        if (($f !== null || $t !== null) && !isset(self::RANGES[Http::get('range')])) {
            $f ??= 0;
            $t ??= $now;
            if ($f > $t) {
                [$f, $t] = [$t, $f];
            }

            return [$f, $t, ($f ? Util::dt($f, false) : 'Start') . ' – ' . Util::dt($t, false), 'custom'];
        }
        $key = isset(self::RANGES[Http::get('range')]) ? Http::get('range') : '30d';
        [$label, $days] = self::RANGES[$key];
        $from = $days === 0 ? 0 : (new \DateTimeImmutable('now', $tz))->setTime(0, 0)->modify('-' . ($days - 1) . ' days')->getTimestamp();

        return [$from, $now, $label, $key];
    }

    /** WHERE clause and params, with the optional product filter on the given licenses alias. */
    private static function where(string $sql, array $params, int $pid, string $alias = 'l'): array
    {
        if ($pid > 0) {
            $sql .= " AND $alias.product_id = ?";
            $params[] = $pid;
        }

        return [$sql, $params];
    }

    private static function pct(int $part, int $whole): string
    {
        return $whole > 0 ? round(100 * $part / $whole, 1) . '%' : '–';
    }

    private static function duration(int $secs): string
    {
        if ($secs <= 0) {
            return '–';
        }
        $d = intdiv($secs, 86400);
        $h = intdiv($secs % 86400, 3600);

        return $d > 0 ? $d . 'd ' . $h . 'h' : $h . 'h ' . intdiv($secs % 3600, 60) . 'm';
    }

    private static function trialState(array $l, int $now): string
    {
        return $l['status'] === 'active' && (int) $l['trial_expires_at'] > 0 && (int) $l['trial_expires_at'] <= $now ? 'expired' : (string) $l['status'];
    }

    private static function licenseState(array $l, int $now): string
    {
        return $l['type'] === 'term' && $l['status'] === 'active' && (int) $l['expires_at'] > 0 && (int) $l['expires_at'] <= $now ? 'expired' : (string) $l['status'];
    }

    private static function csv(string $tab, array $head, array $rows, array $u): void
    {
        $cell = static fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;     // no spreadsheet formula injection
        Util::security('info', 'admin.export', ['what' => 'report:' . $tab, 'rows' => count($rows)], (int) $u['id']);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="geckox-report-' . $tab . '-' . gmdate('Ymd') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $head);
        foreach ($rows as $r) {
            fputcsv($out, array_map($cell, $r));
        }
        fclose($out);
    }
}
