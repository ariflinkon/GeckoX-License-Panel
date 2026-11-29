# GeckoX License API — v2 contract (server-installed products)

**Status: BUILT (Phase 2, 2026-11-10); extended in 1.2.0 (2026-11-11) for Grocery & Super Shop Pro.** Licensing server 1.1.0, `geckox/license-client` 1.0.0, GeckoX Jobwork Pro 0.2.0.
Part A proposed this contract; the defaults in it were confirmed (one licensing platform for all GeckoX products, admin **Record payment**, plans and durations in §8.1). Where the build differs from the proposal, it is listed in [§11](#11-as-built-differences-from-the-part-a-proposal).
Written from the licensing server's actual code (`server.zip`, 2026-11-04), not from the Phase 0 proposal. Where the two differ, the server wins and the change is listed in [§10](#10-changes-from-the-phase-0-proposal).

First user: **GeckoX Jobwork Pro** (`geckox-jobwork`). Built so Invoxa and Factory OT Audit can adopt it later without changes.

---

## 1. Ground rules

1. **v1 does not change.** Every `/api/v1/*` route, field, error code, token claim and the device message format stay byte-for-byte as they are. PSEM (and anything else on v1) keeps working with no client update. A regression suite proves it (§9).
2. **v2 is additive.** New routes under `/api/v2/`, new tables, new nullable columns only. No column is renamed, dropped or retyped.
3. **Same server, same building blocks.** v2 reuses the server's existing pieces rather than adding parallel ones:

   | Building block | Existing (v1) | v2 |
   | --- | --- | --- |
   | Client authentication | Device P-256 key pair; server stores only the public key; single-use server nonce (`/api/v1/auth/challenge`) | Same. The *installation* holds the key pair. No shared secret anywhere. |
   | Token signing | ES256 JWS, `kid` header, key files in `storage/keys`, `bin/keys.php` | Same keys and signer. New `typ` so v1 and v2 tokens can never be confused. |
   | Error envelope | `{ok:false, error:{code, message, …}, request_id, server_time}` | Same envelope, plus `error.message_bn`. |
   | Input | Flat JSON object, scalars only, ≤ 2000 chars per value, ≤ 16 KB | Same rules (usage counters are flat fields). |
   | Timestamps | Unix seconds (BIGINT, UTC) | Same. |
   | Rate limiting, API log, events, security log | `rate_limits`, `api_log`, `events`, `security_log` | Same tables. |

---

## 2. Identity and authentication

- On first run the app generates a **P-256 key pair** for the installation. The private key never leaves the installation.
- **`installation_id`** = the existing `device_id` format: Crockford base32 of SHA-256 of the raw public key (`X‖Y`), first 26 characters. The server already derives and checks this (`Crypto::deviceIdFromKey`).
- Every authenticated v2 call:
  1. `POST /api/v1/auth/challenge` `{product, device_id: installation_id}` → `{nonce, expires_at, server_time}`. **Reused unchanged**: nonces are single-use, scoped to product + device, valid 300 s.
  2. The v2 request, with the nonce in the JSON body and these headers:

     | Header | Value |
     | --- | --- |
     | `X-GX-Installation` | `installation_id` |
     | `X-GX-Signature` | base64url of raw `r‖s` (64 bytes), ES256 over the message below |

     Message (UTF-8, `\n` separators):
     ```
     GX-INSTALL-V2
     <METHOD>
     <PATH>                      e.g. /api/v2/licenses/refresh (no base path, no query)
     <nonce>
     <lowercase hex SHA-256 of the raw request body>
     ```
     Unlike v1, the signature covers the whole body, so domain, versions and counters cannot be altered in transit even if TLS were intercepted. The `GX-INSTALL-V2` prefix means a v2 signature can never be replayed as a v1 one, or the other way round.
- **Replay and clock skew:** the server-issued single-use nonce already prevents replay without trusting the client's clock, so there is no ±300 s timestamp header (see §10).

---

## 3. Endpoints

All responses carry `request_id` and `server_time` (Unix seconds). HTTPS is required, as in v1.

### 3.1 `POST /api/v2/licenses/activate`

Auth: nonce + installation signature (§2) **and** the license key.

Request body:

| Field | Type | Notes |
| --- | --- | --- |
| `product` | string | `geckox-jobwork` (product code; see §8.1) |
| `license_key` | string | `GXT-JWK-…` (existing key format and checksum) |
| `installation_public_key` | string | base64url `X‖Y` (64 bytes), as `device_public_key` in v1 |
| `nonce` | string | from the challenge |
| `domain` | string | lowercase host, no scheme or port, e.g. `erp.rahmanknit.com` |
| `app_version` | string | e.g. `0.2.0` |
| `php_version` | string | e.g. `8.3.12` |
| `framework_version` | string | e.g. `13.40.0` |
| `usage_active_work_orders` | int | aggregate count only (Jobwork) |
| `usage_users` | int | aggregate count only |
| `usage_buyers` | int | aggregate count only (Jobwork) |
| `usage_<name>` | int | since 1.2.0: any product's aggregate count, up to 20 fields (Grocery sends `usage_branches`, `usage_products`, `usage_tenants`) |

Response 200:

```json
{
  "ok": true,
  "request_id": "…",
  "server_time": 1794470400,
  "token": "<JWS, see §5>",
  "license": {
    "license_id": "LIC-8K2M4P7QXA",
    "type": "subscription",
    "status": "active",
    "plan": "business",
    "trial_end": 0,
    "period_end": 1797062400,
    "grace_until": 1797667200,
    "max_installations": 1,
    "active_installations": 1
  },
  "latest_version": "0.2.0",
  "min_version": "0.1.0",
  "release_notes_url": "https://…",
  "renew_url": "https://shebafile.com/…?license=LIC-8K2M4P7QXA",
  "support": "01XXXXXXXXX support@…"
}
```

Activation rules: those of v1 `bindDevice` (row lock on the license, re-activating the same installation reuses its slot, limit = the license's `max_devices`), plus the installation's domain is recorded.

### 3.2 `POST /api/v2/licenses/refresh`

Auth: nonce + installation signature. Body: `product`, `nonce`, `domain`, `app_version`, `php_version`, `framework_version`, the three `usage_*` counters.

Response 200: same as activate, plus `download_url` (signed, valid 1 hour) **only** when the license is in trial, active or grace. Omitted otherwise.

Domain handling: if `domain` differs from the one recorded for this installation, the server updates it, logs a `installation.domain_changed` event, and raises the abuse flag (§7) if the license is now on more domains than it allows. It does not refuse.

### 3.3 `POST /api/v2/licenses/deactivate`

Auth: nonce + installation signature. Body: `product`, `nonce`, `reason` (≤ 190 chars).

Response 200: `{ok: true, deactivated: true, license_id, active_installations, max_installations}`. Frees the slot exactly like v1 `deactivate`.

### 3.4 `GET /api/v2/products/{code}/version`

No auth. Response 200: `{ok: true, product, latest_version, min_version, release_notes_url, server_time}`.

### 3.5 Offline activation (customer portal, not API)

For installations that cannot reach the server.

1. The app shows a **request code**: base64url of a JSON object `{v:2, product, installation_id, installation_public_key, domain, app_version, iat}` with an ES256 signature by the installation key appended (`<payload>.<signature>`).
2. On another device, the customer opens **`/portal/offline-activation`**, pastes the request code and their license key, and solves a rate limit (10/hour per IP, no CAPTCHA service needed).
3. The server checks the signature and the key, applies the same activation rules as §3.1, and returns a downloadable **`geckox-license-<license_id>.gxl`** file containing the token (§5).
4. The customer uploads the file in the app. Offline installations use `off` from the token; once they come online, the normal refresh takes over.

As built:

- Request code signature: ES256 by the installation key over `GX-OFFLINE-V2\n<payload base64url>`; the payload also carries `php_version`, `framework_version` and the three `usage_*` counters. Codes older than 7 days are refused.
- License file (`.gxl`, JSON): `{"format": "geckox-license-file", "v": 2, "token": "<JWS>", "license": {…as in §3.1…}, "server_time": 1794470400}`. The app trusts only the token inside it; the other fields are for display.
- The portal page is CSRF-protected and rate-limited per IP (`portal_rl_per_hour`, default 10).

---

## 4. Errors

Existing envelope, with `message_bn` added inside `error`:

```json
{"ok": false, "error": {"code": "DEVICE_LIMIT_REACHED", "message": "…", "message_bn": "…", "active_devices": 1, "max_devices": 1}, "request_id": "…", "server_time": 1794470400}
```

Codes reuse v1's names wherever the meaning is the same:

| Phase 0 name | v2 code (HTTP) | Source |
| --- | --- | --- |
| `invalid_key` | `LICENSE_INVALID` (403), `LICENSE_KEY_FORMAT` (400) | existing |
| `product_mismatch` | `PRODUCT_INVALID` (400) unknown product; `LICENSE_INVALID` (403) key for another product (1.1.0 returned `LICENSE_KEY_FORMAT` when the key prefix differed; fixed in 1.2.0) | existing |
| `activation_limit` | `DEVICE_LIMIT_REACHED` (403) | existing |
| `domain_mismatch` | — not an error; see §3.2 | — |
| `suspended` | `LICENSE_SUSPENDED` (403) | existing |
| `revoked` | `LICENSE_REVOKED` (403) | existing |
| `bad_signature` | `SIGNATURE_INVALID` (403) | existing |
| `clock_skew` | `NONCE_INVALID` (403): expired or reused nonce | existing |
| `rate_limited` | `RATE_LIMITED` (429) | existing |
| — | `INSTALLATION_NOT_ACTIVE` (403): refresh/deactivate from an unknown installation (v1 says `DEVICE_NOT_ACTIVE`) | **new** |
| — | `TRIAL_EXPIRED` (403), `TRIAL_CONVERTED` (403) | existing |
| — | `VALIDATION` (400), `HTTPS_REQUIRED` (403), `SERVER_ERROR` (500) | existing |

**Important for the client:** `LICENSE_SUSPENDED`, `LICENSE_REVOKED` and an expired subscription do **not** come back as errors on refresh. Refresh returns 200 with a fresh token whose `st` says so, so the app always has a current signed state to enforce read-only mode from. Only activation refuses suspended or revoked licenses outright.

---

## 5. Token v2

Compact JWS, signed by the server's existing signer and keys.

Header: `{"alg": "ES256", "typ": "GX-LT2", "kid": "<active kid>"}`

| Claim | Type | Meaning |
| --- | --- | --- |
| `ver` | int | `2` |
| `tid` | string | random token id |
| `iss` | string | `geckox-licensing` |
| `lic` | string | license public id, `LIC-…` |
| `prd` | string | product code, `geckox-jobwork` |
| `plan` | string | plan code, e.g. `business`. During a trial: the plan whose features the trial unlocks (the license's plan if set, otherwise the product's highest plan, `enterprise`); `st` = `trial` tells the two apart |
| `ent` | object | `max_active_work_orders`, `max_users`, `max_buyers` (int or null = unlimited), `modules` (string[]), `custom_print_templates` (bool), `max_installations` (int) |
| `st` | string | `trial` \| `active` \| `suspended` \| `revoked` — never `grace` or `expired` |
| `trial_end` | int | Unix seconds, 0 if not a trial |
| `period_end` | int | end of the paid period, 0 during a trial |
| `grace_until` | int | `period_end` + plan grace days, 0 during a trial |
| `inst` | string | `installation_id` the token is bound to |
| `dom` | string | domain the token is bound to |
| `iat` | int | issued at (server clock) |
| `chk` | int | next check due (Unix seconds) |
| `off` | int | offline tolerance in **days** |

No customer name, company name or other personal data in v2 tokens (v1 tokens carry `cust` and `phm`; v2 deliberately does not).

The app ships trusted public keys by `kid` as `kid:base64url(X‖Y)`, the same format `bin/keys.php show` already prints.

---

## 6. Client state rules (unchanged from Phase 0)

First match wins:

1. No stored token → `unactivated`.
2. Signature, `typ`, `prd` or `inst` check fails → discard; fall back to the last valid token; none → `unactivated`.
3. Current domain ≠ `dom` → read-only until a refresh succeeds.
4. Clock more than 5 minutes behind the latest `iat`/`server_time` seen → `unreachable`, read-only until a refresh succeeds.
5. `st` is `revoked` or `suspended` → that state.
6. Now > last successful refresh + `off` days → expired behaviour, "Connect to the internet and click Sync License".
7. `st` is `trial` and now ≤ `trial_end` → `trial`.
8. Now ≤ `period_end` → `active`; now ≤ `grace_until` → `grace`; otherwise `expired`.

Full access: trial, active, grace. Read-only (view, print, export, backup stay on): expired, suspended, revoked, rules 3/4. Setup wizard only: unactivated.

As built, two cases resolve differently from the table above (see §11): a stored token whose `inst` is not this installation → `unreachable` with reason `installation_changed` (read-only, data visible) instead of `unactivated`; a refresh answered `INSTALLATION_NOT_ACTIVE` → `unreachable` with reason `released`. Both boundaries in rules 6–8 are inclusive.

---

## 7. Server data model additions

There was no migration system; `schema.sql` is re-run with `CREATE TABLE IF NOT EXISTS`. Phase 2 adds a small one (`app/Migrator.php`): numbered `.sql` or `.php` files in `database/migrations/`, a `schema_migrations` table the runner creates itself, `php bin/migrate.php [status]`, and an admin **Database Updates** page (Super Admin) for hosts without SSH. The installer applies them after `schema.sql`.

As built:

| File (`2026_11_10_…`) | Change | Risk to v1 |
| --- | --- | --- |
| `001_products_release_info.sql` | `products`: add `min_version`, `release_notes_url`, `renew_url_template` (`{license_id}` placeholder), `download_path`, `kind` (`device` default \| `installation`) | none: v1 never reads them |
| `002_plans.sql` | new `plans` table: product_id, code, name, billing_months, entitlements (JSON text), trial_days, grace_days, offline_days, max_installations, status, sort, timestamps; unique (product_id, code) | none |
| `003_licenses_plan_and_flag.php` | `licenses`: add `plan_id` NULL, `flagged_at` (0 = not flagged), `flag_reason` NULL; **widen `type` from VARCHAR(10) to VARCHAR(16)** so it fits `subscription` | none: widening keeps every value; v1 checks `type` only for `trial` |
| `004_subscriptions.sql` | new `subscriptions` table (append-only timeline): license_id, plan_id, period_start, period_end, grace_until, status (`active` \| `refunded`), source, source_ref, reason, created_by, created_at | none |
| `005_devices_installation_info.sql` | `devices`: add `domain`, `php_version`, `framework_version`, `usage_json`, `api_version` (default 1); index (license_id, domain) | none: v1 never reads them |
| `006_jobwork_product_and_plans.php` | product `geckox-jobwork` and its three plans; settings `v2_check_hours` 24, `v2_rl_per_license_hour` 60, `portal_rl_per_hour` 10 | data only, skipped if already present |

Not built in Phase 2: `webhook_events` (deferred with the payment webhooks). Key-rotation settings (`signing_kid_active`, `signing_kids_retired`) are written by `bin/keys.php` when used, not by a migration; when absent, `config.php` `signing_kid` applies as before.

Signing keys stay as PEM files in `storage/keys` (as today) rather than moving into the database: this server has no Laravel `APP_KEY` to encrypt them with, and moving them would put the v1 signer at risk. Rotation is added on top of the existing files (§8.3).

---

## 8. Server behaviour additions

### 8.1 Product and plans
- New product row: code `geckox-jobwork`, key prefix `JWK`, kind `installation`, version 0.2.0, trial length 14 days.
- Seeded plans, editable in admin (**Plans**), values are **defaults to replace**:

  | Plan | Active WOs | Users | Buyers | Installations |
  | --- | --- | --- | --- | --- |
  | `starter` | 25 | 3 | 10 | 1 |
  | `business` | 150 | 10 | 50 | 1 |
  | `enterprise` | unlimited | 25 | unlimited | 3 |

  Trial 14 days (full features, one per business, using the existing mobile/e-mail eligibility check); grace 7 days; offline tolerance 14 days. No prices anywhere in code.

### 8.2 Subscriptions
- A subscription license's current period is the latest `subscriptions` row with status `active`.
- **Payment success** (admin **Record payment**; webhooks later): appends a row extending from `max(now, current period_end)` by the plan's billing months; `grace_until = period_end + grace_days`.
- **Payment failure:** no change (the period simply runs out).
- **Refund:** marks the row `refunded`; if no paid time remains, license status → `revoked`.
- **Extend to date** (admin override with reason) and **Change plan** are recorded in the same timeline.
- **Suspend / revoke / restore:** the existing `setStatus` admin action, which already requires a reason and writes `events`.
- **Trial → subscription:** a subscription variant of the existing `convertTrial` (installations move, as devices do today).

### 8.3 Key rotation (`bin/keys.php`)
Existing `show` and `new <kid>` unchanged. Added: `promote <kid>` (becomes the signer, stored in settings), `retire <kid>` (never signs again; listed as retired so app builds drop it). Promoting requires the kid to be in at least one released app build first; `promote` refuses without `--yes`. `show` lists every non-retired key as the trusted-keys line for app builds.

### 8.4 Admin screens
New **Subscriptions** (list, new, detail) and **Plans** screens. The detail screen shows plan, timeline, installations with domain/versions/usage/last seen, **Record payment**, **Extend to date**, **Refund**, **Change plan**, **Convert trial**, **Clear flag** (every override needs a reason, written to `events`). Installation **Release** uses the existing device deactivate action.

### 8.5 Abuse flag
Raised (`licenses.flagged_at`) when one license is seen on more distinct domains in 30 days than `max_installations`. Flag only; nothing is blocked automatically.

---

## 9. Compatibility guarantees and tests

- A v1 regression suite (PHPUnit, dev-only, never deployed) drives the full PSEM device flow — challenge, activate, verify, refresh, status, deactivate, limit, replay, wrong-action signature, reset request and replace — against the real router. It passes on the code as received **before** any change, and must pass unchanged after.
- v1 token claims are snapshot-tested.
- Production stays dependency-free: Composer is used for tests only.

---

## 10. Changes from the Phase 0 proposal

| Phase 0 proposed | v2 contract | Why |
| --- | --- | --- |
| Ed25519 tokens via sodium | **ES256** via OpenSSL | The server already signs ES256 with `kid` rotation; one scheme, one key set. |
| HMAC with an installation secret issued at activation | **Installation P-256 key pair**, challenge–response | The server already does this for devices. The server stores only a public key, so a server database leak exposes no secret. |
| `X-GX-Timestamp` + ±300 s skew + client nonce table | **Server-issued single-use nonce** | Already exists; prevents replay without trusting the client clock. |
| `/api/v1/licenses/*` | `/api/v2/licenses/*` | `/api/v1/license/*` (singular) is taken; a near-identical v1 path would be confusing. |
| ISO 8601 dates in token | Unix seconds | Matches the server and the v1 token. |
| `{ok:false, code, message_en, message_bn}` | `{ok:false, error:{code, message, message_bn}}` | Existing envelope. |
| Lowercase error codes | Existing uppercase codes | Existing clients already parse them. |
| `installation_uuid` (random UUID) | `installation_id` derived from the public key | Matches `device_id`; cannot be forged without the private key. |
| `installation_secret` in activation response | removed | No shared secret exists in this design. |
| `signing_keys` DB table, keys encrypted with APP_KEY | PEM files + rotation in settings | No APP_KEY on this server; avoids touching the v1 signer. |
| `domain_mismatch` error | Recorded + abuse flag, not refused | Moving a site is legitimate; the client still enforces rule 3 until a refresh succeeds. |

---

## 11. As-built differences from the Part A proposal

| Proposed | Built | Why |
| --- | --- | --- |
| Migrations 001–008 incl. `webhook_events` | Six migrations (§7); no `webhook_events` | Payment webhooks were deferred; admin **Record payment** covers Phase 2. |
| `type` gains `subscription` with no schema change | `type` widened to VARCHAR(16) | The column was VARCHAR(10); `subscription` is 12 characters. |
| `plan` claim is `trial` during a trial | The plan the trial unlocks; `st` = `trial` | The app needs the real entitlements during the trial; `st` already says it is a trial. |
| Unknown installation on refresh/deactivate → (unspecified client state) | `INSTALLATION_NOT_ACTIVE` → client state `unreachable` / `released`, read-only | The customer or support released it; data stays visible and the admin can activate again. |
| Token for another installation (rule 2) → `unactivated` | `unreachable` / `installation_changed`, read-only | A copied database must not hide the customer's data behind the setup screen. |
| Deactivate response | Adds `active_installations`, `max_installations` | So the app can show what is free after a move. |

---

## 12. 1.2.0 additions (2026-11-11)

| Change | Detail |
| --- | --- |
| Second v2 product | `geckox-grocery` (Grocery & Super Shop Pro), migration `007`. Entitlements: `max_branches`, `max_users`, `max_products`, `max_tenants` (1 = one business; null = GeckoX cloud), `modules`, `offline_pos`. |
| Plans screen | Product-specific fields plus an "Other entitlements (JSON)" box; unknown keys are kept. |
| Usage counts | Any `usage_<name>` integer field is stored. |
| Foreign-product key | `LICENSE_INVALID` (403), as §4 always said. |
