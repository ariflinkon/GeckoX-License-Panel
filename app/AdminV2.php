<?php
/**
 * Admin screens for server-based products (Cloud Server and Self-Hosted):
 * plans, subscription licenses (with their period timeline, installations and
 * manual actions) and database updates. Products come from Catalog.
 * Called from Admin::handle for paths the existing screens don't own; uses
 * the same auth, CSRF, permissions, flash and error handling.
 */
declare(strict_types=1);

namespace GeckoX;

use GeckoX\View as V;

final class AdminV2
{
    /** Returns true when the path belongs to these screens. */
    public static function handle(string $method, string $path): bool
    {
        $route = match ($method . ' ' . $path) {
            'GET /admin/plans' => fn () => self::plans(),
            'GET /admin/plans/edit' => fn () => self::planForm(),
            'POST /admin/plans/save' => fn () => self::planSave(),
            'POST /admin/plans/delete' => fn () => self::planDelete(),
            'GET /admin/subscriptions' => fn () => self::subscriptions(),
            'GET /admin/subscriptions/new' => fn () => self::newForm(),
            'POST /admin/subscriptions/create' => fn () => self::create(),
            'GET /admin/subscriptions/view' => fn () => self::view(),
            'POST /admin/subscriptions/action' => fn () => self::action(),
            'GET /admin/database' => fn () => self::database(),
            'POST /admin/database/run' => fn () => self::databaseRun(),
            default => null,
        };
        if ($route === null) {
            return false;
        }
        $route();

        return true;
    }

    // ================================================================== plans

    /**
     * Numeric limits shown as form fields, per product code. Blank = unlimited.
     * Products not listed here (and any key not listed for a product) are edited
     * in the "Other entitlements (JSON)" box, so nothing is ever dropped on save.
     */
    private const LIMIT_FIELDS = [
        'geckox-jobwork' => ['max_active_work_orders' => 'Active work orders', 'max_users' => 'Users', 'max_buyers' => 'Buyers'],
        'geckox-grocery' => ['max_branches' => 'Branches', 'max_users' => 'Users', 'max_products' => 'Products', 'max_tenants' => 'Businesses (1 = single business)'],
        'geckox-sitelog' => ['max_users' => 'Users', 'max_projects' => 'Active projects', 'ai_logs_month' => 'AI logs per month', 'voice_minutes_month' => 'Voice minutes per month',
            'max_photos_per_log' => 'Photos per log', 'storage_gb' => 'Storage (GB)', 'max_mobile_devices' => 'Phones (Android and iOS)', 'max_desktop_devices' => 'Computers (Windows and macOS)',
            'trial_ai_logs' => 'AI logs in the whole trial', 'trial_voice_minutes' => 'Voice minutes in the whole trial'],
        'geckox-estimate' => ['max_projects' => 'Saved estimates'],
        'geckox-rent' => ['max_units' => 'Units', 'max_staff' => 'Caretakers and managers', 'storage_gb' => 'Storage (GB)',
            'channel_messages_month' => 'Messages through GeckoX per month', 'assist_reads_month' => 'Assistant readings per month'],
        'geckox-jewel' => ['max_items' => 'Tagged pieces in stock', 'max_staff' => 'Staff', 'max_branches' => 'Branches', 'storage_gb' => 'Storage (GB)',
            'channel_messages_month' => 'Messages through GeckoX per month', 'assist_reads_month' => 'Assistant readings per month'],
        'geckox-travel' => ['max_users' => 'Users', 'max_batches' => 'Batches that are not closed yet', 'storage_gb' => 'Storage (GB)', 'messages_month' => 'Messages per month'],
        'geckox-pharmacy' => ['max_branches' => 'Branches', 'max_counters' => 'Counters', 'max_staff' => 'Staff'],
        'geckox-salon' => ['max_staff' => 'Staff', 'max_branches' => 'Branches', 'storage_gb' => 'Storage (GB)'],
        'geckox-diag' => ['bills_month' => 'Bills per month (going over never stops a counter)', 'max_branches' => 'Branches'],
        'geckox-karkhana' => ['max_workers' => 'Active workers per month'],
        'geckox-farm' => ['max_birds' => 'Birds', 'max_cattle' => 'Cattle, goats and sheep', 'max_batches' => 'Running batches', 'max_contract_farms' => 'Contract farms (dealer and company)'],
        'geckox-gari' => ['max_vehicles' => 'Vehicles', 'max_users' => 'Users', 'max_branches' => 'Garages and branches', 'storage_gb' => 'Storage (GB)'],
        'geckox-dorji' => ['max_users' => 'Staff who sign in', 'max_branches' => 'Branches', 'storage_gb' => 'Storage (GB)', 'orders_month' => 'New orders per month'],
        'geckox-gadget' => ['max_branches' => 'Branches', 'max_users' => 'People', 'max_devices' => 'Phones and computers', 'storage_gb' => 'Storage (GB)'],
        'geckox-resto' => ['max_branches' => 'Branches', 'max_users' => 'People', 'max_devices' => 'Phones and computers', 'storage_gb' => 'Storage (GB)'],
        'geckox-academy' => ['max_students' => 'Students', 'max_branches' => 'Branches', 'max_users' => 'Teachers and staff', 'max_devices' => 'Phones and computers', 'storage_gb' => 'Storage (GB)'],
        'geckox-garage' => ['max_branches' => 'Branches', 'max_users' => 'People', 'max_devices' => 'Phones and computers', 'storage_gb' => 'Storage (GB)'],
        'geckox-cosmetics' => ['max_products' => 'Products and shades', 'max_branches' => 'Branches', 'max_users' => 'People', 'max_devices' => 'Phones and computers', 'storage_gb' => 'Storage (GB)'],
        'geckox-agri' => ['max_products' => 'Products', 'max_branches' => 'Branches', 'max_users' => 'People', 'max_devices' => 'Phones and computers', 'storage_gb' => 'Storage (GB)'],
        'geckox-mill' => ['max_branches' => 'Branches', 'max_users' => 'People', 'max_devices' => 'Phones and computers', 'storage_gb' => 'Storage (GB)'],
    ];

    /** Yes/no entitlements shown as selects, per product code. */
    private const FLAG_FIELDS = [
        'geckox-jobwork' => ['custom_print_templates' => 'Custom print templates'],
        'geckox-grocery' => ['offline_pos' => 'Offline POS'],
        'geckox-sitelog' => ['hide_geckox_mark' => 'Hide the GeckoX mark on reports', 'summary_reports' => 'Weekly and monthly summary reports'],
        'geckox-estimate' => ['own_brand' => 'Own logo and no GeckoX mark on quotations', 'client_links' => 'Quotation links for clients'],
        'geckox-rent' => ['own_brand' => 'Own logo and no GeckoX mark', 'tax_file' => 'Tax file', 'co_owners' => 'Co-owners', 'building_fund' => 'Building fund', 'service_business' => 'Service business (many owners, commission)'],
        'geckox-jewel' => ['own_brand' => 'Own logo and no GeckoX mark', 'karigar' => 'Karigars, hallmarking and job cards', 'customer_page' => "Customer's private page and rate alert", 'wholesale' => 'Wholesale (two balances, approval, rate fixing)',
            'pawn_ledger' => 'Pledge ledger (legal lock, keep off)', 'saving_scheme' => 'Gold saving scheme (legal lock, keep off)'],
        'geckox-pharmacy' => ['wholesale' => 'Wholesale', 'delivery' => 'Home delivery', 'central_buying' => 'Central buying and comparing branches'],
        'geckox-salon' => ['bridal' => 'Bridal packages and home service'],
        'geckox-diag' => ['chamber' => "Doctors' chamber", 'lab' => 'Laboratory and imaging', 'clinic' => 'Clinic with beds', 'machines' => 'Connection to laboratory machines', 'auto_messages' => 'Messages that go by themselves', 'reading_ai' => 'Reading of papers by a service (off until one is connected)'],
        'geckox-farm' => ['dealer_panel' => 'Panel for dealers and companies'],
        'geckox-gari' => ['driver_app' => 'App for drivers', 'gps' => 'GPS and map'],
        'geckox-dorji' => ['showroom' => 'Online showroom', 'bulk' => 'Uniforms and bulk orders', 'stock' => 'Cloth and stock'],
    ];

    /** @return array{0: array<string, string>, 1: array<string, string>} limit fields and flag fields for a product */
    private static function entitlementFields(string $productCode): array
    {
        return [self::LIMIT_FIELDS[$productCode] ?? [], self::FLAG_FIELDS[$productCode] ?? []];
    }

    /** Entitlement keys not covered by a product's form fields (and not modules / max_installations). */
    private static function otherEntitlements(array $ent, string $productCode): array
    {
        [$limits, $flags] = self::entitlementFields($productCode);

        return array_diff_key($ent, $limits, $flags, ['modules' => true, 'max_installations' => true]);
    }

    private static function limitsSummary(array $ent): string
    {
        $parts = [];
        foreach ($ent as $k => $v) {
            if (str_starts_with((string) $k, 'max_') && $k !== 'max_installations') {
                $parts[] = str_replace('_', ' ', substr((string) $k, 4)) . ' ' . self::limit($v);
            }
        }

        return $parts ? implode(' · ', $parts) : '—';
    }

    /** How many licenses / paid periods use a plan (a plan in use cannot be deleted). */
    private static function planUsage(int $planId): int
    {
        return (int) Db::val('SELECT COUNT(*) FROM licenses WHERE plan_id = ?', [$planId]) + (int) Db::val('SELECT COUNT(*) FROM subscriptions WHERE plan_id = ?', [$planId]);
    }

    private static function days(int $n): string
    {
        return $n === 0 ? 'none' : $n . ' day' . ($n === 1 ? '' : 's');
    }

    /** Short explainer shown on the Plans screens. */
    private static function plansExplainer(): string
    {
        $items = [
            ['box', 'Which products', 'Plans are only for server-based products (Cloud Server and Self-Hosted). Device-based products (Excel, Desktop, Android) have no plans: they are sold as lifetime or fixed-period licenses.'],
            ['refresh', 'License type', 'A plan is always sold as a <b>Subscription</b>. Each recorded payment adds one billing period (for example 12 months). A trial unlocks the plan for its trial days.'],
            ['layers', 'Limits and modules', 'Counted inside the customer\'s app (branches, users, work orders…). Blank = unlimited. Changes reach installations at their next sync, within a day.'],
            ['clock', 'Trial · grace · offline', '<b>Trial</b>: days a trial key runs. <b>Grace</b>: days it keeps working after a period ends unpaid. <b>Offline</b>: days it works without reaching the license server.'],
        ];
        $out = '<div class="mb-6 grid gap-3 md:grid-cols-2 xl:grid-cols-4">';
        foreach ($items as [$icon, $title, $text]) {
            $out .= '<div class="rounded-xl border border-gx-line bg-white p-4"><div class="mb-1.5 flex items-center gap-2 text-sm font-semibold text-gx-ink">' . V::icon($icon, 'h-4 w-4 text-gx-green') . V::e($title) . '</div>' .
                '<p class="text-xs leading-relaxed text-gx-muted">' . $text . '</p></div>';
        }

        return $out . '</div>';
    }

    private static function plans(): void
    {
        $u = Auth::require('view');
        $canEdit = Auth::can($u, 'products.edit');
        $cat = in_array(Http::get('cat'), [Catalog::CLOUD, Catalog::SELF_HOSTED], true) ? Http::get('cat') : '';
        $only = Http::int('product_id');
        $products = array_values(array_filter(Catalog::products($cat ?: null), fn ($p) => Catalog::isServer($p) && (!$only || (int) $p['id'] === $only)));
        $tabs = V::tabs('/admin/plans', 'cat', ['' => 'All server products', Catalog::CLOUD => 'Cloud Server', Catalog::SELF_HOSTED => 'Self-Hosted'], $cat);
        $cards = '';
        $modals = '';
        foreach ($products as $prod) {
            $rows = [];
            foreach (Subscriptions::plans((int) $prod['id'], false) as $p) {
                $ent = json_decode((string) $p['entitlements'], true) ?: [];
                $used = self::planUsage((int) $p['id']);
                $actions = '';
                if ($canEdit) {
                    $actions .= V::btnLink('/admin/plans/edit', ['id' => $p['id']], 'Edit', 'secondary gx-btn-sm');
                    if ($used > 0) {
                        $actions .= '<span class="gx-btn gx-btn-sm gx-btn-danger-outline is-disabled" title="Used by ' . $used . ' license(s) or payment(s). Set it to Retired instead.">' . V::icon('trash', 'h-3.5 w-3.5') . 'Delete</span>';
                    } else {
                        [$link, $modal] = V::confirmModal('plan-' . $p['id'], 'Delete', 'Delete plan ' . $p['name'] . '?',
                            'This permanently removes the plan <b>' . V::e($p['name']) . '</b> of ' . V::e($prod['name']) . '. No license or payment uses it. This cannot be undone.',
                            V::form('/admin/plans/delete', '<input type="hidden" name="id" value="' . (int) $p['id'] . '">' .
                                '<div class="flex justify-end gap-2">' . V::modalCancel() . V::button('Delete plan', 'danger') . '</div>', ''));
                        $actions .= $link;
                        $modals .= $modal;
                    }
                }
                $mods = implode(' ', array_map(fn ($m) => '<span class="gx-tag">' . V::e($m) . '</span>', $ent['modules'] ?? []));
                $rows[] = ['<div class="font-semibold">' . V::e($p['name']) . '</div><div class="text-xs text-gx-muted">' . V::e($p['code']) . '</div>',
                    '<div class="text-xs">' . V::e(self::limitsSummary($ent)) . '</div><div class="mt-1.5 flex flex-wrap gap-1">' . $mods . '</div>',
                    V::e((string) $p['max_installations']), '<span class="whitespace-nowrap">Every ' . (int) $p['billing_months'] . ' mo</span>',
                    '<div class="text-xs leading-5">Trial ' . V::e(self::days((int) $p['trial_days'])) . '<br>Grace ' . V::e(self::days((int) $p['grace_days'])) . '<br>Offline ' . V::e(self::days((int) $p['offline_days'])) . '</div>',
                    V::e((string) (int) Db::val('SELECT COUNT(*) FROM licenses WHERE plan_id = ?', [(int) $p['id']])), V::badge($p['status']),
                    '<div class="flex justify-end gap-1.5">' . $actions . '</div>'];
            }
            $head = '<div class="flex flex-wrap items-center gap-2">' . V::productCategories($prod) . '<span class="gx-chip">License type: Subscription</span>' . ($prod['status'] !== 'active' ? V::badge('retired') : '') . '</div>';
            $add = $canEdit ? V::btnLink('/admin/plans/edit', ['product_id' => $prod['id']], 'Add plan', 'secondary gx-btn-sm', 'plus') : '';
            $cards .= V::card($head . '<div class="mt-4">' . V::table(['Plan', 'What is included', 'Installations', 'Billing', 'Trial / grace / offline', 'Licenses', 'Status', ''], $rows, 'No plans yet. Add one so this product can be sold.') . '</div>', $prod['name'], $add);
        }
        if (!$products) {
            $cards = V::card('<p class="text-sm text-gx-muted">No server-based products' . ($cat ? ' in ' . V::e(Catalog::label($cat)) : '') . ' yet. ' .
                ($canEdit ? V::link('/admin/products/edit', $cat ? ['cat' => $cat] : [], 'Register one') . '.' : '') . '</p>');
        }
        $filterNote = $only ? '<p class="mb-4 text-sm">' . V::link('/admin/plans', [], '← Show plans of every product') . '</p>' : '';
        echo V::page('Plans', self::plansExplainer() . $tabs . $filterNote . $cards . $modals, $u, 'What each server-based product\'s subscription includes. No prices are kept here.');
    }

    private static function planForm(): void
    {
        $u = Auth::require('products.edit');
        $p = Http::int('id') ? Db::one('SELECT * FROM plans WHERE id = ?', [Http::int('id')]) : null;
        $ent = $p ? (json_decode((string) $p['entitlements'], true) ?: []) : [];
        $server = array_values(array_filter(Catalog::products(), [Catalog::class, 'isServer']));
        $byId = array_column($server, null, 'id');
        if (!$server) {
            Http::flash('Plans are for server-based products. Register a Cloud Server or Self-Hosted product first.', 'error');
            Http::redirect('/admin/products/edit');
        }
        // A new plan's product comes from ?product_id= so its own fields can be shown.
        $productId = $p ? (int) $p['product_id'] : (isset($byId[Http::int('product_id')]) ? Http::int('product_id') : (int) $server[0]['id']);
        $product = $byId[$productId] ?? Catalog::find($productId) ?? [];
        $productCode = (string) ($product['code'] ?? '');
        [$limitFields, $flagFields] = self::entitlementFields($productCode);
        $num = fn (string $k) => array_key_exists($k, $ent) && $ent[$k] === null ? '' : (string) ($ent[$k] ?? '');

        $fields = '';
        foreach ($limitFields as $key => $label) {
            $fields .= V::input($key, $label, $num($key), 'number', ['min' => 0], 'Blank = unlimited.');
        }
        foreach ($flagFields as $key => $label) {
            $fields .= V::select($key, $label, ['0' => 'No', '1' => 'Yes'], !empty($ent[$key]) ? '1' : '0');
        }
        $other = self::otherEntitlements($ent, $productCode);

        $productPicker = '';
        if (!$p) {
            $opts = [];
            foreach ($server as $sp) {
                $opts[Catalog::productCategoryLabel($sp)][] = (int) $sp['id'] === $productId ? '<b class="text-gx-green">' . V::e($sp['name']) . '</b>' : V::link('/admin/plans/edit', ['product_id' => $sp['id']], $sp['name']);
            }
            $productPicker = '<div class="gx-note mb-5"><span class="font-medium text-gx-ink">Product:</span> ';
            foreach ($opts as $group => $links) {
                $productPicker .= '<span class="mr-4"><span class="text-xs uppercase tracking-wide">' . V::e($group) . '</span> ' . implode(' · ', $links) . '</span>';
            }
            $productPicker .= '</div>';
        }
        $banner = '<div class="mb-5 flex flex-wrap items-center gap-2 rounded-lg border border-gx-line bg-gx-canvas px-4 py-3 text-sm"><b>' . V::e($product['name'] ?? '') . '</b>' .
            V::productCategories($product) . '<span class="gx-chip">License type: Subscription</span><span class="text-xs text-gx-muted">Every payment adds one billing period.</span></div>';

        $section = fn (string $t) => '<h3 class="pt-2 text-sm font-semibold text-gx-green">' . V::e($t) . '</h3>';
        $body = $productPicker . $banner . V::form('/admin/plans/save',
            '<input type="hidden" name="id" value="' . (int) ($p['id'] ?? 0) . '">' .
            '<input type="hidden" name="product_id" value="' . $productId . '">' .
            $section('Plan') . '<div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">' .
            V::input('name', 'Name', (string) ($p['name'] ?? ''), 'text', ['required' => true], 'Shown to admins and in the customer\'s app.') .
            V::input('code', 'Code', (string) ($p['code'] ?? ''), 'text', ['required' => true, 'pattern' => '[a-z0-9_-]{2,32}'], 'Lowercase, e.g. business. Sent to the app.') .
            V::select('status', 'Status', ['active' => 'Active (offered)', 'retired' => 'Retired (existing licenses keep it)'], (string) ($p['status'] ?? 'active')) .
            V::input('sort', 'Display order', (string) ($p['sort'] ?? 0), 'number', [], 'Lower comes first.') . '</div>' .
            $section('Billing and installations') . '<div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">' .
            V::input('billing_months', 'Billing period (months)', (string) ($p['billing_months'] ?? 12), 'number', ['min' => 1, 'max' => 60], 'Length added by each payment.') .
            V::input('max_installations', 'Installations', (string) ($p['max_installations'] ?? 1), 'number', ['min' => 1, 'max' => 10], 'Servers / domains one license can run on.') . '</div>' .
            $section('Trial, grace and offline') . '<div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">' .
            V::input('trial_days', 'Trial length (days)', (string) ($p['trial_days'] ?? 14), 'number', ['min' => 0, 'max' => 60], 'A trial key for this plan runs this long. 0 = no trial.') .
            V::input('grace_days', 'Grace after a period ends (days)', (string) ($p['grace_days'] ?? 7), 'number', ['min' => 0, 'max' => 60], 'Keeps working while a renewal is on its way.') .
            V::input('offline_days', 'Offline tolerance (days)', (string) ($p['offline_days'] ?? 14), 'number', ['min' => 1, 'max' => 90], 'Days it works without reaching the license server.') . '</div>' .
            $section('What is included') . '<div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">' . $fields . '</div>' .
            V::input('modules', 'Modules', implode(', ', $ent['modules'] ?? ['core']), 'text', [], 'Comma separated, e.g. pos, inventory, reports.') .
            V::textarea('other_entitlements', 'Other entitlements (advanced)', $other ? (string) json_encode($other, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : '', false,
                'JSON object for keys this form has no field for, e.g. {"max_branches": 3}. Nothing here is dropped on save.') .
            V::textarea('reason', $p ? 'Reason for this change (recorded)' : 'Note (optional)', '', (bool) $p) .
            '<div class="flex gap-2">' . V::button('Save plan') . V::btnLink('/admin/plans', ['product_id' => $productId], 'Cancel', 'secondary') . '</div>');
        echo V::page($p ? 'Edit plan: ' . $p['name'] : 'Add plan', V::card($body), $u);
    }

    private static function planSave(): void
    {
        $u = Auth::require('products.edit');
        $id = Http::int('id');
        $old = $id ? (Db::one('SELECT * FROM plans WHERE id = ?', [$id]) ?? throw new ApiError('NOT_FOUND', 'Plan not found', 404)) : null;
        $product = Catalog::find($old ? (int) $old['product_id'] : Http::int('product_id'));
        if (!$product || !Catalog::isServer($product)) {
            throw new ApiError('VALIDATION', 'Plans are only for server-based products (Cloud Server or Self-Hosted).');
        }
        $code = strtolower(Http::post('code'));
        if (!preg_match('/^[a-z0-9_-]{2,32}$/', $code) || Http::post('name') === '') {
            throw new ApiError('VALIDATION', 'Enter a name and a lowercase code (letters, digits, - or _).');
        }
        if ($old && mb_strlen(Http::post('reason')) < 3) {
            throw new ApiError('VALIDATION', 'Enter a reason (it is recorded).');
        }
        $lim = fn (string $k) => Http::post($k) === '' ? null : max(0, (int) Http::post($k));
        $modules = array_values(array_filter(array_map(fn ($m) => strtolower(trim($m)), explode(',', Http::post('modules'))), fn ($m) => preg_match('/^[a-z0-9_]{1,32}$/', $m)));
        $row = [
            'code' => $code, 'name' => mb_substr(Http::post('name'), 0, 120),
            'billing_months' => max(1, min(60, Http::int('billing_months'))), 'max_installations' => max(1, min(10, Http::int('max_installations'))),
            'trial_days' => max(0, min(60, Http::int('trial_days'))), 'grace_days' => max(0, min(60, Http::int('grace_days'))),
            'offline_days' => max(1, min(90, Http::int('offline_days'))), 'sort' => Http::int('sort'),
            'status' => Http::post('status') === 'retired' ? 'retired' : 'active',
            'entitlements' => json_encode(self::entitlementsFromForm($old, $lim, $modules)),
            'updated_at' => Util::now(),
        ];
        try {
            if ($old) {
                Db::update('plans', $row, 'id = ?', [$id]);
            } else {
                $row += ['product_id' => (int) $product['id'], 'created_at' => Util::now()];
                $id = Db::insert('plans', $row);
            }
        } catch (\PDOException) {
            throw new ApiError('VALIDATION', 'Another plan of this product already uses that code.');
        }
        Util::event('admin', (string) $u['id'], null, null, $old ? 'plan.updated' : 'plan.created', [
            'plan' => $code, 'previous' => $old ? array_intersect_key($old, $row) : null, 'new' => $row, 'reason' => Http::post('reason'),
        ]);
        Http::flash('Plan saved. Installations pick up the change at their next sync.');
        Http::redirect('/admin/plans', ['product_id' => (int) $product['id']]);
    }

    /** Remove a plan added by mistake. Only while no license or payment uses it. */
    private static function planDelete(): void
    {
        $u = Auth::require('products.edit');
        $p = Db::one('SELECT * FROM plans WHERE id = ?', [Http::int('id')]) ?? throw new ApiError('NOT_FOUND', 'Plan not found', 404);
        $used = self::planUsage((int) $p['id']);
        if ($used > 0) {
            throw new ApiError('VALIDATION', 'The plan ' . $p['name'] . ' is used by ' . $used . ' license(s) or payment(s) and cannot be deleted. Set it to Retired instead.');
        }
        Db::q('DELETE FROM plans WHERE id = ?', [(int) $p['id']]);
        Util::event('admin', (string) $u['id'], null, null, 'plan.deleted', ['plan' => $p['code'], 'name' => $p['name'], 'product_id' => (int) $p['product_id']]);
        Util::security('warning', 'admin.plan_deleted', ['plan' => $p['code'], 'product_id' => (int) $p['product_id']], (int) $u['id']);
        Http::flash('Plan "' . $p['name'] . '" deleted.');
        Http::redirect('/admin/plans', ['product_id' => (int) $p['product_id']]);
    }

    /**
     * Entitlements from the plan form: the product's limit and flag fields,
     * modules, and the "other" JSON for every remaining key. Keys outside the
     * form survive unless the admin removes them from the JSON box.
     */
    private static function entitlementsFromForm(?array $old, callable $lim, array $modules): array
    {
        $productId = $old ? (int) $old['product_id'] : Http::int('product_id');
        $productCode = (string) Db::val('SELECT code FROM products WHERE id = ?', [$productId]);
        [$limitFields, $flagFields] = self::entitlementFields($productCode);

        $otherRaw = trim(Http::post('other_entitlements'));
        $other = $otherRaw === '' ? [] : json_decode($otherRaw, true);
        if (!is_array($other) || ($other !== [] && array_is_list($other))) {
            throw new ApiError('VALIDATION', 'Other entitlements must be a JSON object, e.g. {"max_branches": 3}.');
        }
        foreach ($other as $k => $v) {
            $okValue = $v === null || is_int($v) || is_bool($v) || (is_array($v) && array_is_list($v) && count(array_filter($v, 'is_string')) === count($v));
            if (!preg_match('/^[a-z0-9_]{1,40}$/', (string) $k) || !$okValue || in_array($k, ['modules', 'max_installations'], true)) {
                throw new ApiError('VALIDATION', 'Entitlement "' . $k . '" is not allowed: use lowercase keys with a whole number, true/false, null or a list of texts.');
            }
        }

        // Same key order as the seeded plans: limits, modules, flags, then the rest.
        $ent = [];
        foreach (array_keys($limitFields) as $key) {
            $ent[$key] = $lim($key);
        }
        $ent['modules'] = $modules ?: ['core'];
        foreach (array_keys($flagFields) as $key) {
            $ent[$key] = Http::post($key) === '1';
        }

        return $ent + $other;
    }

    // ================================================================== subscriptions

    private static function subscriptions(): void
    {
        $u = Auth::require('view');
        $q = Http::get('q');
        $cat = in_array(Http::get('cat'), [Catalog::CLOUD, Catalog::SELF_HOSTED], true) ? Http::get('cat') : '';
        $productId = Http::get('product_id');
        $where = "p.kind = 'installation'";
        $params = [];
        if ($cat !== '') {
            [$cw] = Catalog::licenseWhere($cat);
            $where .= " AND $cw";
        }
        if (ctype_digit($productId)) {
            $where .= ' AND l.product_id = ?';
            $params[] = (int) $productId;
        }
        if ($q !== '') {
            $where .= ' AND (l.public_id LIKE ? OR l.key_hint LIKE ? OR c.name LIKE ? OR c.pharmacy_name LIKE ? OR c.mobile LIKE ? OR EXISTS (SELECT 1 FROM devices d WHERE d.license_id = l.id AND d.domain LIKE ?))';
            array_push($params, ...array_fill(0, 6, '%' . $q . '%'));
        }
        if (Http::get('flagged') === '1') {
            $where .= ' AND l.flagged_at > 0';
        }
        $list = Db::all("SELECT l.*, c.name AS cname, c.pharmacy_name AS business, pl.name AS plan_name, p.name AS product, p.kind, " . (Catalog::ready() ? 'p.hosting AS product_hosting' : 'NULL AS product_hosting') . ",
                (SELECT MAX(s.period_end) FROM subscriptions s WHERE s.license_id = l.id AND s.status = 'active') AS period_end,
                (SELECT MAX(s.grace_until) FROM subscriptions s WHERE s.license_id = l.id AND s.status = 'active') AS grace_until
            FROM licenses l JOIN customers c ON c.id = l.customer_id JOIN products p ON p.id = l.product_id
            LEFT JOIN plans pl ON pl.id = l.plan_id
            WHERE $where ORDER BY l.id DESC LIMIT 200", $params);
        $rows = array_map(fn ($l) => [
            V::link('/admin/subscriptions/view', ['id' => $l['id']], $l['public_id']),
            V::link('/admin/customers/view', ['id' => $l['customer_id']], $l['cname']) . '<div class="text-xs text-gx-muted">' . V::e($l['business']) . '</div>',
            V::e($l['product']) . '<div class="mt-1">' . V::category(Catalog::licenseCategory($l, ['kind' => $l['kind'], 'hosting' => $l['product_hosting']])) . '</div>',
            V::badge($l['type']), V::e($l['plan_name'] ?? '—'), V::badge(self::state($l, $l)) . ((int) $l['flagged_at'] > 0 ? ' ' . V::badge('flagged') : ''),
            V::e($l['type'] === 'trial' ? ((int) $l['trial_expires_at'] ? Util::dt((int) $l['trial_expires_at'], false) : 'starts at activation') : Util::dt((int) ($l['period_end'] ?? 0), false)),
            V::e(LicenseService::activeCount((int) $l['id']) . ' / ' . $l['max_devices']),
        ], $list);
        $products = ['' => 'All products'];
        foreach (Catalog::products($cat ?: null) as $pr) {
            if (Catalog::isServer($pr)) {
                $products[$pr['id']] = $pr['name'];
            }
        }
        $filters = '<form method="get" class="mb-4 flex flex-wrap items-end gap-3">' . ($cat ? '<input type="hidden" name="cat" value="' . V::e($cat) . '">' : '') .
            V::input('q', 'Search license, customer, domain', $q) . V::select('product_id', 'Product', $products, $productId) .
            '<label class="flex items-center gap-2 pb-2 text-sm"><input class="gx-check" type="checkbox" name="flagged" value="1"' . (Http::get('flagged') === '1' ? ' checked' : '') . '> Flagged only</label>' .
            V::button('Filter', 'secondary') . '</form>';
        $add = Auth::can($u, 'licenses.create') ? V::btnLink('/admin/customers/assign', $cat ? ['cat' => $cat] : [], 'New subscription', 'primary', 'plus') : '';
        $tabs = V::tabs('/admin/subscriptions', 'cat', ['' => 'All', Catalog::CLOUD => 'Cloud Server', Catalog::SELF_HOSTED => 'Self-Hosted'], $cat);
        echo V::page('Subscriptions', $tabs . V::card($filters . V::table(['License', 'Customer', 'Product', 'Type', 'Plan', 'State', 'Ends', 'Installs'], $rows, 'No subscriptions match.'), 'Server-based licenses', $add), $u,
            'Subscriptions and trials for Cloud Server and Self-Hosted products. Each one follows a ' . V::link('/admin/plans', [], 'plan') . '.');
    }

    /** Old link: the single assign flow replaces this form. */
    private static function newForm(): void
    {
        Auth::require('licenses.create');
        $q = Http::int('customer_id') ? ['customer_id' => Http::int('customer_id')] : [];
        Http::redirect('/admin/customers/assign', $q + ['cat' => Catalog::SELF_HOSTED]);
    }

    private static function create(): void
    {
        $u = Auth::require('licenses.create');
        $plan = Subscriptions::plan(Http::int('plan_id'));
        $product = Catalog::find((int) $plan['product_id']) ?? throw new ApiError('NOT_FOUND', 'Product not found', 404);
        if (!Catalog::isServer($product)) {
            throw new ApiError('VALIDATION', 'Subscriptions are only for server-based products.');
        }
        $customerId = Http::int('customer_id');
        if (!$customerId) {
            throw new ApiError('VALIDATION', 'Choose the customer.');
        }
        $hosting = Catalog::hostingForNewLicense($product, Http::post('hosting'));
        if (Http::post('type') === 'trial') {
            Auth::require('trials.manage');
            if ((int) $plan['trial_days'] < 1) {
                throw new ApiError('VALIDATION', 'The plan ' . $plan['name'] . ' offers no trial (trial length 0 days). Choose another plan or edit it under Plans.');
            }
            [$lic, $key] = LicenseService::create($customerId, (int) $product['id'], 'trial', [
                'trial_minutes' => (int) $product['trial_default_minutes'], 'override_reason' => Http::post('override_reason'), 'notes' => Http::post('notes') ?: null,
            ], (int) $u['id']);
            // The plan decides what a trial unlocks and for how long.
            Db::update('licenses', ['plan_id' => (int) $plan['id'], 'offline_days' => (int) $plan['offline_days'], 'trial_minutes' => (int) $plan['trial_days'] * 1440], 'id = ?', [(int) $lic['id']]);
            $title = 'Trial created';
        } else {
            $months = Http::int('months');
            if ($months > 0 && Http::post('purchase_ref') === '') {
                throw new ApiError('VALIDATION', 'Enter the order / payment reference for the first period.');
            }
            [$lic, $key] = Subscriptions::createLicense($customerId, (int) $plan['id'], (int) $u['id'], Http::post('notes') ?: null);
            if ($months > 0) {
                Subscriptions::recordPayment((int) $lic['id'], (int) $u['id'], 'admin', Http::post('purchase_ref'), 'First period', $months);
                Util::customerUpdatePurchase($customerId, Http::post('purchase_ref'));
            }
            $title = 'Subscription created';
        }
        if ($hosting !== null && Catalog::ready()) {
            Db::update('licenses', ['hosting' => $hosting], 'id = ?', [(int) $lic['id']]);
        }
        $c = Db::one('SELECT * FROM customers WHERE id = ?', [$customerId]);
        $summary = 'License <b>' . V::e($lic['public_id']) . '</b> · ' . V::e($product['name']) . ' · ' . V::e($plan['name']) . ' plan · ' . V::e(Catalog::label((string) ($hosting ?? Catalog::SELF_HOSTED))) .
            ' · ' . V::e($c['name'] ?? '') . ' (' . V::e($c['pharmacy_name'] ?? '') . ')' . (Http::post('type') === 'trial' ? ' · ' . (int) $plan['trial_days'] . '-day trial from first activation' : '');
        self::out($title, Admin::keyCard($key, $summary, '/admin/subscriptions/view', ['id' => $lic['id']], (string) $customerId), $u);
    }

    private static function view(): void
    {
        $u = Auth::require('view');
        $l = Db::one('SELECT l.*, c.name AS cname, c.pharmacy_name AS business, c.mobile, c.email, p.name AS product, p.code, p.kind FROM licenses l
            JOIN customers c ON c.id = l.customer_id JOIN products p ON p.id = l.product_id WHERE l.id = ?', [Http::int('id')]) ?? throw new ApiError('NOT_FOUND', 'License not found', 404);
        $product = Catalog::find((int) $l['product_id']) ?? [];
        if (!Catalog::isServer($product)) {
            Http::redirect('/admin/licenses/view', ['id' => (int) $l['id']]);
        }
        $cat = Catalog::licenseCategory($l, $product);
        $plan = Subscriptions::planForLicense($l);
        $cur = Subscriptions::current((int) $l['id']);
        $state = self::state($l, $cur);

        $info = ['License' => $l['public_id'] . ' (key …' . $l['key_hint'] . ')', 'Customer' => $l['cname'] . ' — ' . $l['business'] . ' · ' . ($l['mobile'] ?: $l['email']),
            'Product' => $l['product'], 'Runs on' => Catalog::label($cat), 'Type' => $l['type'], 'Plan' => $plan['name'] ?? '—', 'Policy' => Catalog::policyText($product, $l),
            'Status (server)' => $l['status'],
            'Paid until' => $l['type'] === 'trial' ? 'Trial until ' . Util::dt((int) $l['trial_expires_at']) : Util::dt((int) ($cur['period_end'] ?? 0)),
            'Grace until' => Util::dt((int) ($cur['grace_until'] ?? 0)), 'Installations' => LicenseService::activeCount((int) $l['id']) . ' of ' . $l['max_devices'],
            'Last check' => Util::dt((int) $l['last_verified_at'])];
        $flag = (int) $l['flagged_at'] > 0 ? '<div class="mb-4 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900"><b>Flagged ' . V::e(Util::dt((int) $l['flagged_at'])) . ':</b> ' . V::e($l['flag_reason']) . '</div>' : '';
        $summary = V::card($flag . '<div class="mb-4 flex flex-wrap gap-2">' . V::badge($state) . V::badge($l['type']) . V::category($cat) . '</div>' . V::facts($info, 'md:grid-cols-3'), 'Subscription',
            V::btnLink('/admin/customers/view', ['id' => $l['customer_id']], 'Customer', 'secondary gx-btn-sm') . V::btnLink('/admin/licenses/view', ['id' => $l['id']], 'Status, key and history', 'secondary gx-btn-sm'));

        $tl = array_map(fn ($s) => [V::e(Util::dt((int) $s['created_at'])), V::e($s['plan_name']), V::e(Util::dt((int) $s['period_start'], false) . ' → ' . Util::dt((int) $s['period_end'], false)),
            V::e(Util::dt((int) $s['grace_until'], false)), V::badge($s['status']), V::e($s['source'] . ($s['source_ref'] ? ' · ' . $s['source_ref'] : '')), V::e((string) $s['reason']),
            $s['status'] === 'active' && Auth::can($u, 'licenses.status') ? V::form('/admin/subscriptions/action', '<input type="hidden" name="id" value="' . (int) $l['id'] . '"><input type="hidden" name="action" value="refund"><input type="hidden" name="subscription_id" value="' . (int) $s['id'] . '">' .
                '<input class="gx-input !w-40 !py-1 text-xs" name="reason" placeholder="Refund reason" required>' . V::button('Refund', 'secondary'), 'flex items-center gap-2') : ''],
            Subscriptions::timeline((int) $l['id']));
        $timeline = V::card(V::table(['Recorded', 'Plan', 'Period', 'Grace until', 'Status', 'Source', 'Reason', ''], $tl, 'No paid periods yet.'), 'Payment timeline');

        $devs = array_map(function ($d) use ($u) {
            $usage = json_decode((string) $d['usage_json'], true) ?: [];
            $usageText = $usage ? implode(' · ', array_map(fn ($k, $v) => str_replace('_', ' ', $k) . ' ' . $v, array_keys($usage), $usage)) : '—';
            $release = $d['status'] === 'active' && Auth::can($u, 'devices.reset')
                ? V::form('/admin/devices/deactivate', '<input type="hidden" name="id" value="' . (int) $d['id'] . '"><input class="gx-input !w-40 !py-1 text-xs" name="reason" placeholder="Reason" required>' . V::button('Release', 'secondary'), 'flex items-center gap-2') : '';
            return [V::e((string) $d['domain'] ?: $d['device_name']), V::e(Store::PLATFORMS[$d['platform'] ?? ''] ?? '—'), '<code class="gx-code">' . V::e($d['device_id']) . '</code>', V::badge($d['status']),
                V::e(trim($d['app_version'] . ' · PHP ' . $d['php_version'] . ' · ' . $d['framework_version'], ' ·')), V::e($usageText),
                V::e(Util::dt((int) $d['registered_at'])), V::e(Util::dt((int) $d['last_verified_at'])), $release];
        }, Db::all('SELECT * FROM devices WHERE license_id = ? ORDER BY status, last_verified_at DESC', [(int) $l['id']]));
        $installs = V::card(V::table(['Domain / device', 'Platform', 'ID', 'Status', 'Versions', 'Usage', 'Activated', 'Last seen', ''], $devs, 'Not activated anywhere yet.'), 'Installations');

        $actions = [];
        if (Auth::can($u, 'licenses.status')) {
            $hid = '<input type="hidden" name="id" value="' . (int) $l['id'] . '">';
            $reason = V::input('reason', 'Reason (recorded)', '', 'text', ['required' => true]);
            $planOpts = [];
            foreach (Subscriptions::plans((int) $l['product_id']) as $p) {
                $planOpts[$p['id']] = $p['name'];
            }
            $box = fn (string $action, string $title, string $fields, string $button, string $kind = 'secondary') => V::form('/admin/subscriptions/action',
                $hid . '<input type="hidden" name="action" value="' . $action . '"><h3 class="text-sm font-semibold text-gx-ink">' . V::e($title) . '</h3>' . $fields . V::button($button, $kind), 'gx-panel space-y-3');
            if ($l['type'] === 'subscription') {
                $actions[] = $box('payment', 'Record payment', V::input('months', 'Months', (string) ($plan['billing_months'] ?? 12), 'number', ['min' => 1, 'max' => 60]) .
                    V::input('ref', 'Order / payment ref', '', 'text', ['required' => true]) . $reason, 'Add period', 'primary');
                $actions[] = $box('extend', 'Extend to a date', V::input('until', 'New end date', '', 'date', ['required' => true], 'Goodwill or correction.') . $reason, 'Extend');
                $actions[] = $box('plan', 'Change plan', V::select('plan_id', 'Plan', $planOpts, (string) $l['plan_id']) . $reason, 'Change plan');
            }
            if ($l['type'] === 'trial' && in_array($l['status'], ['active', 'expired', 'suspended'], true)) {
                $actions[] = $box('convert', 'Convert trial to subscription', V::select('plan_id', 'Plan', $planOpts, (string) $l['plan_id']) .
                    V::input('ref', 'Order / payment ref', '', 'text', ['required' => true]), 'Convert', 'primary');
            }
            if (Catalog::ready() && Catalog::hosting($product) === 'both') {
                $actions[] = $box('hosting', 'Where it runs', V::select('hosting', 'Hosting', [Catalog::CLOUD => 'Cloud Server (GeckoX cloud)', Catalog::SELF_HOSTED => 'Self-Hosted (customer\'s server)'], $cat) . $reason, 'Save');
            }
            if ((int) $l['flagged_at'] > 0) {
                $actions[] = $box('clear_flag', 'Clear abuse flag', $reason, 'Clear flag');
            }
        }
        $actionsCard = $actions ? V::card('<div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">' . implode('', $actions) . '</div>' .
            '<p class="mt-4 text-xs text-gx-muted">Suspend, revoke, restore, replace key and delete: ' . V::link('/admin/licenses/view', ['id' => $l['id']], 'license page') . '.</p>', 'Actions') : '';

        $events = array_map(fn ($e) => [V::e(Util::dt((int) $e['at'])), V::e($e['actor_type'] . ($e['actor_id'] ? ' ' . $e['actor_id'] : '')), V::e($e['action']), V::json($e['detail'])],
            Db::all('SELECT * FROM events WHERE license_id = ? ORDER BY id DESC LIMIT 100', [(int) $l['id']]));

        self::out('Subscription ' . $l['public_id'], $summary . $actionsCard . $timeline . $installs .
            V::card(V::table(['Time', 'By', 'Event', 'Detail'], $events, 'No history.'), 'History'), $u);
    }

    private static function action(): void
    {
        $u = Auth::require('licenses.status');
        $id = Http::int('id');
        $reason = Http::post('reason');
        switch (Http::post('action')) {
            case 'payment':
                Subscriptions::recordPayment($id, (int) $u['id'], 'admin', Http::post('ref'), $reason, Http::int('months'));
                Http::flash('Period added. The installation gets it at its next sync, or when the customer clicks Sync License.');
                break;
            case 'extend':
                $until = strtotime(Http::post('until') . ' 23:59:59 Asia/Dhaka');
                if ($until === false) {
                    throw new ApiError('VALIDATION', 'Enter a valid date.');
                }
                Subscriptions::recordPayment($id, (int) $u['id'], 'admin', 'manual extension', $reason, null, $until);
                Http::flash('Extended.');
                break;
            case 'refund':
                Subscriptions::refund(Http::int('subscription_id'), (int) $u['id'], $reason);
                Http::flash('Period refunded. If no paid time is left, the license is revoked (customer data stays readable in the app).');
                break;
            case 'plan':
                Subscriptions::changePlan($id, Http::int('plan_id'), (int) $u['id'], $reason);
                Http::flash('Plan changed.');
                break;
            case 'convert':
                Auth::require('trials.manage');
                [$lic, $key] = Subscriptions::convertTrial($id, Http::int('plan_id'), (int) $u['id'], Http::post('ref'));
                if ($key !== null) {
                    $old = Db::one('SELECT hosting FROM licenses WHERE id = ?', [$id]);
                    if (Catalog::ready() && !empty($old['hosting'])) {
                        Db::update('licenses', ['hosting' => $old['hosting']], 'id = ?', [(int) $lic['id']]);
                    }
                    self::out('Trial converted', Admin::keyCard($key, 'New subscription license <b>' . V::e($lic['public_id']) . '</b>. The installation moved over automatically.',
                        '/admin/subscriptions/view', ['id' => $lic['id']], (string) $lic['customer_id']), $u);

                    return;
                }
                Http::flash('This trial was already converted.');
                $id = (int) $lic['id'];
                break;
            case 'hosting':
                $h = Http::post('hosting');
                if (!in_array($h, [Catalog::CLOUD, Catalog::SELF_HOSTED], true) || mb_strlen($reason) < 3) {
                    throw new ApiError('VALIDATION', 'Choose where it runs and enter a reason.');
                }
                Db::update('licenses', ['hosting' => $h, 'updated_at' => Util::now()], 'id = ?', [$id]);
                Util::event('admin', (string) $u['id'], $id, null, 'license.hosting_changed', ['hosting' => $h, 'reason' => $reason]);
                Http::flash('Saved: this subscription is now listed under ' . Catalog::label($h) . '.');
                break;
            case 'clear_flag':
                Subscriptions::clearFlag($id, (int) $u['id'], $reason);
                Http::flash('Flag cleared.');
                break;
            default:
                throw new ApiError('VALIDATION', 'Unknown action.');
        }
        Http::redirect('/admin/subscriptions/view', ['id' => $id]);
    }

    // ================================================================== database updates

    private static function database(): void
    {
        $u = Auth::require('settings.edit');
        $applied = Migrator::applied();
        $rows = array_map(fn ($v) => [V::e($v), in_array($v, $applied, true) ? V::badge('ok') : V::badge('open')], Migrator::all());
        $pending = Migrator::pending();
        $run = $pending ? V::form('/admin/database/run', '<p class="text-sm text-gx-muted">Take a backup first (hPanel → Databases → phpMyAdmin → Export). Updates only add tables and columns; existing data is kept.</p>' . V::button('Apply ' . count($pending) . ' update(s)', 'primary'))
            : '<p class="gx-hint">The database is up to date.</p>';
        self::out('Database Updates', V::card($run . '<div class="mt-4">' . V::table(['Migration', 'Status'], $rows) . '</div>'), $u);
    }

    private static function databaseRun(): void
    {
        $u = Auth::require('settings.edit');
        @set_time_limit(300);
        $done = Migrator::run();
        Util::security('info', 'platform.migrated', ['versions' => $done, 'via' => 'admin'], (int) $u['id']);
        Http::flash($done ? 'Applied: ' . implode(', ', $done) : 'Nothing to apply.');
        Http::redirect('/admin/database');
    }

    // ================================================================== helpers

    /** The state the app would compute right now (for display only; the app decides from its token). */
    private static function state(array $lic, ?array $period): string
    {
        if (in_array($lic['status'], ['suspended', 'revoked', 'converted'], true)) {
            return $lic['status'];
        }
        $now = Util::now();
        if ($lic['type'] === 'trial') {
            return (int) $lic['trial_expires_at'] === 0 || (int) $lic['trial_expires_at'] > $now ? 'trial' : 'expired';
        }
        $end = (int) ($period['period_end'] ?? 0);
        $grace = (int) ($period['grace_until'] ?? 0);

        return $now <= $end ? 'active' : ($now <= $grace ? 'grace' : 'expired');
    }

    private static function limit(mixed $v): string
    {
        return $v === null ? '∞' : (string) $v;
    }

    private static function out(string $title, string $body, array $u): void
    {
        echo V::page($title, $body, $u);
    }
}
