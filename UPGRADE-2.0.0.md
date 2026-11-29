# Upgrading license.geckox.net to 2.0.0

About 15 minutes. The APIs do not change: no app, workbook, installation or WooCommerce plugin needs an update.
The subdomain's folder (hPanel → File Manager → `domains/license.geckox.net/public_html`) holds the whole application;
its `.htaccess` sends every request to `public/`.

## Keep these (never delete or overwrite)

| Path | Why |
|---|---|
| `config/config.php` | database password and the **pepper** that hashes every license key |
| `storage/keys/signing-*.pem` | the **signing key**; its public half is built into every shipped app |
| `storage/backups/backup-*.json.enc` | daily encrypted database backups |

## Steps

1. **Back up** the database: hPanel → Databases → phpMyAdmin → `u612047205_geckox_db` → Export → Quick → Go.
   Download `config/config.php` and `storage/keys/` too (keep them offline, they are secrets).
2. **Remove the old code**: in the subdomain folder delete everything **except** `config/config.php`, `storage/keys/` and
   `storage/backups/backup-*.json.enc`. Also delete leftovers that should not be on a web server:
   the `u612047205_geckox_db.sql` dump, `config/config.php.bak-*`, `storage/backups/code-before-*`, `default.php`.
3. **Upload 2.0.0**: upload the release zip into the subdomain folder and *Extract* it there (or deploy the repository with
   hPanel → Advanced → **Git**; `config.php` and the keys are not in the repository, so they are never overwritten).
4. **Apply the database update**: sign in → System → **Database Updates** → **Apply** (`2026_11_29_010_store_and_security`).
   It only adds tables, nullable columns and indexes. The dashboard works before this step too; the geckox.net Store page,
   two-step sign-in and the faster indexes appear after it.
5. **Cron**: hPanel → Advanced → Cron Jobs, every 5 minutes:
   `/usr/bin/php /home/u612047205/domains/license.geckox.net/public_html/bin/cron.php`
   (hourly is enough until the geckox.net webhooks are in use).
6. **Check**: Overview loads with the new design; open a license; Settings → the public key is unchanged
   (`k20261104:…`); Admin → Activations shows new verifications coming in from apps.
7. **Recommended**: My account → **Two-step sign-in** → Set up. Then Settings → *Two-step sign-in required* = 1.
8. Force-refresh the browser once (Ctrl+F5).

Rollback: put the previous files back (the database changes are additive and can stay).

## If the Database Updates button cannot be used

`database/manual/2026_11_29_010_store_and_security.sql` is the same update as plain MySQL: phpMyAdmin → the database → SQL → paste → Go.
It also records the update in `schema_migrations`, so the panel does not offer it again.
