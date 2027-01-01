# Changelog — GeckoX Licensing Dashboard

Semantic versioning. The code as received on 2026-11-04 is recorded as **1.0.0**.

## [2.24.0] — 2027-01-02

### Added
- **Rice Mill Manager** (`geckox-mill`, keys `GXRM`), software for auto and husking rice mills, chatals, mills that work for a fee, paddy arots and rice wholesalers: a cloud product with the plans `mobile`, `web` and `both`; a 14-day trial of `both` and 7 extra days after the end (migration `2027_01_04_035_mill_product_and_plans`). Its limits have their own fields in Plans; where a package runs is in `platforms`.
- `tests/mill_check.php`, which also runs on GitHub.

### Deploying
- Take a database backup. Upload `app/AdminV2.php` and the new migration, then apply the database update (new rows only). Do this before geckox.net gets its update.
- To take it back: archive the product in Products. Once a license was sold, do not delete the rows.

## [2.23.0] — 2027-01-02

### Added
- **KrishiGhor** (`geckox-agri`, keys `GXAG`), software for fertilizer dealers, card-holding retailers, and seed and pesticide shops: a cloud product with the plans `mobile`, `web` and `both`; a 14-day trial of `both` and 7 extra days after the end (migration `2027_01_03_034_agri_product_and_plans`). Its limits have their own fields in Plans; where a package runs is in `platforms`.
- `tests/agri_check.php`, which also runs on GitHub.

### Deploying
- Take a database backup. Upload `app/AdminV2.php` and the new migration, then apply the database update (new rows only). Do this before geckox.net gets its update.
- To take it back: archive the product in Products. Once a license was sold, do not delete the rows.

## [2.22.0] — 2026-12-28

### Added
- **SajGhor** (`geckox-cosmetics`, keys `GXCS`), software for cosmetics and fancy shops, wholesalers, Facebook sellers and importers: a cloud product with the plans `mobile`, `web` and `both`; a 14-day trial of `both` and 7 extra days after the end (migration `2027_01_02_033_cosmetics_product_and_plans`). Its limits have their own fields in Plans; where a package runs is in `platforms`. 2.21.0 is the version of Garage & Parts Manager.
- `tests/cosmetics_check.php`, which also runs on GitHub.

### Deploying
- Take a database backup. Upload `app/AdminV2.php` and the new migration, then apply the database update (new rows only). Do this before geckox.net gets its update.

## [2.21.0] — 2026-12-28

### Added
- **Garage & Parts Manager** (`geckox-garage`, keys `GXGR`), software for motorcycle and car garages, service centres and parts shops: a cloud product with the plans `mobile`, `web` and `both`; a 14-day trial of `both` and 7 extra days after the end (migration `2027_01_01_032_garage_product_and_plans`). Its limits have their own fields in Plans; where a package runs is in `platforms`.
- `tests/garage_check.php`, which also runs on GitHub.

### Deploying
- Take a database backup. Upload `app/AdminV2.php` and the new migration, then apply the database update (new rows only). Do this before geckox.net gets its update.
- To take it back: archive the product in Products. Once a license was sold, do not delete the rows.

## [2.20.0] — 2026-12-28

- New product ChamberDesk (`geckox-chamber`) with Mobile, Cloud and Mobile + Cloud plans (migration 031).

## [2.19.1] — 2026-12-27

### Changed
- **GeckoX Site Log** is called **Construction Management**: customers of geckox.net read this name beside their subscription. The product code `geckox-sitelog`, the key prefix `GXSL`, plans and licenses stay (migration `2026_12_30_030_construction_management_name`). A name changed by hand is kept.

### Deploying
- Take a database backup, upload the new migration and apply the database update. One product row changes.

## [2.19.0] — 2026-12-26

### Added
- **School, Madrasa & Coaching** (`geckox-academy`, keys `GXAC`), software for kindergartens, schools, madrasas and coaching centres: a cloud product with 36 plans, `{kg|school|madrasa|coaching}-{mobile|web|both}-{s|m|l}`, so each kind can have prices of its own. The size is the number of students (`max_students`). A 14-day trial of `…-both-m` and 7 extra days after the end (migration `2026_12_29_029_academy_product_and_plans`).
- `tests/academy_check.php`, which also runs on GitHub.

### Deploying
- Take a database backup. Upload `app/AdminV2.php` and the new migration, then apply the database update (new rows only). Do this before geckox.net gets its update.
- To take it back: archive the product in Products. Once a license was sold, do not delete the rows.

## [2.18.0] — 2026-12-26

### Added
- **Restaurant & Fast Food** (`geckox-resto`, keys `GXRS`), software for restaurants, fast food, cafes, food carts and cloud kitchens: a cloud product with the plans `mobile`, `web` and `both`; a 14-day trial of `both` and 7 extra days after the end (migration `2026_12_29_028_resto_product_and_plans`). Its limits have their own fields in Plans; where a package runs is in `platforms`.
- `tests/resto_check.php`, which also runs on GitHub.

### Deploying
- Take a database backup. Upload `app/AdminV2.php` and the new migration, then apply the database update (new rows only). Do this before geckox.net gets its update.
- To take it back: archive the product in Products. Once a license was sold, do not delete the rows.

## [2.17.0] — 2026-12-26

### Added
- **Mobile Shop Manager** (`geckox-gadget`, keys `GXGS`), software for mobile, electronics, used-phone and repair shops: a cloud product with the plans `mobile`, `web` and `both`; a 14-day trial of `both` and 7 extra days after the end (migration `2026_12_28_027_gadget_product_and_plans`). Its limits have their own fields in Plans; where a package runs is in `platforms`.
- `tests/gadget_check.php`, which also runs on GitHub.

### Deploying
- Take a database backup. Upload `app/AdminV2.php` and the new migration, then apply the database update (new rows only). Do this before geckox.net gets its update.
- To take it back: archive the product in Products. Once a license was sold, do not delete the rows.

## [2.16.0] — 2026-12-26

### Added
- **Dorji & Tailors** (`geckox-dorji`, keys `GXTL`), software for tailor shops, ladies tailors and boutiques: a cloud product with the plans `mobile`, `web` and `both`; a 14-day trial of `both` and 7 extra days after the end (migration `2026_12_27_026_dorji_product_and_plans`). Its limits and options have their own fields in Plans; where a plan runs is in `platforms`.
- `tests/dorji_check.php`, which also runs on GitHub.

### Deploying
- Take a database backup. Upload `app/AdminV2.php` and the new migration, then apply the database update (new rows only). Do this before geckox.net gets its update.
- To take it back: archive the product in Products. Once a license was sold, do not delete the rows.

## [2.15.0] — 2026-12-26

### Added
- **Vehicle Owner Manager** (`geckox-gari`, keys `GXGM`), software for owners of auto-rickshaws, trucks and rental cars: a cloud product with the plans `free` (1 vehicle), `starter` (5), `pro` (20) and `business` (no limit); a 14-day trial of `pro` and 7 extra days after the end (migration `2026_12_26_025_gari_product_and_plans`). Its limits and options have their own fields in Plans.
- `tests/gari_check.php`, which also runs on GitHub.

### Deploying
- Take a database backup. Upload `app/AdminV2.php` and the new migration, then apply the database update (new rows only). Do this before geckox.net gets its update.
- To take it back: archive the product in Products. Once a license was sold, do not delete the rows.

## [2.14.0] — 2026-12-25

### Added
- **Farm** (`geckox-farm`, keys `GXFM`), software for poultry and dairy farms: a cloud product with three packages (`mobile`, `web`, `both`), each in the sizes `-s`, `-m` and `-l` (2,000 birds or 10 cattle, 10,000 or 50, 30,000 or 200), and `dealer` for companies; a 14-day trial of `both-m` and 7 extra days after the end (migration `2026_12_25_024_farm_product_and_plans`). `free`, a very small free step, is there but switched off. Its limits have their own fields in Plans; where a package runs is in `platforms`.
- `tests/farm_check.php`, which also runs on GitHub.

### Deploying
- Take a database backup. Upload `app/AdminV2.php` and the new migration, then apply the database update (new rows only). Do this before geckox.net gets its update.
- To take it back: archive the product in Products. Once a license was sold, do not delete the rows.

## [2.13.0] — not released

### Added
- **Grocery & General Store POS** (`geckox-mudi`, keys `GXMD`): a cloud product with the plans `starter`, `business` and `enterprise`; a 14-day trial on `business` only and 7 extra days after the end (migration `2026_12_24_023_mudi_product_and_plans`). What a plan allows is edited in the POS itself. Grocery & Super Shop Pro is another product and stays as it is.
- `tests/mudi_check.php`, which also runs on GitHub.

### Deploying
- Take a database backup. Upload the new migration, then apply the database update (new rows only).
- To take it back: archive the product in Products. Once a license was sold, do not delete the rows.

## [2.12.0] — 2026-12-24

### Added
- **Factory Production & Wages** (`geckox-karkhana`, keys `GXKM`), a cloud product with a mobile app: fifteen plans, `mobile`, `cloud` or `both` for up to 15, 25, 50, 100 or 150 active workers; a 7-day trial on `both-25` only (migration `2026_12_24_022_karkhana_product_and_plans`). The worker limit has its own field in Plans.
- Store API: the order line `{"change_plan": "LIC-…", "plan": "…"}` moves a running subscription to another plan of the same product and keeps the end date. Used when a customer pays the difference for a bigger package.
- `tests/karkhana_check.php`, which also runs on GitHub.

### Deploying
- Take a database backup. Upload `app/AdminV2.php`, `app/Store.php` and the new migration, then apply the database update (new rows only). Do this before geckox.net gets its update.
- To take it back: archive the product in Products. Once a license was sold, do not delete the rows.

## [2.11.0] — not released

### Added
- **Diagnostic & Clinic** (`geckox-diag`, keys `GXDC`), software for diagnostic centres, laboratories, chambers and small clinics: a cloud product with three packages (`chamber`, `diagnostic`, `both`), each in the sizes `-s`, `-m` and `-l` (1,000, 5,000 and 20,000 bills a month); a 14-day trial of `both-m` and 7 extra days after the end (migration `2026_12_24_021_diagnostic_product_and_plans`). Its limits and options have their own fields in Plans. Nothing about the safety of patients is an option here.
- `tests/diagnostic_check.php`, which also runs on GitHub.

### Deploying
- Take a database backup. Upload `app/AdminV2.php` and the new migration, then apply the database update (new rows only).
- To take it back: archive the product in Products. Once a license was sold, do not delete the rows.

## [2.10.0] — not released

### Added
- **Salon & Parlour** (`geckox-salon`, keys `GXSP`), software for salons and beauty parlours: a cloud product with the plans `starter`, `pro` and `business`; a 7-day trial on `pro` only (migration `2026_12_24_020_salon_product_and_plans`). Its limits have their own fields in Plans: staff, branches, storage, and bridal packages with home service (blank = unlimited).
- `tests/salon_check.php`, which also runs on GitHub.

### Deploying
- Take a database backup. Upload `app/AdminV2.php` and the new migration, then apply the database update (new rows only).
- To take it back: archive the product in Products. Once a license was sold, do not delete the rows.

## [2.9.0] — not released

### Added
- **Pharmacy Counter** (`geckox-pharmacy`, keys `GXPH`), software for pharmacies: a cloud product with the plans `starter`, `pro` and `chain`; a 7-day trial on `pro` only and 7 extra days after the end (migration `2026_12_24_019_pharmacy_product_and_plans`). Branches, counters, staff, wholesale, home delivery and central buying have their own fields in Plans (blank = unlimited).
- `tests/pharmacy_check.php`, which also runs on GitHub.

### Deploying
- Take a database backup. Upload `app/AdminV2.php` and the new migration, then apply the database update (new rows only).
- To take it back: archive the product in Products. Once a license was sold, do not delete the rows.

## [2.8.0] — 2026-12-24

### Added
- **GeckoX Travel** (`geckox-travel`, keys `GXTU`), software for travel, Hajj and Umrah agencies: a cloud product with the plans `starter`, `pro` and `business`; a 7-day trial on `pro` only (migration `2026_12_24_018_travel_product_and_plans`). Its limits have their own fields in Plans: users, batches that are not closed yet, storage and messages per month (blank = unlimited).
- `tests/travel_check.php`, which also runs on GitHub.

### Deploying
- Take a database backup. Upload `app/AdminV2.php` and the new migration, then apply the database update (new rows only).
- To take it back: archive the product in Products. Once a license was sold, do not delete the rows.

## [2.7.0] — 2026-12-23

### Added
- **GeckoX Jewellery Shop Manager** (`geckox-jewel`, keys `GXJW`), a cloud product with the plans `starter`, `pro` and `business`; a 14-day trial on `pro` only (migration `2026_12_23_017_jewel_product_and_plans`). Its limits and options have their own fields in Plans. `pawn_ledger` and `saving_scheme` are off in every plan and stay off until a lawyer has given a written opinion.
- `tests/jewel_check.php`, which also runs on GitHub.

### Deploying
- Take a database backup. Upload `app/AdminV2.php` and the new migration, then apply the database update (new rows only).

## [2.6.0] — 2026-12-23

### Added
- **GeckoX Landlord & Rent Manager** (`geckox-rent`, keys `GXLR`), a cloud product with the plans `starter`, `pro` and `business`; a 14-day trial on `pro` only (migration `2026_12_23_016_rent_product_and_plans`). Its limits and options have their own fields in Plans.
- `tests/rent_check.php`, which also runs on GitHub.

### Deploying
- Take a database backup. Upload `app/AdminV2.php` and the new migration, then apply the database update (new rows only).

## [2.5.0] — 2026-12-23

### Added
- **Construction Estimate Pack** (`geckox-estimate`, keys `GXCE`), a cloud product with the plans `starter`, `pro` and `business`; a 7-day trial on `pro` only (migration `2026_12_23_015_estimate_product_and_plans`). Its limits have their own fields in Plans: saved estimates (blank = unlimited), own logo, client links.

### Deploying
- Take a database backup. Upload `app/AdminV2.php` and the new migration, then apply the database update (new rows only).

## [2.4.0] — 2026-12-22

### Added
- **GeckoX Site Log** (`geckox-sitelog`, keys `GXSL`), a cloud product with the plans `starter`, `pro` and `business`; a 7-day trial on `pro` only (migration `2026_12_22_014_sitelog_product_and_plans`). Its limits and options have their own fields in Plans; `platforms` is in the JSON box.
- Store API: `POST /licenses/{id}/devices` and `POST /licenses/{id}/devices/{device}/sign-out`, for the phone and desktop apps of an online tool. Phones and computers are counted against `max_mobile_devices` and `max_desktop_devices` of the plan.
- The license object carries `plan.entitlements`, for subscriptions and server trials, and `platform` on each device. Every existing field is unchanged.
- The subscription page shows the platform of each device.
- `tests/sitelog_check.php`, and `tests/migrations_check.php`: new migrations only add, and an update keeps every old row (SQLite and MariaDB). Both run on GitHub.

### Deploying
- Take a database backup. Upload `app/Store.php`, `app/AdminV2.php` and the new migration, then apply the database update (one new nullable column, `devices.platform`, and new rows). `/api/v1` and `/api/v2` are unchanged.

## [2.3.0] — 2026-12-22

### Added
- **Tender Match Engine** (`geckox-tender`), a cloud product with the plans `starter`, `pro` and `business` and a 7-day trial (migration `2026_12_22_013_tender_product_and_plans`). It is an online tool on geckox.net: the customer signs in with the website account and no installation is activated.
- Store API: a trial line may carry `"start_now": true`, so the trial of an online tool starts with the order. The license object of a server trial now carries `plan` and `hosting`.

### Deploying
- Upload `app/Store.php` and the new migration, then apply the database update.

## [2.2.0] — 2026-12-17

### Added
- **Any license length.** Fixed-period licenses can be 1 to 120 months (3, 6, **8**, 12, 18, 24…), not only 1/3/6/12/24, when issued, renewed or converted from a trial: from geckox.net (`term:N`, `renew` with any `months`) and in the admin forms (“Other number of months…”). The store catalog says so (`term_months: {min: 1, max: 120}`).
- **Same package bought again = more time on the same license.** Order lines with `"extend_existing": true` (or `license: "renew:N"`) add the months to the customer's newest running or ended fixed-period license of that product (from today if it already ended), or a period to their running subscription (switching plan if needed). Lifetime bought on top of a fixed period makes it lifetime. Same key, status `renewed`.
- **Trial → paid upgrade from the customer portal.** A normal new-license line with `"convert_trial": "LIC-…"` upgrades the customer's trial: it becomes `converted`, its devices move to the new paid license and it counts in the conversion report. A trial that isn't theirs, is for another product, or was already converted is ignored and the line issues normally. Strict form: `{"convert": "LIC-…"}`.
- **`GET /api/store/v1/orders/{order_id}`**: what was delivered for an order (status, license, key for 30 days), so geckox.net can find a paid order without a key and resend it.
- **Expiry reminders to geckox.net** (cron): webhook `license.expiring` 14, 7, 3 and 1 days before a fixed-period license or subscription period ends (3 and 1 days for trials longer than that), once each, with a ready `renew.order_item` for a one-click renewal or trial upgrade link; `license.expired` when a subscription's paid period ends. Days are editable in System → geckox.net Store API.
- **Reports** is now a hub with four tabs, each with period and product filters, headline figures and **CSV export**: Trials (issued, started, running, ended, upgraded, by product and length), Licenses (lifetime vs fixed period sold, renewals, running / ended / stopped now, by product), Subscriptions (running, grace, ended, new, renewals, refunds, by plan, ending soon) and Trial conversions (time to convert, by product).
- **Delete API keys**: a revoked or never-used geckox.net key can be deleted for good (with a confirmation; logged as `store.key_deleted`). A key in use must be revoked first.
- **Customers → Check names**: lists customers whose name is the business name (or an e-mail / placeholder); fix the person and business there, or **Ask geckox.net to resend** the profiles (webhook `customer.sync_requested`).

### Changed
- Customer names from geckox.net: `name` is the person and `business` the company. An order now also corrects a stored name that was only a stand-in (the e-mail, the business name, "geckox.net customer N") and a business that was only a copy of the name; `customer.overwrite: true` on an order updates the profile like `PUT /customers`.
- **Orders**: “GeckoX orders” is now simply **Orders** (`/admin/orders`; the old addresses redirect). Older WooCommerce order lines, if any, stay listed as history with an “older shop” tag.
- **Sidebar**: Dashboard · Catalog (Products, Plans) · Sales & Licensing (Orders, Licenses, Subscriptions, Trials, Reports) · Devices (Devices, Activations, Reset requests, Verification logs) · People (Customers, Admin users) · System (Settings, geckox.net Store API, Security logs, Database updates).

### Removed
- **WooCommerce**: the `POST /api/v1/integrations/woocommerce` endpoint, `app/Shop.php`, the WooCommerce orders page, the shop secret card in System Settings and the `woocommerce` payment source. The `shop_orders` table stays (geckox.net orders use it).

### Database
- Migration `2026_12_17_012_expiry_reminders` (Admin → System → Database updates): new table `expiry_reminders`; deletes the four `woo_*` settings (the old shop secret). Nothing else changes.

### Deploying
- Upload the new code as usual, then apply the database update. `app/Shop.php` can be deleted on the server (nothing loads it any more). `config/config.php` and `storage/keys/` stay untouched.
- Unchanged: every `/api/v1/*` device route, `/api/v2/*`, the Google Drive broker, and every existing Store API field and response.

## [2.1.0] — 2026-12-14

### Added
- **Google Drive backup broker** for device products (SamityX Pro first). The workbook backs up straight to the customer's own Google Drive; this server only holds the Google OAuth client and the customer's refresh token (AES-256-GCM encrypted) and hands out short-lived access tokens. No backup data passes through the server, and the client secret is never in a workbook. Contract: `docs/gdrive-backup-api.md`.
  - `POST /api/v1/backup/gdrive/init`, `/token`, `/disconnect`: device-signed with the existing v1 challenge (`PSEM-DEVICE-V1|gdrive_init|…`, `gdrive_token`, `gdrive_disconnect`). `init` and `token` need a usable license; `disconnect` works on any activated device.
  - `GET /portal/gdrive/connect` (to Google's consent screen: `drive.file` scope only, offline access, PKCE S256) and `GET /portal/gdrive/callback` (stores the link, bilingual English/Bengali result page). One-time 10-minute links, bound to the browser that started them.
  - Config: `google_client_id`, `google_client_secret`, `google_redirect_uri`, `gdrive_token_encryption_key` (all optional; off until the client id is set).
  - Events `gdrive.*`; cron deletes old connect attempts.
- `tests/gdrive_broker_check.php`: dev-only end-to-end check (SQLite, fake Google, real router), including v1 activate/verify.

### Database
- Migration `2026_12_14_011_gdrive_backup` (Admin → Database Updates): new tables `device_gdrive_links` and `gdrive_connect_states`. Additive only; nothing existing changes.

### Unchanged
- Every existing `/api/v1/*`, `/api/v2/*`, store and portal route, field and error.

## [2.0.8] — 2026-12-02

### Added
- **Products made on geckox.net appear here too.** New Store API endpoint `PUT /api/store/v1/products/{code}`. A new code creates the product with this panel's defaults; an existing one only gets its name, description, version, download link and on-sale status. With `create_only`, an existing code is refused (`409 CONFLICT`), so the website never takes over another product. Logged as `product.created` / `product.updated` with `via: website`. No database update.

## [2.0.7] — 2026-12-02

### Added
- **Delete forever** on the Deleted tab of GeckoX orders and WooCommerce orders (per row, or tick several and use **Delete selected forever**), after a confirmation. The line's details are erased (order number, item, customer, note, key, license link) and it disappears from every list and from search; only the bare order/line reference stays (status `purged`) so the same order line can never issue a license again. Licenses are not touched. Super Admin only, logged as `admin.orders_purged`. No database update.

## [2.0.6] — 2026-12-02

### Added
- **Delete orders** (fake or test orders) on GeckoX orders and WooCommerce orders: a Delete button on each row, or tick several and use **Delete selected**. A reason is asked for and written to the security log (`admin.orders_deleted`). The line moves to a **Deleted** tab; it is kept as a record (status `deleted`, stored key wiped) so the same order line can never issue a license again. For a single order, a box also deletes its license and devices permanently. **Restore** (per row or Restore selected) on the Deleted tab puts a line back with the status it had (`admin.orders_restored` in the security log); a line whose license was deleted comes back as cancelled. Super Admin only (`records.delete`). No database update.

## [2.0.5] — 2026-12-02

### Changed
- **Open GeckoX Admin** shows in the sidebar as soon as "Show the one-click button" is ticked. If something is still missing, clicking it opens Settings → geckox.net Store and says exactly what to add (the geckox.net address, or an API key) instead of hiding the button.
- Website sign-in card has its own **geckox.net address** field (`store_site_url`, only the https:// site part is kept, changes go to the security log). The webhook URL's site is still used when it is empty.

## [2.0.4] — 2026-12-02

### Changed
- **Orders are kept apart by where they came from.** Sales now has two pages that never mix: **GeckoX orders** (`/admin/website-orders`, orders placed on the geckox.net website through the Store API) and **WooCommerce orders** (`/admin/shop`, orders from the WooCommerce shop). Each page has its own counts, search and pager, and links to the other. The old Shop orders page used to list both together.
- A license's page shows its GeckoX orders and its WooCommerce orders in separate cards. Search results label each order "GeckoX" or "WooCommerce". The geckox.net Store page links to the GeckoX orders.
- No database update: the orders already carry their source.

## [2.0.3] — 2026-12-01

### Added
- **Sign-in to geckox.net** (`GET /admin/to-website`): a "geckox.net admin" link at the top of the sidebar opens the website admin as the staff member with the same e-mail. Signed with the API key the website uses, 60-second window, one-time nonce, and a different signing prefix from the website-to-panel link, so neither link works the other way. Off by default (Settings → geckox.net Store → Website sign-in). Contract: `docs/store-api.md` §9.

### Changed
- Sidebar arranged and typeset like the geckox.net admin: Outfit font (self-hosted, replaces Poppins), 14px menu, spark-green group labels that fold, spark active pill, larger icons. Groups: Dashboard, **Catalog** (Products with its categories underneath, Plans), **Sales** (Reports, Licenses, Subscriptions, Trials, Shop orders), **Devices**, **People** (Customers, Admin users), **Settings** (folded unless open). Page addresses do not change.
- Easy to tell apart from the GeckoX Admin: an aqua **License Server** tag under the logo, an aqua strip along the top of the sidebar, aqua group labels and active pill, and browser tabs that start with "License Server ·". The link to the GeckoX Admin is drawn in that admin's spark green.

## [2.0.2] — 2026-12-01

### Added
- Licenses list: **Ends within** filter (1, 7, 30 or 90 days), soonest first, with a banner and a "Show all" link; the pager keeps the filter.
- Bell: new notice for licenses that **ended in the last 30 days**, opening the expired list.

### Changed
- Bell notices open only the licenses they count: "end within 7 days" → `/admin/licenses?ending=7`, "trials end within 24 hours" → `/admin/trials?ending=1` (they used to open the dashboard or the full list).
- Sidebar and browser theme colour use the deep green of the geckox.net admin (`#0A211F`); the unused Hind Siliguri font is gone from the Tailwind config.

## [2.0.1] — 2026-11-30

### Added
- **Website sign-in** (`GET /admin/sso`): staff open the panel from the geckox.net admin with one click. Signed with a Store API key, 60-second window, one-time nonce, same-e-mail admin only, two-step sign-in still required where it is on. Off by default (System → geckox.net Store → Website sign-in). Contract: `docs/store-api.md` §9.
- After two-step sign-in the admin lands on the page they were going to.

### Changed
- Webhook URL placeholder now shows the Laravel site's address (`https://geckox.net/api/license/webhook`).

## [2.0.0] — 2026-11-29

New dashboard design, geckox.net store connection, two-step sign-in. **API v1, v2 and the WooCommerce endpoint are unchanged**: no app, workbook, installation or plugin needs an update.

### Added
- **geckox.net Store API** (`/api/store/v1`): catalog, customer upsert by geckox.net account id, idempotent order delivery (device licenses, subscriptions, server trials, renewals), refunds/cancellations, customer-portal calls (license list with devices, new key, free a device slot). HMAC-signed requests with one-time nonces, per-key IP allow-list, rate limits. Contract: `docs/store-api.md`.
- **Webhooks to geckox.net**: license/subscription/device events for store customers are queued in `webhook_outbox`, signed, sent right after the request and retried by cron with back-off. Admin → System → **geckox.net Store** manages API keys, the webhook URL and secret, a test event and the delivery log.
- **Two-step sign-in** (TOTP authenticator app, QR code, 10 recovery codes, replay-safe). Optional per admin; Settings can require it for everyone.
- **Global search** in the top bar (press `/`): paste a full license key to open it, or search LIC numbers, last 4 key characters, customers, mobile, e-mail, order numbers, products, devices.
- **Notifications** bell: open reset requests, licenses ending within 7 days, trials ending within 24 hours, flagged subscriptions, security warnings, failed webhooks.
- **New** menu in the top bar (customer, device license, trial, subscription).
- Admin sign-in IP allow-list (Settings).
- Migration `2026_11_29_010_store_and_security.php`: `customers.external_ref`, `api_clients`, `api_nonces`, `webhook_outbox`, `admins.totp_*`, and indexes for the overview and store look-ups.

### Changed
- **New look**: deep-green sidebar, light canvas, stat cards with change vs. previous period and sparklines, coloured category tiles, area chart, multi-colour license mix, countdown pills, period picker (7 / 30 / 90 days, this month, this year, custom). Brand colours kept. Sign-in pages have their own two-column layout. Works on phones (slide-in menu).
- **Faster overview**: one aggregate query instead of a dozen counts; chart data grouped in the database; static assets cached for a year (versioned URLs) and compressed.
- Sign-in form is now CSRF-protected; the session cookie uses the `__Host-` prefix over HTTPS.
- Forms ignore a second click for a few seconds (no double-issued keys).
- Unexpected errors in the admin show a short page with a reference instead of a blank page.
- `Db::tx()` is re-entrant (nested transactions join the outer one).
- Backups now include plans, subscriptions, shop orders, API keys and the webhook log; restoring an older backup no longer empties tables it does not contain.

## [1.3.0] — 2026-11-19

Admin dashboard refactor: GeckoX branding, products grouped by category (now including Desktop Software and Android Apps), one product list everywhere, simpler customer workflow. **API v1 and v2 are unchanged** (no request, response or token changes).

### Added
- **Product categories.** Every product is *Excel-Based* (local/desktop, API v1), *Cloud Server* or *Self-Hosted* (API v2); a server product can be offered both ways. Migration `2026_11_19_008_product_categories.php` adds `products.hosting` and `licenses.hosting` (nullable) and fills them: Grocery & Super Shop Pro = both, other server products = self-hosted, existing Grocery licenses on the `platform` plan = cloud.
- **Desktop Software and Android App** categories next to Excel-Based. All three are device-based: activated per computer or phone through API v1 and sold as lifetime, fixed-period or trial licenses. Migration `2026_11_19_009_device_platforms.php` adds `products.platform` (`excel` / `desktop` / `android`; every existing device product becomes `excel`) and `products.download_url` (optional installer, APK or Play Store link, shown next to a new key so it can be sent with it). Menus: Products → Device-Based Products → Excel-Based / Desktop Software / Android Apps. Licenses has Excel / Desktop / Android tabs.
- **Click to copy**: license keys, trial and subscription keys, device replacement codes, temporary passwords, the shop secret, the public signing key and download links now copy to the clipboard when you click them or their Copy button (shows "Copied"). New file `public/assets/app.js` (same-origin script, allowed by the CSP; no inline script).
- `app/Catalog.php`: the single product source used by Customers, Licenses, Trials, Subscriptions, Plans and the menus.
- **Assign product** (Customers → customer → Assign product, or `/admin/customers/assign`): choose category → paid or trial → product/plan, on one screen. A new customer goes straight there after saving.
- **Delete products and plans** with a confirmation dialog. Allowed only while nothing uses them (a product with licenses, or a plan with licenses or payments, shows a disabled Delete and should be set to *Retired*). Deleting a product removes its unused plans. Logged in events and the security log.
- Subscription page: **Where it runs** (Cloud Server / Self-Hosted) for products offered both ways.
- Plans screen: a short "how plans work" explainer, plans grouped by product with category and license type, Cloud / Self-Hosted filters.

### Changed
- **New look**: light mint-and-green theme (soft mint background wash, white rounded cards, pill buttons, Poppins font self-hosted in `public/assets/fonts/`), colours taken from the GeckoX/Fresherz brand artwork: primary `#0F7A5E`, brand green `#1BAE70`, logo green `#14C783`, hover `#0C5E4A`, mint `#E3F7EC`. See `assets-src/tailwind.config.js` and the `gx-*` components in `assets-src/app.css`. Red is used only for Delete buttons and delete confirmations; warnings and errors use amber.
- **Navigation** in sections: Customers · Products (Device-Based → Excel-Based / Desktop Software / Android Apps, Server-Based → Cloud Server / Self-Hosted, All Products, Plans) · Licensing (Licenses, Subscriptions, Trials) · Devices & Activity · Reports · System.
- **Policy labels**: "Policy v1 / v2" is now *Local / Excel Policy*, *Desktop Software Policy*, *Android App Policy*, *Cloud Server Policy*, *Self-Hosted Policy* (or *Server Policy (Cloud + Self-Hosted)*), with "revision N" next to it. The number signed into tokens is unchanged.
- **Licenses** lists device-based paid licenses (Excel, Desktop, Android) with a Product column and product filter; **Subscriptions** and **Trials** have category tabs and the same product filter. New License now offers only device-based products (server products are issued from their plans), fixing the two different product lists.
- A server trial now runs for its **plan's trial days** (was the product default; same 14 days for the seeded plans). A plan with 0 trial days offers no trial.
- Product form: category first; server products show only what applies to them (limits live in Plans). Server product codes may use lowercase and `-` (as `geckox-jobwork`).
- Customer wording: "Pharmacy" → "Business" on screens and in CSV exports (database column unchanged). The licenses CSV gains a Category column and includes subscriptions' plans.
- Old links `/admin/licenses/new`, `/admin/trials/new`, `/admin/subscriptions/new` redirect to Assign product.

### Removed
- **Bulk Trials**: menu item, `/admin/trials/bulk`, `/admin/trials/batch-clean`, the batch filter and tools on Trials, `LicenseService::bulkTrials()` / `deleteUnusedBatch()`, and the placeholder-customer clean-up when moving a license. The `licenses.batch` column stays (old rows keep their value); nothing writes it any more.

## [1.2.0] — 2026-11-11

API v2 now serves a second product, **Grocery & Super Shop Pro** (`geckox-grocery`). **API v1 is unchanged** (the v1 regression suite passes); Jobwork tokens and plans are unchanged.

### Added
- Product **Grocery & Super Shop Pro** (`geckox-grocery`, key prefix `GSP`, server-installed) with plans Platform (internal, for GeckoX's own cloud), Starter, Business and Enterprise: migration `2026_11_11_007_grocery_product_and_plans.php`. Limits are placeholders to edit in **Plans**; no prices in code.
- `tests/MultiProductTest.php`: plan edits per product, usage counts per product, foreign-key error code, Grocery activation end to end.

### Fixed
- **Plans screen dropped other products' limits.** Saving any plan rebuilt its entitlements from Jobwork's three fields, so editing a Grocery plan would have erased its branch, product and business limits. The form now shows each product's own fields (Jobwork: work orders, users, buyers, print templates; Grocery: branches, users, products, businesses, offline POS) plus an **Other entitlements (JSON)** box for any key without a field. Keys are never dropped silently. Jobwork plans save exactly as before, in the same key order.
- **Usage counts were Jobwork-only.** `installationInfo` now stores any `usage_<name>` whole-number field (up to 20), so Grocery's branches, products and businesses show on the subscription screen. Jobwork's three counts keep their names.
- **Contract §4 error code.** A well-formed key for a different GeckoX product now returns `LICENSE_INVALID` (403, "This license key is for a different GeckoX product.") as the contract states, instead of `LICENSE_KEY_FORMAT`. Mistyped keys still return `LICENSE_KEY_FORMAT`. API v2 only; v1 is untouched.

## [1.1.0] — 2026-11-10

One licensing platform for all GeckoX products: adds an API for server-installed products (GeckoX Jobwork Pro first) next to the existing device API. **API v1 is unchanged**; existing PSEM workbooks need no update.

### Added
- **API v2** for installations (`/api/v2/…`): activate, refresh, deactivate, product version, signed update download. Reuses the v1 challenge nonce and the same ES256 signing keys; new token type `GX-LT2`; every request signed by the installation's own P-256 key over the whole body. Errors include `message_bn`. Contract: `docs/license-api-contract.md`.
- **Subscriptions**: plans per product (limits, modules, trial/grace/offline days, installations), an append-only subscription timeline, admin **Record payment**, **Extend to date**, **Refund**, **Change plan**, **Convert trial**. Every override needs a reason and is written to the event log.
- **Product form**: kind (device or server-installed, fixed after creation), minimum version, release notes link, renew/upgrade link (`{license_id}` placeholder), update file name; a 14-day trial option for server-installed products. Device products show the same trial options as before.
- **Plans** admin screen; **Subscriptions** list and detail screens (installations with domain, versions, usage counts, last seen; **Release**).
- **Abuse flag**: a license seen on more domains in 30 days than it allows is flagged for review. Nothing is blocked automatically.
- **Offline activation portal** at `/portal/offline-activation`: paste a request code and license key, download a `.gxl` license file. CSRF-protected and rate-limited.
- **Database migrations**: `database/migrations/`, `php bin/migrate.php [status]`, and **Database Updates** in the admin for hosts without SSH. The installer runs them after `schema.sql`.
- Product **GeckoX Jobwork Pro** (`geckox-jobwork`, key prefix `JWK`) with default plans Starter, Business and Enterprise (limits are placeholders to edit in **Plans**; no prices in code).
- `bin/keys.php promote <kid> --yes` and `retire <kid>` for signing-key rotation; `show` prints the trusted-keys line for app builds.
- Rate limits for v2 per IP and per license (`v2_rl_per_license_hour`, `portal_rl_per_hour`).
- Dev-only PHPUnit suite (`composer install` + `vendor/bin/phpunit`), including a v1 regression suite that passed on the code as received before any change. Not needed in production.

### Changed
- `public/assets/app.css` rebuilt (Tailwind 3.4, same config) to include the classes the new screens use. Nothing removed.
- `licenses.type` widened from VARCHAR(10) to VARCHAR(16) (fits `subscription`). Existing values are kept.
- `products`, `licenses` and `devices` gain nullable or defaulted columns (release info, plan, flag, installation domain/versions/usage). v1 does not read them.
- The active signing key can come from the `signing_kid_active` setting (set by `bin/keys.php promote`); without it, `config.php` `signing_kid` applies as before.

### Not included
- Payment webhooks (WooCommerce, PipraPay) and their `webhook_events` table.
- E-mail or SMS reminders.
