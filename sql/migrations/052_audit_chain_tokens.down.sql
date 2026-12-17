ALTER TABLE api_tokens DROP COLUMN IF EXISTS rotated_from;
ALTER TABLE api_tokens DROP COLUMN IF EXISTS expires_at;
ALTER TABLE audit_logs DROP COLUMN IF EXISTS entry_hash;
ALTER TABLE audit_logs DROP COLUMN IF EXISTS prev_hash;
