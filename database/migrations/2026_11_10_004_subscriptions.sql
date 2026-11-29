-- Append-only timeline of paid periods. The current period is the active row with the latest period_end.
CREATE TABLE IF NOT EXISTS subscriptions (
  id INTEGER PRIMARY KEY AUTO_INCREMENT,
  license_id INT NOT NULL,
  plan_id INT NOT NULL,
  period_start BIGINT NOT NULL,
  period_end BIGINT NOT NULL,
  grace_until BIGINT NOT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'active',     -- active | refunded
  source VARCHAR(16) NOT NULL,                      -- admin | woocommerce | piprapay | conversion
  source_ref VARCHAR(120) NULL,
  reason VARCHAR(500) NULL,
  created_by INT NULL,
  created_at BIGINT NOT NULL
);
CREATE INDEX idx_subscriptions_license ON subscriptions (license_id, status, period_end);
