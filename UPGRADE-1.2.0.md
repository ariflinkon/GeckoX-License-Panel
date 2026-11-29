# Upgrading the licensing dashboard to 1.2.0

About 10 minutes. Same layout as the 1.1.0 deploy (application folder outside the web root).

1. **Back up** the database (phpMyAdmin → Export) and the application folder, exactly as in `DASHBOARD-DEPLOY.md` §1. Keep `config/config.php` and `storage/keys/`.
2. **Upload into the application folder**, overwriting:
   - `app/AdminV2.php`
   - `app/LicenseV2.php`
   - `database/migrations/2026_11_11_007_grocery_product_and_plans.php` (new)
   - optional: `CHANGELOG.md`, `docs/license-api-contract.md`, `UPGRADE-1.2.0.md`
   Nothing changes in `public/`, `config/` or `storage/`.
3. **Apply the database update:** Super Admin → **Database Updates** → **Apply 1 update(s)**, or `php bin/migrate.php` over SSH. It adds Grocery & Super Shop Pro and its four plans.
4. **Check:** Admin → **Plans** lists the Grocery plans with branches, users, products and businesses; edit one and its fields are product-specific.
5. **For each Grocery & Super Shop Pro installation**, run `php bin/keys.php show` and give the trusted-keys line to the shop's `.env` as `GECOX_LICENSE_TRUSTED_KEYS`.

Rollback: restore the backed-up `app/AdminV2.php` and `app/LicenseV2.php`. The migration only inserts rows; it can stay.
