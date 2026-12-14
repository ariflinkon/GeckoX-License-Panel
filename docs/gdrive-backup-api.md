# Google Drive backup broker — contract (License Panel 2.1.0)

For device products (Excel workbooks first: **SamityX Pro**, product code `SAMITIPRO`) that back up to the customer's **own** Google Drive.

- The Google OAuth **client secret lives only on this server** (`config/config.php`). Apps never contain it.
- The server keeps the customer's Google **refresh token**, encrypted (AES-256-GCM), and hands the app a short-lived **access token** (about 1 hour) on request.
- The app uploads the backup file **directly** to Google Drive. No backup data passes through or is stored on this server.
- Scope: `https://www.googleapis.com/auth/drive.file` (plus `openid email` to show which Gmail is connected). The app can see and change **only files and folders it created itself**, never the rest of the customer's Drive.
- Every existing `/api/v1/*` and `/api/v2/*` route, field and error is unchanged. The routes below are new.

## 1. Flow

```
 Workbook (admin clicks "Connect Google Drive")
   1. POST /api/v1/backup/gdrive/init          (device-signed)  → connect_url, poll_code
   2. opens connect_url in the default browser
 Browser
   3. GET /portal/gdrive/connect?state=…       → 302 to Google consent (PKCE S256, offline, prompt=consent)
   4. customer picks their Gmail, allows Drive
   5. GET /portal/gdrive/callback?code=…&state=…  → server exchanges the code, stores the encrypted refresh token,
                                                  shows "Google Drive connected! / গুগল ড্রাইভ যুক্ত হয়েছে!"
 Workbook ("Verify connection", or poll every few seconds while the browser step is open)
   6. POST /api/v1/backup/gdrive/token  {poll_code}  → connected:true, email, access_token, folder_id
 Every backup
   7. POST /api/v1/backup/gdrive/token  {folder_id?} → access_token
   8. upload straight to https://www.googleapis.com/upload/drive/v3/files with "Authorization: Bearer <access_token>"
 Admin clicks "Disconnect"
   9. POST /api/v1/backup/gdrive/disconnect     → revoked at Google, token forgotten
```

## 2. Device signing (same scheme as `/api/v1/license/verify`)

1. `POST /api/v1/auth/challenge` body `{"product": "SAMITIPRO", "device_id": "<26-char device id>"}` → `{"ok": true, "nonce": "<43 chars>", "expires_at": …, "server_time": …}`. Nonces are single-use, valid 300 s.
2. The call itself: JSON body

| Field | Required | Value |
|---|---|---|
| `product` | yes | `SAMITIPRO` |
| `device_id` | yes | the device id (Crockford base32 of SHA-256 of the raw public key, 26 chars) |
| `nonce` | yes | from step 1 |
| `signature` | yes | base64url of raw `r‖s` (64 bytes), ES256 (P-256, SHA-256) over the **ASCII** string `PSEM-DEVICE-V1|<action>|<nonce>|<device_id>` |
| `app_version` | no | e.g. `1.13.0` |
| `fingerprint_hash` | no | ignored by these routes (accepted so the kit's `SignedCall` can be reused as is) |
| route-specific fields | no | see below |

| Route | `<action>` in the signed string |
|---|---|
| `POST /api/v1/backup/gdrive/init` | `gdrive_init` |
| `POST /api/v1/backup/gdrive/token` | `gdrive_token` |
| `POST /api/v1/backup/gdrive/disconnect` | `gdrive_disconnect` |

No license key is sent: the server finds the license from the device's **active slot** for that product (the device must be activated). A signature made for another action is refused (`SIGNATURE_INVALID`), and a nonce works once (`NONCE_INVALID`; get a new challenge and retry once, as `SignedCall` already does).

In the Excel kit this is `modLicense.SignedCall(action, path, extra)`; it is `Private` today, so the product needs a small public wrapper around it.

## 3. Endpoints

All responses are flat JSON objects (strings, numbers, booleans) plus `ok` and `request_id`. HTTPS is required (as for all v1 routes). Rate limit: 60 calls per hour per IP for the three routes together, and 20 `init` calls per hour per device.

### 3.1 `POST /api/v1/backup/gdrive/init`

Needs a usable license (not expired, suspended or revoked). Extra body fields: none.

```json
{"ok": true, "request_id": "…", "connect_url": "https://license.geckox.net/portal/gdrive/connect?state=<43 chars>",
 "poll_code": "<32 chars>", "expires_in": 600, "license_id": "LIC-8K2M4P7QXA"}
```

Open `connect_url` in the browser. It works **once** and for **10 minutes**. Keep `poll_code` to ask how the browser step went.

### 3.2 `POST /api/v1/backup/gdrive/token`

Needs a usable license. Optional body fields:

| Field | Meaning |
|---|---|
| `poll_code` | from `init`; while not connected, `reason` then tells how that connect attempt went |
| `folder_id` | the Drive folder id the app created/uses (`SamityX Pro Backups`). Stored if it looks like a Drive id (`[A-Za-z0-9_-]{10,128}`), otherwise ignored. Returned by later calls, so a reinstalled workbook finds its folder again |

Connected:

```json
{"ok": true, "request_id": "…", "connected": true, "email": "owner@gmail.com", "access_token": "ya29.…",
 "expires_in": 3599, "folder_id": "1AbC…", "scope": "https://www.googleapis.com/auth/drive.file openid …", "license_id": "LIC-…"}
```

`folder_id` is `""` until the app sends one. If the customer reconnects with a **different** Google account, the stored `folder_id` is cleared (that account cannot see the old folder).

Not connected (HTTP 200, not an error, so a "Verify" button can poll it):

```json
{"ok": true, "request_id": "…", "connected": false, "reason": "pending", "license_id": "LIC-…"}
```

| `reason` | Meaning |
|---|---|
| `not_connected` | never connected on this device (or it was connected under another license) |
| `revoked` | was connected; the customer disconnected, or Google said the access was removed |
| `pending` | (with `poll_code`) the browser step has not finished yet |
| `denied` | (with `poll_code`) the customer pressed Cancel on Google's screen |
| `scope_missing` | (with `poll_code`) the customer unticked the Google Drive permission |
| `expired` | (with `poll_code`) the connect link was not used within 10 minutes |
| `error` | (with `poll_code`) Google did not finish the connection; try again |

### 3.3 `POST /api/v1/backup/gdrive/disconnect`

Needs only the device signature (works even when the license has ended). Revokes the grant at Google (best effort) and deletes the stored refresh token. Safe to call when nothing is connected.

```json
{"ok": true, "request_id": "…", "disconnected": true, "google_revoked": true, "license_id": "LIC-…"}
```

## 4. Errors

Usual v1 envelope; these routes also add `message_bn`:

```json
{"ok": false, "error": {"code": "GDRIVE_REVOKED", "message": "…", "message_bn": "…"}, "request_id": "…", "server_time": 1797272337}
```

| Code (HTTP) | When | What the app does |
|---|---|---|
| `GDRIVE_NOT_CONFIGURED` (503) | the server has no Google keys yet, or its database update was not applied | hide/disable Google Drive backup, show the message |
| `GDRIVE_REVOKED` (409) | Google answered `invalid_grant` (the customer removed access in their Google account, or the token expired). The link is marked revoked; later `token` calls answer `connected:false, reason:"revoked"` | set Drive backup to "reconnect needed" |
| `GDRIVE_UNAVAILABLE` (502) | Google could not be reached or answered with an error | keep the setting, retry at the next login/open |
| `RATE_LIMITED` (429) | too many calls | retry later |
| `DEVICE_NOT_ACTIVE` (403), `LICENSE_EXPIRED` / `TRIAL_EXPIRED` / `LICENSE_SUSPENDED` / `LICENSE_REVOKED` (403), `SIGNATURE_INVALID` (403), `NONCE_INVALID` (403), `PRODUCT_INVALID` (400), `VALIDATION` (400) | same meaning as on `/api/v1/license/verify` | as for licensing |

## 5. Browser pages

`/portal/gdrive/connect` and `/portal/gdrive/callback` show a short page in English and Bengali for every outcome: connected (with the Gmail address), cancelled, Drive permission not given, link expired, link already used, link not valid, "please use the same browser", and "not available" when the server is not configured. The connect step sets a cookie (`gx_gdrive`, HttpOnly, SameSite=Lax, path `/portal/gdrive/`) that the callback checks, so the browser that started the connection must be the one that finishes it.

## 6. Server side

| Piece | Where |
|---|---|
| Routes | `app/Api.php` (3 new v1 routes), `app/Portal.php` (2 new portal routes) |
| Logic | `app/GDriveBroker.php`; device check `LicenseService::authenticateDevice()` (same checks as verify) |
| Tables | migration `2026_12_14_011_gdrive_backup`: `device_gdrive_links` (one row per product + device: `license_id`, `device_id`, `product_code`, `google_email`, `refresh_token_enc`, `scope`, `drive_folder_id`, `connected_at`, `last_token_at`, `revoked_at`, `revoked_reason`, `updated_at`) and `gdrive_connect_states` (one-time 10-minute attempts: HMAC hashes of the state and poll code, encrypted PKCE verifier, `result`, `expires_at`, `used_at`) |
| Config | `google_client_id`, `google_client_secret`, `google_redirect_uri` (empty = `app_url` + `/portal/gdrive/callback`), `gdrive_token_encryption_key` (64 hex; empty = derived from the pepper with HKDF). Changing the encryption key later means customers connect again (`token` then answers `reason: "revoked"`) |
| Logs | `api_log` (endpoint `gdrive_init` / `gdrive_token` / `gdrive_disconnect`, never a token); `events`: `gdrive.connect_started`, `gdrive.connected`, `gdrive.connect_cancelled`, `gdrive.connect_failed`, `gdrive.revoked_by_google`, `gdrive.disconnected` |
| Cron | `bin/cron.php` deletes connect attempts a day after they expired |

### 6.1 Turning it on (once)

1. Google Cloud Console → new project (e.g. "GeckoX Backup") → **APIs & Services → Library** → enable **Google Drive API**.
2. **OAuth consent screen**: External, app name "GeckoX Backup" (or the product name), support e-mail, logo, the `https://geckox.net` privacy policy and terms links; scopes `openid`, `.../auth/userinfo.email`, `.../auth/drive.file`. `drive.file` is a non-sensitive scope, so publishing the app to "In production" needs only brand verification, not a security assessment. While the app is in "Testing", only listed test users can connect and refresh tokens expire after 7 days.
3. **Credentials → Create credentials → OAuth client ID → Web application**. Authorised redirect URI: `https://license.geckox.net/portal/gdrive/callback` (exactly).
4. Put the client id and secret into `config/config.php` (see `config/config.example.php`), and optionally a `gdrive_token_encryption_key`.
5. Admin → System → **Database Updates** → Apply (`2026_12_14_011_gdrive_backup`).

### 6.2 Verifying

`php tests/gdrive_broker_check.php` (dev machine, PHP 8.2+ with pdo_sqlite, openssl, curl) builds a throw-away SQLite database from `schema.sql` and every migration, starts PHP's built-in server with Google replaced by a fake, activates a device over the real v1 API, and checks v1 still works plus every route and outcome above (44 checks). `tests/` is not reachable from the web (the site serves only `public/`, and the folder denies all requests).

On the live server after step 5, with no workbook yet:

- `curl -s -X POST https://license.geckox.net/api/v1/backup/gdrive/token -H 'Content-Type: application/json' -d '{}'` → `503 GDRIVE_NOT_CONFIGURED` while the Google keys or the database update are missing, `400 PRODUCT_INVALID` once both are in place (the route exists and answers in the usual envelope).
- `https://license.geckox.net/portal/gdrive/connect?state=x` in a browser → the bilingual "Link not valid" page (or "not available" until the keys are set).
- Then connect once from a SamityX Pro 1.13 workbook and check Admin → the license → events shows `gdrive.connected`.
