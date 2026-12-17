-- 2.4.0 P8: hash-chained audit log (one chain per company, one for platform events), API token expiry and rotation.
ALTER TABLE audit_logs ADD COLUMN IF NOT EXISTS prev_hash CHAR(64) NULL;
ALTER TABLE audit_logs ADD COLUMN IF NOT EXISTS entry_hash CHAR(64) NULL;
ALTER TABLE api_tokens ADD COLUMN IF NOT EXISTS expires_at DATETIME NULL;
ALTER TABLE api_tokens ADD COLUMN IF NOT EXISTS rotated_from INT UNSIGNED NULL;
