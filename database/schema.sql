-- GeckoX Technology License Platform - database schema (MySQL 8 / MariaDB 10.6+, InnoDB, utf8mb4)
-- All timestamps are UTC, stored as BIGINT Unix seconds (unambiguous across servers and clients).
-- The installer (bin/install.php) runs this file. A SQLite variant is generated from it for the test suite.

CREATE TABLE IF NOT EXISTS settings (
  name VARCHAR(64) PRIMARY KEY,
  value TEXT NOT NULL,
  updated_at BIGINT NOT NULL
);

CREATE TABLE IF NOT EXISTS admins (
  id INTEGER PRIMARY KEY AUTO_INCREMENT,
  email VARCHAR(190) NOT NULL UNIQUE,
  name VARCHAR(120) NOT NULL,
  role VARCHAR(20) NOT NULL,                     -- super_admin | license_manager | support_agent | read_only
  password_hash VARCHAR(255) NOT NULL,           -- Argon2id
  status VARCHAR(12) NOT NULL DEFAULT 'active',  -- active | disabled
  failed_logins INT NOT NULL DEFAULT 0,
  locked_until BIGINT NOT NULL DEFAULT 0,
  reset_token_hash VARCHAR(64) NULL,
  reset_expires BIGINT NOT NULL DEFAULT 0,
  last_login_at BIGINT NOT NULL DEFAULT 0,
  created_at BIGINT NOT NULL,
  updated_at BIGINT NOT NULL
);

CREATE TABLE IF NOT EXISTS products (
  id INTEGER PRIMARY KEY AUTO_INCREMENT,
  code VARCHAR(16) NOT NULL UNIQUE,              -- e.g. PSEM
  key_prefix VARCHAR(8) NOT NULL,                -- e.g. PHM (license key: GXT-PHM-....)
  name VARCHAR(160) NOT NULL,
  description TEXT NULL,
  version VARCHAR(20) NOT NULL DEFAULT '1.0.0',
  status VARCHAR(12) NOT NULL DEFAULT 'active',
  default_max_devices INT NOT NULL DEFAULT 3,
  default_offline_days INT NOT NULL DEFAULT 30,
  trial_options VARCHAR(64) NOT NULL DEFAULT '1440,4320,10080',   -- minutes: 24h, 72h, 7d
  trial_default_minutes INT NOT NULL DEFAULT 1440,
  trial_max_devices INT NOT NULL DEFAULT 1,
  update_entitlement_months INT NOT NULL DEFAULT 12,
  policy_version INT NOT NULL DEFAULT 1,
  created_at BIGINT NOT NULL,
  updated_at BIGINT NOT NULL
);

CREATE TABLE IF NOT EXISTS customers (
  id INTEGER PRIMARY KEY AUTO_INCREMENT,
  name VARCHAR(160) NOT NULL,
  pharmacy_name VARCHAR(190) NOT NULL,
  mobile VARCHAR(32) NULL,
  mobile_norm VARCHAR(32) NULL,
  email VARCHAR(190) NULL,
  email_norm VARCHAR(190) NULL,
  address TEXT NULL,
  district VARCHAR(80) NULL,
  purchase_ref VARCHAR(120) NULL,
  notes TEXT NULL,
  created_by INT NULL,
  created_at BIGINT NOT NULL,
  updated_at BIGINT NOT NULL
);
CREATE INDEX idx_customers_mobile ON customers (mobile_norm);
CREATE INDEX idx_customers_email ON customers (email_norm);

CREATE TABLE IF NOT EXISTS licenses (
  id INTEGER PRIMARY KEY AUTO_INCREMENT,
  public_id VARCHAR(24) NOT NULL UNIQUE,         -- LIC-xxxx (shown to admins and in tokens)
  key_hash CHAR(64) NOT NULL UNIQUE,             -- HMAC-SHA256(pepper, normalised key); plaintext never stored
  key_hint VARCHAR(16) NOT NULL,                 -- last 4 characters for support look-ups
  customer_id INT NOT NULL,
  product_id INT NOT NULL,
  type VARCHAR(10) NOT NULL,                     -- lifetime | term (fixed period) | trial
  status VARCHAR(12) NOT NULL,                   -- active | suspended | revoked | expired | converted
  max_devices INT NOT NULL,
  offline_days INT NOT NULL,
  policy_version INT NOT NULL,
  update_until BIGINT NOT NULL DEFAULT 0,
  trial_minutes INT NOT NULL DEFAULT 0,
  trial_started_at BIGINT NOT NULL DEFAULT 0,
  trial_expires_at BIGINT NOT NULL DEFAULT 0,
  term_months INT NOT NULL DEFAULT 0,           -- term licenses: 1-120 months (1, 3, 6, 12, 24 offered in forms) (period starts at first activation)
  expires_at BIGINT NOT NULL DEFAULT 0,          -- term licenses: end of the paid period (0 = not started yet)
  batch VARCHAR(60) NULL,                        -- bulk-created trials: batch label
  trial_eligibility_key CHAR(64) NULL,           -- one trial per verified customer per product (NULL for overrides / lifetime)
  converted_from_id INT NULL UNIQUE,             -- lifetime license created from a trial (once only)
  converted_to_id INT NULL,
  purchase_date BIGINT NOT NULL DEFAULT 0,
  activated_at BIGINT NOT NULL DEFAULT 0,
  last_verified_at BIGINT NOT NULL DEFAULT 0,
  notes TEXT NULL,
  created_by INT NULL,
  created_at BIGINT NOT NULL,
  updated_at BIGINT NOT NULL,
  UNIQUE (product_id, trial_eligibility_key)
);
CREATE INDEX idx_licenses_customer ON licenses (customer_id);

CREATE TABLE IF NOT EXISTS devices (
  id INTEGER PRIMARY KEY AUTO_INCREMENT,
  license_id INT NOT NULL,
  product_id INT NOT NULL,
  device_id VARCHAR(40) NOT NULL,                -- base32(SHA-256(device public key)) - derived from a non-exportable key
  public_key VARCHAR(200) NOT NULL,              -- base64url(X||Y) P-256
  fingerprint_hash CHAR(64) NULL,                -- SHA-256 of salted machine identifiers (computed on the PC)
  device_name VARCHAR(120) NULL,
  app_version VARCHAR(20) NULL,
  status VARCHAR(12) NOT NULL,                   -- active | deactivated
  active_slot VARCHAR(40) NULL,                  -- = device_id while active, NULL otherwise (unique per product)
  registered_at BIGINT NOT NULL,
  last_verified_at BIGINT NOT NULL DEFAULT 0,
  deactivated_at BIGINT NOT NULL DEFAULT 0,
  deactivated_reason VARCHAR(190) NULL,
  fingerprint_changed INT NOT NULL DEFAULT 0,
  UNIQUE (license_id, device_id),
  UNIQUE (product_id, active_slot)
);
CREATE INDEX idx_devices_device ON devices (device_id);

CREATE TABLE IF NOT EXISTS nonces (
  nonce CHAR(43) PRIMARY KEY,
  device_id VARCHAR(40) NOT NULL,
  product_code VARCHAR(16) NOT NULL,
  expires_at BIGINT NOT NULL,
  used INT NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS reset_requests (
  id INTEGER PRIMARY KEY AUTO_INCREMENT,
  license_id INT NOT NULL,
  device_id VARCHAR(40) NULL,
  contact VARCHAR(190) NOT NULL,
  reason TEXT NOT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'open',    -- open | approved | rejected | used
  code_hash CHAR(64) NULL,                       -- one-time replacement code (approved requests)
  code_expires BIGINT NOT NULL DEFAULT 0,
  handled_by INT NULL,
  handled_at BIGINT NOT NULL DEFAULT 0,
  admin_note TEXT NULL,
  created_at BIGINT NOT NULL
);

CREATE TABLE IF NOT EXISTS events (                -- license, trial, device and admin history (append-only)
  id INTEGER PRIMARY KEY AUTO_INCREMENT,
  at BIGINT NOT NULL,
  actor_type VARCHAR(10) NOT NULL,               -- admin | device | system
  actor_id VARCHAR(64) NULL,
  license_id INT NULL,
  customer_id INT NULL,
  action VARCHAR(48) NOT NULL,
  detail TEXT NULL,                              -- JSON: previous/new values, reason
  ip VARCHAR(64) NULL,
  request_id VARCHAR(40) NULL
);
CREATE INDEX idx_events_license ON events (license_id);
CREATE INDEX idx_events_at ON events (at);

CREATE TABLE IF NOT EXISTS api_log (               -- every API call (activation and verification logs)
  id INTEGER PRIMARY KEY AUTO_INCREMENT,
  at BIGINT NOT NULL,
  endpoint VARCHAR(48) NOT NULL,
  result VARCHAR(40) NOT NULL,                   -- ok or error code
  license_id INT NULL,
  device_id VARCHAR(40) NULL,
  ip VARCHAR(64) NULL,
  request_id VARCHAR(40) NOT NULL,
  app_version VARCHAR(20) NULL
);
CREATE INDEX idx_api_log_at ON api_log (at);
CREATE INDEX idx_api_log_endpoint ON api_log (endpoint, result);

CREATE TABLE IF NOT EXISTS security_log (
  id INTEGER PRIMARY KEY AUTO_INCREMENT,
  at BIGINT NOT NULL,
  severity VARCHAR(10) NOT NULL,                 -- info | warning | critical
  kind VARCHAR(48) NOT NULL,
  detail TEXT NULL,
  ip VARCHAR(64) NULL,
  admin_id INT NULL
);
CREATE INDEX idx_security_at ON security_log (at);

CREATE TABLE IF NOT EXISTS rate_limits (
  bucket VARCHAR(190) PRIMARY KEY,
  window_start BIGINT NOT NULL,
  hits INT NOT NULL
);

CREATE TABLE IF NOT EXISTS idempotency (
  idem_key VARCHAR(80) PRIMARY KEY,
  result TEXT NOT NULL,
  created_at BIGINT NOT NULL
);

CREATE TABLE IF NOT EXISTS shop_orders (           -- store order lines -> licenses (Admin → Orders); makes order delivery idempotent
  id INTEGER PRIMARY KEY AUTO_INCREMENT,
  source VARCHAR(20) NOT NULL,                   -- geckox (geckox.net website); older rows may say woocommerce
  order_ref VARCHAR(40) NOT NULL,                -- shop order ID
  order_number VARCHAR(40) NULL,                 -- order number shown to the customer
  line_ref VARCHAR(60) NOT NULL,                 -- order line ID (#n when quantity > 1)
  item_name VARCHAR(190) NULL,
  action VARCHAR(20) NOT NULL,                   -- lifetime | term:N | trial:MIN | renew:N
  status VARCHAR(12) NOT NULL,                   -- issued | renewed | refused | refunded | cancelled | deleted
  license_id INT NULL,
  customer_id INT NULL,
  key_enc TEXT NULL,                             -- AES-256-GCM encrypted key, kept 30 days so a retried request returns the same key
  message VARCHAR(255) NULL,
  created_at BIGINT NOT NULL,
  updated_at BIGINT NOT NULL,
  UNIQUE (source, order_ref, line_ref)
);
CREATE INDEX idx_shop_orders_license ON shop_orders (license_id);
