# GeckoX License Panel

License server and admin dashboard for GeckoX Technology products: Excel workbooks, desktop software and Android apps
(activated per device, API v1) and server products sold as subscriptions (Cloud Server / Self-Hosted, API v2).
Live at **https://license.geckox.net**.

- Plain PHP 8.2+, MySQL/MariaDB (SQLite for local tests), no Composer packages at runtime. Runs on Hostinger shared hosting.
- Admin dashboard: customers, products, plans, orders, licenses, trials, subscriptions, reports (trials, licenses, subscriptions,
  trial conversions, with CSV), devices, reset requests, activation and verification logs, security log, admin users with roles,
  two-step sign-in, global search.
- APIs: device licensing (`/api/v1`, see `docs/license-api-contract.md`), server installations (`/api/v2`), the **geckox.net store**
  (`/api/store/v1`, see `docs/store-api.md`; orders, renewals, trial upgrades, app devices of online tools and expiry-reminder webhooks) and the
  **Google Drive backup broker** for workbooks (`/api/v1/backup/gdrive/*`, see `docs/gdrive-backup-api.md`).
  The panel sells only through geckox.net; the old WooCommerce connection was removed in 2.2.0.

## Layout

| Path | What |
|---|---|
| `.htaccess` | site root → `public/` (the subdomain's document root is the repository root) |
| `public/` | `index.php` (single entry point), `assets/` (CSS, JS, fonts) |
| `app/` | application code (`View.php` layout and components, `Admin*.php` screens, `Store.php` store API, …) |
| `database/` | `schema.sql` for a fresh install, `migrations/` for updates (applied from Admin → Database Updates) |
| `tests/` | dev-only checks, not reachable from the web (`php tests/store_check.php`, `php tests/gdrive_broker_check.php`, `php tests/sitelog_check.php`, `php tests/rent_check.php`, `php tests/jewel_check.php`, `php tests/migrations_check.php`) |
| `bin/` | `install.php`, `migrate.php`, `cron.php`, `keys.php`, `restore.php` (CLI) |
| `config/` | `config.php` (**server only, never committed**: DB password and the pepper) |
| `storage/` | `keys/` signing key (**server only, never committed**), `backups/`, `logs/` |

> `config/config.php` and `storage/keys/` must survive every deploy. Losing the pepper or the signing key invalidates every license already issued.

## Changing the look

Styles are Tailwind 3.4 utilities plus the `gx-*` components in `assets-src/app.css`. After editing PHP views or the CSS source:

    npx tailwindcss@3.4.17 -c assets-src/tailwind.config.js -i assets-src/app.css -o public/assets/app.css --minify

Commit the rebuilt `public/assets/app.css` (the server has no Node.js).

## Deploying

See `UPGRADE-2.0.0.md`.
