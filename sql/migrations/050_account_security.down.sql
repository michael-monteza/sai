DROP TABLE IF EXISTS password_history;
DROP TABLE IF EXISTS user_sessions;
ALTER TABLE tenants DROP COLUMN IF EXISTS max_sessions;
ALTER TABLE tenants DROP COLUMN IF EXISTS ip_allowlist;
ALTER TABLE tenants DROP COLUMN IF EXISTS mfa_required;
ALTER TABLE admin_users DROP COLUMN IF EXISTS mfa_last_step;
ALTER TABLE admin_users DROP COLUMN IF EXISTS mfa_recovery_json;
ALTER TABLE admin_users DROP COLUMN IF EXISTS mfa_secret_enc;
ALTER TABLE admin_users DROP COLUMN IF EXISTS mfa_enabled;
