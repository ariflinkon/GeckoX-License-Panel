-- Subscription plans per product. Entitlements are JSON (TEXT for SQLite/MariaDB alike).
CREATE TABLE IF NOT EXISTS plans (
  id INTEGER PRIMARY KEY AUTO_INCREMENT,
  product_id INT NOT NULL,
  code VARCHAR(32) NOT NULL,
  name VARCHAR(120) NOT NULL,
  billing_months INT NOT NULL DEFAULT 12,
  entitlements TEXT NOT NULL,
  trial_days INT NOT NULL DEFAULT 14,
  grace_days INT NOT NULL DEFAULT 7,
  offline_days INT NOT NULL DEFAULT 14,
  max_installations INT NOT NULL DEFAULT 1,
  sort INT NOT NULL DEFAULT 0,
  status VARCHAR(12) NOT NULL DEFAULT 'active',
  created_at BIGINT NOT NULL,
  updated_at BIGINT NOT NULL,
  UNIQUE (product_id, code)
);
