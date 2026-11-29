-- GeckoX License Panel 2.0.0 database update, as plain MySQL/MariaDB for phpMyAdmin → SQL.
-- Use this ONLY if Admin → System → Database Updates cannot run it. It is the same change as
-- database/migrations/2026_11_29_010_store_and_security.php (additive: new tables, nullable columns, indexes).
-- If a statement says "Duplicate column" / "Duplicate key name", that part is already applied: skip it.

ALTER TABLE customers ADD COLUMN external_ref VARCHAR(80) NULL;
CREATE UNIQUE INDEX uq_customers_external ON customers (external_ref);

CREATE TABLE IF NOT EXISTS api_clients (
  id INT PRIMARY KEY AUTO_INCREMENT,
  name VARCHAR(80) NOT NULL,
  key_id VARCHAR(40) NOT NULL UNIQUE,
  secret_enc TEXT NOT NULL,
  allowed_ips VARCHAR(255) NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'active',
  last_used_at BIGINT NOT NULL DEFAULT 0,
  last_ip VARCHAR(64) NULL,
  created_by INT NULL,
  created_at BIGINT NOT NULL,
  revoked_at BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS api_nonces (
  nonce VARCHAR(64) PRIMARY KEY,
  client_id INT NOT NULL,
  expires_at BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_api_nonces_exp ON api_nonces (expires_at);

CREATE TABLE IF NOT EXISTS webhook_outbox (
  id INT PRIMARY KEY AUTO_INCREMENT,
  event_id VARCHAR(40) NOT NULL UNIQUE,
  event VARCHAR(48) NOT NULL,
  payload TEXT NOT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'queued',
  attempts INT NOT NULL DEFAULT 0,
  next_attempt_at BIGINT NOT NULL DEFAULT 0,
  last_error VARCHAR(255) NULL,
  created_at BIGINT NOT NULL,
  sent_at BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_webhook_due ON webhook_outbox (status, next_attempt_at);

ALTER TABLE admins ADD COLUMN totp_secret_enc TEXT NULL;
ALTER TABLE admins ADD COLUMN totp_enabled_at BIGINT NOT NULL DEFAULT 0;
ALTER TABLE admins ADD COLUMN totp_last_step BIGINT NOT NULL DEFAULT 0;
ALTER TABLE admins ADD COLUMN recovery_codes TEXT NULL;

CREATE INDEX idx_licenses_type_status ON licenses (type, status);
CREATE INDEX idx_licenses_product ON licenses (product_id, status);
CREATE INDEX idx_licenses_created ON licenses (created_at);
CREATE INDEX idx_customers_created ON customers (created_at);
CREATE INDEX idx_events_action_at ON events (action, at);
CREATE INDEX idx_subscriptions_created ON subscriptions (created_at);
CREATE INDEX idx_devices_license ON devices (license_id, status);
CREATE INDEX idx_shop_orders_customer ON shop_orders (customer_id);

INSERT IGNORE INTO schema_migrations (version, applied_at) VALUES ('2026_11_29_010_store_and_security', UNIX_TIMESTAMP());
