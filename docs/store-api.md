# geckox.net Store API (v1)

How the geckox.net website (customer accounts, checkout, customer portal) talks to the license panel at
`https://license.geckox.net`. Server-to-server only: the API secret must never reach a browser or an app.

```
customer pays on geckox.net ──► POST /api/store/v1/orders ──► panel creates customer + license(s)
                             ◄── { key, license_id, expires_at, … }   (store saves the key, e-mails it, shows it in the portal)

anything changes in the panel (activation, renewal, suspension, expiry…)
                             ──► POST <your webhook URL>  (signed event, retried until it gets a 2xx)
```

## 1. Setup (once)

1. Panel → **System → geckox.net Store API** → **Create API key**. Copy the key id (`gxk_…`) and the secret (`gxs_…`). The secret is shown once.
   Optionally restrict the key to the geckox.net server's IP address.
2. On the same page enter the **Webhook URL** of the website (HTTPS) and click **Create secret**. Copy the signing secret (`whsec_…`).
3. Store all three values in the website's server configuration (environment variables or `wp-config.php`), never in the database or in front-end code.
4. Set the panel cron job to run every 5 minutes (hPanel → Advanced → Cron Jobs): `/usr/bin/php /home/<user>/domains/geckox.net/public_html/license/bin/cron.php`. It retries webhooks and sends the expiry reminders (section 8.1).

## 2. Signing requests

Every request carries four headers:

| Header | Value |
|---|---|
| `X-GX-Key` | the key id, `gxk_…` |
| `X-GX-Timestamp` | current Unix time in seconds (must be within 5 minutes of the panel's clock) |
| `X-GX-Nonce` | 16–64 random characters `[A-Za-z0-9_-]`, new for every request (a nonce is accepted once) |
| `X-GX-Signature` | lowercase hex `HMAC-SHA256(secret, METHOD + "\n" + PATH_AND_QUERY + "\n" + TIMESTAMP + "\n" + NONCE + "\n" + hex(SHA-256(raw body)))` |

`PATH_AND_QUERY` is exactly what is sent, e.g. `/api/store/v1/licenses/LIC-AB12CD34EF?customer=1042`. For a GET the body is empty (`SHA-256("")`).
Send JSON with `Content-Type: application/json`.

```php
<?php
function gx_call(string $method, string $pathAndQuery, ?array $body = null): array
{
    $base   = 'https://license.geckox.net';
    $keyId  = getenv('GX_STORE_KEY_ID');
    $secret = getenv('GX_STORE_SECRET');
    $raw    = $body === null ? '' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $ts     = (string) time();
    $nonce  = bin2hex(random_bytes(16));
    $sig    = hash_hmac('sha256', strtoupper($method) . "\n" . $pathAndQuery . "\n" . $ts . "\n" . $nonce . "\n" . hash('sha256', $raw), $secret);

    $ch = curl_init($base . $pathAndQuery);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => strtoupper($method), CURLOPT_POSTFIELDS => $raw, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-GX-Key: $keyId", "X-GX-Timestamp: $ts", "X-GX-Nonce: $nonce", "X-GX-Signature: $sig"],
    ]);
    $res  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return ['http' => $code, 'body' => json_decode((string) $res, true)];
}
```

Every response is JSON: `{"ok": true, "request_id": "…", …}` or `{"ok": false, "error": {"code": "…", "message": "…"}, "request_id": "…"}`.

| HTTP | `error.code` | Meaning |
|---|---|---|
| 400 | `VALIDATION` | bad input; `message` says what |
| 401 | `UNAUTHORIZED`, `BAD_TIMESTAMP`, `REPLAY` | signature, clock or reused nonce |
| 403 | `FORBIDDEN`, `HTTPS_REQUIRED` | key not allowed from this IP / plain HTTP |
| 404 | `NOT_FOUND` | unknown customer, license or endpoint |
| 429 | `RATE_LIMITED`, `LIMIT_REACHED` | slow down / customer used their self-service quota |
| 500 | `SERVER_ERROR` | retry later with the same body (orders are idempotent) |
| 503 | `NOT_CONFIGURED` | the panel's database update has not been applied |

## 3. Customers

A geckox.net account is identified by its own id, `external_id` (`[A-Za-z0-9_.-]`, max 64), e.g. the WordPress user id.

**Linking to existing panel customers.** A new `external_id` is linked to a customer who already exists in the panel only by e-mail,
and only when you send `"email_verified": true`. Mobile numbers are never used for linking (anyone can type someone else's number).
Without a verified e-mail a new customer record is created.

**Name and business.** `name` is always the customer's **personal name** (the person), `business` the **business / company name**.
Never send the company in `name`: the panel's Licenses list shows `name` as the customer with the business under it. Empty
values are ignored (they never wipe what is stored). When no `business` is sent for a new customer, the name is copied there.

### `PUT /api/store/v1/customers/{external_id}`
Create or update. Call it on sign-up and when the profile changes. Every non-empty field you send replaces the stored one
(use it to correct names that were stored the wrong way round; see `customer.sync_requested` in section 8).

```json
{ "name": "Md Newaz Sharif", "business": "Sharif Pharmacy", "email": "newaz@example.com", "email_verified": true,
  "mobile": "01711000001", "district": "Dhaka", "address": "…" }
```
→ `{"ok":true,"customer":{"external_id":"1042","name":"…","business":"…","email":"…","mobile":"…","district":"…","created_at":1795990000}}`

### `GET /api/store/v1/customers/{external_id}`
Profile plus every license with its devices, for the portal's "My licenses" page. See *License object* below.

## 4. Catalog

### `GET /api/store/v1/catalog`
Active products with what can be sold. Use it to map website products to panel codes. `license_options` lists the usual
periods; `term_months` says that **any whole number of months** in that range is accepted (`term:8`, `term:18`…).

```json
{ "products": [
  { "code": "PSEM", "name": "Pharmacy Stock & Expiry Manager Pro", "kind": "device", "categories": ["excel"],
    "max_devices": 3, "license_options": ["lifetime","term:1","term:3","term:6","term:12","term:24","trial:1440","trial:4320","trial:10080"],
    "term_months": { "min": 1, "max": 120 } },
  { "code": "geckox-grocery", "name": "Grocery & Super Shop Pro", "kind": "subscription", "categories": ["cloud","self_hosted"], "hosting": "both",
    "plans": [ { "code": "starter", "name": "Starter", "billing_months": 12, "trial_days": 14, "max_installations": 1, "entitlements": { "max_branches": 1 } } ] }
] }
```

### `PUT /api/store/v1/products/{code}`
A product made on geckox.net is added here too (the website calls this when a software product is created or saved).
A new code creates the product with this panel's default trial lengths, devices and offline days. An existing code only gets
its `name`, `description`, `version`, `download_url` and `active` (on sale / retired) updated, so policies set in this panel
are never overwritten. With `"create_only": true` an existing code is refused with `409 CONFLICT` (the website then tries
another code).

```json
{ "category": "desktop", "name": "Shop POS Desk", "description": "Point of sale for small shops",
  "download_url": "https://…/pos.zip", "active": true, "create_only": true }
```

`category`: `excel`, `desktop`, `android` (device licenses, code `A-Z0-9`, 2–16) or `cloud`, `self_hosted` (subscriptions,
code `A-Za-z0-9-`, 2–16; `hosting` = `cloud` / `self_hosted` / `both`). The license-key prefix is made from the code.
Answer: `{ "created": true, "product": { "code": "SHOPPOSDESK", "name": "…", "status": "active", "kind": "device", "categories": ["desktop"] } }`.
New server products still need a plan in this panel before they can be sold.

## 5. Orders

### `POST /api/store/v1/orders`
Call when an order is **paid**. Each line is delivered once: sending the same `order.id` + `line_id` again returns the same result
(and, for 30 days, the same key), so it is safe to retry after a timeout.

```json
{
  "order":    { "id": "8812", "number": "GX-8812" },
  "customer": { "external_id": "1042", "name": "Md Newaz Sharif", "email": "newaz@example.com", "email_verified": true, "mobile": "01711000001" },
  "items": [
    { "line_id": "1", "product": "PSEM", "license": "term:12", "qty": 1, "name": "PSEM – 1 year" },
    { "line_id": "2", "product": "geckox-grocery", "plan": "starter", "months": 12, "hosting": "cloud" },
    { "line_id": "3", "product": "geckox-grocery", "plan": "business", "trial": true },
    { "line_id": "4", "renew": "LIC-AB12CD34EF", "months": 12 },
    { "line_id": "5", "product": "PSEM", "license": "term:8", "extend_existing": true },
    { "line_id": "6", "product": "PSEM", "license": "lifetime", "convert_trial": "LIC-TRIAL12345" }
  ]
}
```

| Item | Meaning |
|---|---|
| `product` + `license` | device product (Excel, Desktop, Android): `lifetime`, `term:N` (**any N from 1 to 120 months**, e.g. 3, 6, 8, 12, 24; starts at first activation), `trial:MINUTES` (must be enabled on the product) |
| `product` + `plan` (+ `months`, `hosting`) | subscription for a server product; `months` defaults to the plan's billing period; `hosting` = `cloud` / `self_hosted` for products offered both ways |
| `product` + `plan` + `"trial": true` | server trial with the plan's trial days |
| `product` + `plan` + `"trial": true` + `"start_now": true` | the same, but the trial starts with the order instead of at the first activation. For online tools the customer only opens in the browser (such as `geckox-tender`), which never activate an installation. `expires_at` is set in the answer |
| `renew` + `months` | extend a license the same customer already has: fixed-period any 1–120 months, added to the current end (or from today if it already ended, which also re-activates it); subscription any 1–60, default plan period |
| `change_plan` + `plan` | a bigger package in the middle of a paid term: `{"change_plan":"LIC-…","plan":"both-m"}` switches the plan of the customer's running subscription at once. No period is added and `expires_at` does not move; the website has charged the difference for the days that are left. Status `renewed`, same key |
| `product` + `license` + `"extend_existing": true` | **same package bought again**: `term:N` adds N months to the customer's newest running or ended fixed-period license of that product; `lifetime` turns that license into a lifetime one. Status `renewed`, same key. If they have none, a new license is issued as usual |
| `product` + `license: "renew:N"` | the same as `term:N` with `extend_existing` |
| `product` + `plan` + `"extend_existing": true` | subscription bought again: a period is added to their running subscription of that product (and its plan is switched if you sell a different plan). Status `renewed` |
| any new-license line + `"convert_trial": "LIC-…"` | **trial → paid upgrade**: if it is this customer's trial of the same product and not converted or revoked yet, that trial is upgraded: it becomes `converted`, its devices move to the new paid license (`converted_from_id` is set, it counts in the panel's Trial conversion report) and the line returns `issued` with the new key. Otherwise the field is ignored and the line issues normally. Device lines: `license` `lifetime` or `term:N`; server lines: `plan` (+ `months`) |
| `convert` + (`license` or `plan`) | the strict form: `{"convert":"LIC-TRIAL…","license":"term:12"}` fails with `error` instead of issuing normally when the trial cannot be upgraded |
| `qty` | 1–20; each unit becomes its own license (`line_id#1`, `line_id#2`, …) |

Response:

```json
{ "ok": true, "order": "8812", "customer": { "external_id": "1042", … },
  "items": [
    { "line_id": "1", "status": "issued", "action": "term:12", "key": "GXT-PHM-5WQR-WPSB-0F15-EB88-YKEP-ZVVW-553M", "license": { … } },
    { "line_id": "3", "status": "refused", "action": "trial", "message": "This customer has already used the free trial." },
    { "line_id": "4", "status": "renewed", "action": "renew:12", "license": { … } },
    { "line_id": "9", "status": "error", "code": "VALIDATION", "message": "Unknown or inactive plan …" }
  ] }
```

`status`: `issued` (new license, `key` included), `renewed` (existing license extended, keep using the old key), `refused` (trial already used),
`error` (nothing stored for that line; fix and resend). `action` says what was done: `lifetime`, `term:8`, `trial:1440`, `plan:starter`,
`renew:6`, `renew`, `upgrade:lifetime`, `convert:term:12`, `convert:lifetime`, `convert:starter`… **Store the key on your side when you receive it** (encrypted): the panel keeps only a hash,
and `key` comes back on retries for 30 days only.

### `GET /api/store/v1/orders/{order_id}`
What was delivered for an order, for reconciliation (a paid order on the website without a key, a webhook that never arrived):

```json
{ "ok": true, "order": "8812", "number": "GX-8812",
  "items": [ { "line_id": "1", "status": "issued", "action": "term:12", "key": "GXT-…", "license": { … } } ] }
```

`404 NOT_FOUND` means nothing was delivered for that order: send it again with `POST /orders` (safe to repeat, each line is delivered once).
`key` is there for 30 days after delivery; after that, if the customer lost it, use `reset-key` (section 6) to issue a new one.

### `POST /api/store/v1/orders/{order_id}/reverse`
Refund or cancellation: `{"status": "refunded"}` or `{"status": "cancelled"}`. New licenses from that order are suspended.
Renewals are never cut automatically; they are flagged in the panel's security log for a person to review.

## 6. Customer portal actions

All of these check that the license belongs to the customer.

| Call | Does |
|---|---|
| `GET /api/store/v1/licenses/{license_id}?customer={external_id}` | one license with devices |
| `POST /api/store/v1/licenses/{license_id}/reset-key` `{"customer":"1042"}` | issues a new key (old one stops at the app's next online check), returns `key`; max 3 per day |
| `POST /api/store/v1/licenses/{license_id}/devices/{device_id}/release` `{"customer":"1042"}` | frees a device slot so the customer can activate a new computer/phone; limited per 30 days (panel setting, default 2), answer includes `releases_left` |
| `POST /api/store/v1/licenses/{license_id}/devices` | a phone or desktop app of an online tool takes a slot (6.1) |
| `POST /api/store/v1/licenses/{license_id}/devices/{device_id}/sign-out` `{"customer":"1042"}` | the app signed out by itself: the slot is free again. Does not count toward the 30-day release limit, works on a stopped license, and is safe to repeat |

### 6.1 Apps of an online tool (from 2.4.0)

For subscriptions whose plan lists `platforms`, such as `geckox-sitelog`:

```json
{ "customer": "1042", "device_id": "7RS9P96GE8XPJVZ7XM5J8N13XB", "public_key": "base64url(X||Y), P-256",
  "platform": "android", "name": "Samsung A15", "app_version": "1.0.0" }
```

`platform` is `android`, `ios`, `windows` or `macos`. `device_id` must be the one made from `public_key` (base32 of its SHA-256, 26 characters).
The same device again keeps its slot, so a retry is safe. Answer: `{ "device": { "id": 31, "device_id": "…", "platform": "android", "status": "active" }, "license": { … } }`.

| Refusal | When |
|---|---|
| `403 PLATFORM_NOT_ALLOWED` | the platform is not in the plan's `platforms` |
| `403 DEVICE_LIMIT_REACHED` | `android` + `ios` have used `max_mobile_devices`, or `windows` + `macos` have used `max_desktop_devices`. With `active_devices`, `max_devices` and `limit`. `null` = unlimited, a missing key = none |
| `403 LICENSE_SUSPENDED`, `LICENSE_REVOKED`, `LICENSE_EXPIRED` | the license may take no devices (the extra days after a paid period still may) |
| `409 CONFLICT` | the key is active on another customer's license. The app makes one key per company |

`max_devices` in the license object does not apply to these apps.

## 7. License object

```json
{ "license_id": "LIC-AB12CD34EF", "product": "PSEM", "product_name": "…", "category": "excel",
  "type": "term", "period": "1 year", "status": "active", "key_hint": "553M",
  "max_devices": 3, "active_devices": 1, "created_at": 1795990000, "activated_at": 1795990100,
  "expires_at": 1827526100, "term_months": 12, "download_url": "https://…",
  "plan": { "code": "starter", "name": "Starter", "entitlements": { "max_branches": 1 } }, "grace_until": 1828130900, "hosting": "cloud",
  "devices": [ { "id": 31, "name": "DESKTOP-7QK", "app_version": "1.0.0", "status": "active", "registered_at": 1795990100, "last_seen_at": 1796000000, "platform": null } ] }
```

`type`: `lifetime`, `term`, `trial`, `subscription`. `status`: `active`, `suspended`, `revoked`, `expired`, `converted`.
`expires_at` is `null` for lifetime licenses and for fixed-period licenses not activated yet (the period starts at first activation).
`plan` and `hosting` only for subscriptions and server trials, `grace_until` only for subscriptions. `plan.entitlements` (2.4.0) is what the plan allows now.
`platform` of a device is set for apps of an online tool and `null` for everything else. Times are Unix seconds (UTC). The full key is never part of a license object.

## 8. Webhooks (panel → website)

The panel POSTs JSON to your webhook URL for customers that came from geckox.net:

```
X-GX-Event: license.status
X-GX-Delivery: evt_8x2k…            (unique; use it to ignore duplicates)
X-GX-Timestamp: 1795990000
X-GX-Signature: hex HMAC-SHA256(webhook secret, TIMESTAMP + "." + raw body)

{ "id": "evt_8x2k…", "type": "license.status", "created_at": 1795990000,
  "data": { "customer": { "external_id": "1042" }, "license": { …license object without devices… } } }
```

Verify the signature and that the timestamp is recent, then answer `2xx` quickly. Anything else is retried after
1 min, 5 min, 15 min, 1 h, 3 h, 6 h, 12 h and 24 h, then marked failed (visible in the panel, with a **Retry failed** button).

Event types: `license.created`, `trial.created`, `subscription.created`, `subscription.period_added`, `subscription.refunded`,
`subscription.plan_changed`, `license.status` (suspended / revoked / re-activated), `license.expired`, `trial.expired`, `trial.converted`,
`trial.extended`, `license.renewed`, `license.key_replaced`, `license.made_lifetime`, `license.policy_changed`, `license.moved`, `license.deleted`
(`license` is `null`), `device.activated`, `device.reactivated`, `device.deactivated`, `device.reset`, `installation.activated`,
`installation.deactivated`, `license.expiring`, `customer.sync_requested` (both below), and `ping` (the **Send test event** button).

The simplest correct handler re-reads the customer with `GET /customers/{external_id}` on any event and refreshes its cache.

```php
<?php
$raw = file_get_contents('php://input');
$ts  = $_SERVER['HTTP_X_GX_TIMESTAMP'] ?? '';
$sig = $_SERVER['HTTP_X_GX_SIGNATURE'] ?? '';
if (abs(time() - (int) $ts) > 300 || !hash_equals(hash_hmac('sha256', $ts . '.' . $raw, getenv('GX_WEBHOOK_SECRET')), $sig)) {
    http_response_code(401); exit;
}
$event = json_decode($raw, true);
// skip if $event['id'] was already processed, then update the portal for $event['data']['customer']['external_id']
http_response_code(204);
```

### 8.1 Expiry reminders: `license.expiring` and `license.expired`

The panel's cron (every 5 minutes) sends **`license.expiring`** to geckox.net for its customers when a fixed-period license or a
subscription's paid period ends in **14, 7, 3 or 1 days**, and when a trial ends in **3 or 1 days** (only for trials longer than that).
Only the nearest reminder is sent, **once per license + `expires_at` + `days_left`** (a renewal moves `expires_at`, so the reminders
start over). When a subscription's paid period has ended it sends **`license.expired`** with `days_left: 0` (fixed-period licenses
already send `license.expired`, and trials `trial.expired`, when they end). The days can be changed in **System → geckox.net Store API**.

```json
{ "id": "evt_…", "type": "license.expiring", "created_at": 1797463562,
  "data": {
    "customer": { "external_id": "1042" },
    "license":  { …license object without devices… },
    "days_left": 7, "expires_at": 1798068362, "kind": "term", "expired": false,
    "renew": { "action": "renew", "product": "PSEM", "plan": null, "months": 6,
               "order_item": { "renew": "LIC-AB12CD34EF", "months": 6 } } } }
```

| Field | Meaning |
|---|---|
| `days_left` | 14, 7, 3, 1 (or 0 for `license.expired`) |
| `kind` | `term` (fixed-period license), `subscription`, or `trial` |
| `grace_until` | subscriptions only: the software keeps working until then |
| `renew.order_item` | exactly the order item to send in `POST /orders` when the customer pays: `{"renew": "LIC-…", "months": N}` (N = what they bought last time; for a subscription the plan's billing months), or for a trial the upgrade `{"product": "…", "license": "lifetime", "convert_trial": "LIC-…"}` / `{"product": "…", "plan": "…", "convert_trial": "LIC-…"}`. The website applies its own price (a customer's locked renewal rate) before taking the payment |

### 8.2 `customer.sync_requested`

Sent when an admin presses **Ask geckox.net to resend** on **Customers → Check names** (customers whose name looks like the business
name, an e-mail or a placeholder). The website should send each profile again with `PUT /customers/{external_id}`, with the person's
name in `name` and the company in `business`:

```json
{ "type": "customer.sync_requested", "data": { "customers": [ { "external_id": "1042" }, { "external_id": "2001" } ], "reason": "…" } }
```

Up to 100 customers per event.

## 9. Staff sign-in from the website admin (optional)

Off by default. Turn it on in **System → geckox.net Store API → Website sign-in**.

The website sends the staff member's browser to:

```
GET /admin/sso?k=KEY_ID&e=EMAIL&to=PATH&t=TIMESTAMP&n=NONCE&s=SIGNATURE
s = hex HMAC-SHA256(API key secret, "sso\n" + e + "\n" + to + "\n" + t + "\n" + n)
```

- `e` is the lower-cased e-mail; the panel signs in the **active admin with the same e-mail** (no admin, no sign-in).
- `t` must be within 60 seconds of the panel clock; `n` (16–48 of `A-Za-z0-9_-`) can be used once.
- `to` is a page inside `/admin` (optionally with `?q=` for the search page); anything else opens the overview.
- Admins with two-step sign-in still type their code; the password is skipped because the website already signed the staff member in.
- Every accepted or refused link is written to the security log (`admin.sso_login`, `store.sso_*`).

### 9.1 The other way: from the panel to the website admin

Off by default. Turn on **Show the one-click "geckox.net admin" button here** on the same card, and the matching switch in the
website's License settings. The button sends the admin's browser to:

```
GET {website}/license-sso?k=KEY_ID&e=EMAIL&to=PATH&t=TIMESTAMP&n=NONCE&s=SIGNATURE
s = hex HMAC-SHA256(API key secret, "site-sso\n" + e + "\n" + to + "\n" + t + "\n" + n)
```

- `{website}` is the scheme and host of the webhook URL (HTTPS only); the key is the active key the website called with most recently.
- The website signs in the **staff account with the same e-mail** (customers and unknown e-mails are refused), within 60 seconds, once per nonce.
- `to` is a page inside the website admin (`/panel/...`); anything else opens the admin home.
- The `site-sso` prefix differs from `sso` above, so a link meant for one side never signs anyone in on the other.

## 10. Security notes

- HTTPS only; the panel refuses plain HTTP.
- Keys are stored by the panel only as HMAC hashes; the API secret and webhook secret are stored encrypted (AES-256-GCM).
- Revoke a leaked API key in the panel and create a new one; requests signed with the old key fail immediately.
  A revoked or never-used key can then be **deleted** for good (the deletion is written to the security log); a key in use must be revoked first.
- Rate limits: 3000 requests/hour per IP and 6000/hour per key; 20 bad signatures/hour per IP raise a critical security log entry.
