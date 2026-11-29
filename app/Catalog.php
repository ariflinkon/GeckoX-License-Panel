<?php
/**
 * The one product catalog every admin screen reads from.
 *
 * A product belongs to a category. Device-based (kind = 'device', API v1,
 * activated per device, sold as lifetime / fixed-period licenses):
 *   excel        Excel-Based workbooks
 *   desktop      Desktop Software (Windows / macOS programs)
 *   android      Android App (APK or Play Store)
 * Server-based (kind = 'installation', API v2, sold as plan subscriptions):
 *   cloud        Cloud Server (runs on GeckoX's own managed cloud)
 *   self_hosted  Self-Hosted (installed on the customer's server)
 *
 * A server product can be offered both ways (products.hosting = 'both'); each
 * of its licenses then records where that customer runs it (licenses.hosting).
 * Customers, Licenses, Trials, Subscriptions, Plans and the product menus all
 * call this class, so they always show the same products in the same groups.
 */
declare(strict_types=1);

namespace GeckoX;

final class Catalog
{
    public const EXCEL = 'excel';
    public const DESKTOP = 'desktop';
    public const ANDROID = 'android';
    public const CLOUD = 'cloud';
    public const SELF_HOSTED = 'self_hosted';

    /** Category => [menu label, policy name, one-line explanation, icon]. */
    public const CATEGORIES = [
        self::EXCEL => ['Excel-Based', 'Local / Excel Policy', 'Excel workbooks that run on the customer\'s computer. Sold as lifetime or fixed-period licenses, activated per computer.', 'grid'],
        self::DESKTOP => ['Desktop Software', 'Desktop Software Policy', 'Installed programs for Windows or macOS. Sold as lifetime or fixed-period licenses, activated per computer.', 'monitor'],
        self::ANDROID => ['Android App', 'Android App Policy', 'Android apps (APK or Play Store). Sold as lifetime or fixed-period licenses, activated per phone or tablet.', 'phone'],
        self::CLOUD => ['Cloud Server', 'Cloud Server Policy', 'Runs on GeckoX\'s own managed cloud. Sold as plan subscriptions.', 'cloud'],
        self::SELF_HOSTED => ['Self-Hosted', 'Self-Hosted Policy', 'Installed on the customer\'s own server. Sold as plan subscriptions.', 'server'],
    ];

    /** Device-based categories (activated per device, API v1) and server-based ones (API v2). */
    public const DEVICE = [self::EXCEL, self::DESKTOP, self::ANDROID];
    public const SERVER = [self::CLOUD, self::SELF_HOSTED];

    /** Where a server product can run (products.hosting). */
    public const HOSTING = [
        self::CLOUD => 'Cloud Server only',
        self::SELF_HOSTED => 'Self-Hosted only',
        'both' => 'Cloud Server and Self-Hosted',
    ];

    private static ?bool $ready = null;
    private static ?bool $platforms = null;

    /** True once the 1.3.0 database update (hosting columns) has been applied. */
    public static function ready(): bool
    {
        return self::$ready ??= !in_array('2026_11_19_008_product_categories', Migrator::pending(), true);
    }

    /** True once products.platform / download_url exist (Desktop and Android categories). */
    public static function platformsReady(): bool
    {
        return self::$platforms ??= !in_array('2026_11_19_009_device_platforms', Migrator::pending(), true);
    }

    public static function isDeviceCategory(string $cat): bool
    {
        return in_array($cat, self::DEVICE, true);
    }

    /** "excel", "desktop" or "android" for device products; null for server products. */
    public static function platform(array $p): ?string
    {
        if (self::isServer($p)) {
            return null;
        }
        $pl = (string) ($p['platform'] ?? '');

        return in_array($pl, self::DEVICE, true) ? $pl : self::EXCEL;
    }

    /** What one license is activated on: computer, phone/tablet or installation. */
    public static function deviceNoun(?string $cat, bool $plural = false): string
    {
        $n = match ($cat) {
            self::ANDROID => ['phone', 'phones'],
            self::CLOUD, self::SELF_HOSTED => ['installation', 'installations'],
            self::EXCEL, self::DESKTOP => ['computer', 'computers'],
            default => ['device', 'devices'],
        };

        return $n[$plural ? 1 : 0];
    }

    public static function valid(string $cat): bool
    {
        return isset(self::CATEGORIES[$cat]);
    }

    public static function label(string $cat): string
    {
        return self::CATEGORIES[$cat][0] ?? 'All products';
    }

    public static function describe(string $cat): string
    {
        return self::CATEGORIES[$cat][2] ?? '';
    }

    public static function icon(string $cat): string
    {
        return self::CATEGORIES[$cat][3] ?? 'box';
    }

    public static function isServer(array $p): bool
    {
        return ($p['kind'] ?? 'device') === 'installation';
    }

    /** null for Excel products; 'cloud', 'self_hosted' or 'both' for server products. */
    public static function hosting(array $p): ?string
    {
        if (!self::isServer($p)) {
            return null;
        }
        $h = (string) ($p['hosting'] ?? '');

        return isset(self::HOSTING[$h]) ? $h : self::SELF_HOSTED;
    }

    /** @return list<string> the categories a product is listed under */
    public static function categoriesOf(array $p): array
    {
        return match (self::hosting($p)) {
            null => [self::platform($p)],
            'both' => [self::CLOUD, self::SELF_HOSTED],
            default => [self::hosting($p)],
        };
    }

    /** Also accepts 'device' (any device-based product) and 'server' (any server-based product). */
    public static function inCategory(array $p, string $cat): bool
    {
        if ($cat === 'device' || $cat === 'server') {
            return self::isServer($p) === ($cat === 'server');
        }

        return in_array($cat, self::categoriesOf($p), true);
    }

    /** "Excel-Based", "Cloud Server", "Self-Hosted" or "Cloud Server + Self-Hosted". */
    public static function productCategoryLabel(array $p): string
    {
        return implode(' + ', array_map([self::class, 'label'], self::categoriesOf($p)));
    }

    /** The single product list. Ordered by name; optional category and active-only filters. */
    public static function products(?string $cat = null, bool $activeOnly = false): array
    {
        $all = Db::all('SELECT * FROM products ORDER BY name, id');

        return array_values(array_filter($all, fn ($p) => (!$activeOnly || $p['status'] === 'active') && ($cat === null || $cat === '' || self::inCategory($p, $cat))));
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM products WHERE id = ?', [$id]);
    }

    /**
     * Products for a <select>, grouped by category: [group label => [id => label]].
     * A product sold both ways is listed once, under "Server-Based".
     */
    public static function grouped(?string $cat = null, bool $activeOnly = true): array
    {
        $out = [];
        foreach (self::products($cat, $activeOnly) as $p) {
            $group = self::valid((string) $cat) ? self::label((string) $cat) : (self::isServer($p) ? 'Server-Based' : self::label((string) self::platform($p)));
            $out[$group][$p['id']] = $p['name'] . ' (' . $p['code'] . ')' . ($p['status'] !== 'active' ? ' — retired' : '');
        }
        ksort($out);

        return $out;
    }

    /** Category of one license: device products by platform; server licenses use their own hosting. */
    public static function licenseCategory(array $lic, array $product): string
    {
        if (!self::isServer($product)) {
            return (string) self::platform($product);
        }
        $h = (string) ($lic['hosting'] ?? '');
        if ($h === self::CLOUD || $h === self::SELF_HOSTED) {
            return $h;
        }

        return self::hosting($product) === self::CLOUD ? self::CLOUD : self::SELF_HOSTED;
    }

    /** Descriptive policy name (replaces "Policy v1 / v2"). */
    public static function policyName(array $product, ?array $lic = null): string
    {
        if ($lic !== null) {
            return self::CATEGORIES[self::licenseCategory($lic, $product)][1];
        }
        $cats = self::categoriesOf($product);

        return count($cats) > 1 ? 'Server Policy (Cloud + Self-Hosted)' : self::CATEGORIES[$cats[0]][1];
    }

    /** "Local / Excel Policy · revision 2" — the number is the internal revision signed into tokens. */
    public static function policyText(array $product, ?array $lic = null): string
    {
        $rev = (int) (($lic ?? $product)['policy_version'] ?? 1);

        return self::policyName($product, $lic) . ' · revision ' . $rev;
    }

    /**
     * SQL condition selecting licenses of a category. Needs `licenses l JOIN products p`.
     * 'device' = every device-based category, 'server' = every server-based one.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public static function licenseWhere(string $cat, string $l = 'l', string $p = 'p'): array
    {
        if ($cat === 'device') {
            return ["COALESCE($p.kind, 'device') <> 'installation'", []];
        }
        if ($cat === 'server') {
            return ["$p.kind = 'installation'", []];
        }
        if (self::isDeviceCategory($cat)) {
            if (!self::platformsReady()) {            // before the database update every device product is Excel-Based
                return [$cat === self::EXCEL ? "COALESCE($p.kind, 'device') <> 'installation'" : '1 = 0', []];
            }

            return ["COALESCE($p.kind, 'device') <> 'installation' AND COALESCE($p.platform, 'excel') = '$cat'", []];
        }
        if (!self::ready()) {                       // before the database update every server product counts as self-hosted
            return $cat === self::SELF_HOSTED ? ["$p.kind = 'installation'", []] : ['1 = 0', []];
        }
        if ($cat === self::CLOUD) {
            return ["$p.kind = 'installation' AND ($l.hosting = 'cloud' OR ($l.hosting IS NULL AND $p.hosting = 'cloud'))", []];
        }
        if ($cat === self::SELF_HOSTED) {
            return ["$p.kind = 'installation' AND ($l.hosting = 'self_hosted' OR ($l.hosting IS NULL AND COALESCE($p.hosting, 'self_hosted') <> 'cloud'))", []];
        }

        return ['1 = 1', []];
    }

    /** Where a new server license runs: forced for single-hosting products, chosen for "both". */
    public static function hostingForNewLicense(array $product, string $requested): ?string
    {
        $h = self::hosting($product);
        if ($h === null) {
            return null;
        }
        if ($h !== 'both') {
            return $h;
        }

        return in_array($requested, [self::CLOUD, self::SELF_HOSTED], true) ? $requested : self::SELF_HOSTED;
    }

    /** How many licenses (any type, any status) use a product. */
    public static function licenseCount(int $productId): int
    {
        return (int) Db::val('SELECT COUNT(*) FROM licenses WHERE product_id = ?', [$productId]);
    }
}
