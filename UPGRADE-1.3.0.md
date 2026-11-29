# Upgrading the licensing dashboard to 1.3.0

About 10 minutes. Same layout as the 1.2.0 deploy (application folder outside the web root). The APIs do not change: no app, workbook or installation needs an update.

1. **Back up** the database (phpMyAdmin → Export) and the application folder. Keep `config/config.php` and `storage/keys/`.
2. **Upload into the application folder**, overwriting:
   - `app/Admin.php`, `app/AdminV2.php`, `app/View.php`, `app/LicenseService.php`, `app/Auth.php`, `app/Portal.php`, `app/bootstrap.php`
   - `app/Catalog.php` (new)
   - `database/migrations/2026_11_19_008_product_categories.php` and `2026_11_19_009_device_platforms.php` (new)
   - `public/assets/app.css`, the new `public/assets/app.js` (click-to-copy) and the new folder `public/assets/fonts/` (Poppins) → put both in the web root's `assets/` folder if `public/` is split from the application folder
   - optional: `assets-src/app.css`, `assets-src/tailwind.config.js`, `CHANGELOG.md`, `UPGRADE-1.3.0.md`
3. **Apply the database updates:** Super Admin → System → **Database Updates** → **Apply 2 update(s)**, or `php bin/migrate.php` over SSH. They add four nullable columns and set each product's category (existing device products become Excel-Based). The dashboard works before this step too (every device product counts as Excel-Based and every server product as Self-Hosted until then; Desktop and Android appear after it).
4. **Check:**
   - Products → **Server-Based Products → Cloud Server** lists Grocery & Super Shop Pro; **Self-Hosted** lists Grocery and Jobwork.
   - Open a product with **Edit** to change where it runs (Cloud only / Self-Hosted only / both).
   - Customers → open a customer → **Assign product** shows five categories: Excel-Based, Desktop Software, Android App, Cloud Server, Self-Hosted.
   - To add a desktop program or APK: Products → **Register product** → Desktop Software or Android App. Give it a code and key prefix (built into the app, like PSEM / PHM) and, optionally, its download link. The app uses API v1 exactly like the Excel workbooks do, with the same public signing key.
   - Bulk Trials is gone from the menu.
5. Force-refresh the browser once (Ctrl+F5) if the old colours still show.

Rollback: restore the backed-up `app/` files and `public/assets/app.css`. The migration only adds columns; it can stay.

## Rebuilding the stylesheet after changing a screen

From the application folder (Node.js needed, not on the server):

    npx tailwindcss@3.4 -c assets-src/tailwind.config.js -i assets-src/app.css -o public/assets/app.css --minify
