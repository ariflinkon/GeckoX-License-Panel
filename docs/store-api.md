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

1. Panel → **Settings → geckox.net Store** → **Create API key**. Copy the key id (`gxk_…`) and the secret (`gxs_…`). The secret is shown once.
   Optionally restrict the key to the geckox.net server's IP address.
2. On the same page enter the **Webhook URL** of the website (HTTPS) and click **Create secret**. Copy the signing secret (`whsec_…`).
3. Store all three values in the website's server configuration (environment variables or `wp-config.php`), never in the database or in front-end code.
4. Set the panel cron job to run every 5 minutes (hPanel → Advanced → Cron Jobs): `/usr/bin/php /home/<user>/domains/geckox.net/public_html/license/bin/cron.php`. It retries webhooks.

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

### `PUT /api/store/v1/customers/{external_id}`
Create or update. Call it on sign-up and when the profile changes.

```json
{ "name": "Md Newaz Sharif", "business": "Sharif Pharmacy", "email": "newaz@example.com", "email_verified": true,
  "mobile": "01711000001", "district": "Dhaka", "address": "…" }
```
→ `{"ok":true,"customer":{"external_id":"1042","name":"…","business":"…","email":"…","mobile":"…","district":"…","created_at":1795990000}}`

### `GET /api/store/v1/customers/{external_id}`
Profile plus every license with its devices, for the portal's "My licenses" page. See *License object* below.

## 4. Catalog

### `GET /api/store/v1/catalog`
Active products with what can be sold. Use it to map WooCommerce/website products to panel codes.

```json
{ "products": [
  { "code": "PSEM", "name": "Pharmacy Stock & Expiry Manager Pro", "kind": "device", "categories": ["excel"],
    "max_devices": 3, "license_options": ["lifetime","term:1","term:3","term:6","term:12","term:24","trial:1440","trial:4320","trial:10080"] },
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
    { "line_id": "4", "renew": "LIC-AB12CD34EF", "months": 12 }
  ]
}
```

| Item | Meaning |
|---|---|
| `product` + `license` | device product (Excel, Desktop, Android): `lifetime`, `term:N` (N = 1, 3, 6, 12, 24 months, starts at first activation), `trial:MINUTES` (must be enabled on the product) |
| `product` + `plan` (+ `months`, `hosting`) | subscription for a server product; `months` defaults to the plan's billing period; `hosting` = `cloud` / `self_hosted` for products offered both ways |
| `product` + `plan` + `"trial": true` | server trial with the plan's trial days |
| `renew` + `months` | extend a license the same customer already has (fixed-period: `months` from the list above; subscription: any 1–60, default plan period) |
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
`error` (nothing stored for that line; fix and resend). **Store the key on your side when you receive it** (encrypted): the panel keeps only a hash,
and `key` comes back on retries for 30 days only.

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

## 7. License object

```json
{ "license_id": "LIC-AB12CD34EF", "product": "PSEM", "product_name": "…", "category": "excel",
  "type": "term", "period": "1 year", "status": "active", "key_hint": "553M",
  "max_devices": 3, "active_devices": 1, "created_at": 1795990000, "activated_at": 1795990100,
  "expires_at": 1827526100, "term_months": 12, "download_url": "https://…",
  "plan": { "code": "starter", "name": "Starter" }, "grace_until": 1828130900, "hosting": "cloud",
  "devices": [ { "id": 31, "name": "DESKTOP-7QK", "app_version": "1.0.0", "status": "active", "registered_at": 1795990100, "last_seen_at": 1796000000 } ] }
```

`type`: `lifetime`, `term`, `trial`, `subscription`. `status`: `active`, `suspended`, `revoked`, `expired`, `converted`.
`expires_at` is `null` for lifetime licenses and for fixed-period licenses not activated yet (the period starts at first activation).
`plan`, `grace_until`, `hosting` only for subscriptions. Times are Unix seconds (UTC). The full key is never part of a license object.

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
`installation.deactivated`, and `ping` (the **Send test event** button).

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

## 9. Staff sign-in from the website admin (optional)

Off by default. Turn it on in **Settings → geckox.net Store → Website sign-in**.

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
- Rate limits: 3000 requests/hour per IP and 6000/hour per key; 20 bad signatures/hour per IP raise a critical security log entry.
