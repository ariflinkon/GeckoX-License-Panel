-- Server-installed products (API v2) record where and on what they run. v1 rows keep NULL / 1.
ALTER TABLE devices ADD COLUMN domain VARCHAR(190) NULL;
ALTER TABLE devices ADD COLUMN php_version VARCHAR(20) NULL;
ALTER TABLE devices ADD COLUMN framework_version VARCHAR(20) NULL;
ALTER TABLE devices ADD COLUMN usage_json TEXT NULL;
ALTER TABLE devices ADD COLUMN api_version INT NOT NULL DEFAULT 1;
CREATE INDEX idx_devices_domain ON devices (license_id, domain);
