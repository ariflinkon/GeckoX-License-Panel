-- Release and renewal information per product (used by API v2). v1 never reads these columns.
ALTER TABLE products ADD COLUMN min_version VARCHAR(20) NULL;
ALTER TABLE products ADD COLUMN release_notes_url VARCHAR(255) NULL;
ALTER TABLE products ADD COLUMN renew_url_template VARCHAR(255) NULL;   -- may contain {license_id}
ALTER TABLE products ADD COLUMN download_path VARCHAR(255) NULL;        -- file name under storage/releases/<code>/
ALTER TABLE products ADD COLUMN kind VARCHAR(16) NOT NULL DEFAULT 'device';   -- device (v1, desktop) | installation (v2, server app)
