-- 2.4.0 P6: two-step sign-in (authenticator app), session list with revoke, per-company controls, password history.
ALTER TABLE admin_users ADD COLUMN IF NOT EXISTS mfa_enabled TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE admin_users ADD COLUMN IF NOT EXISTS mfa_secret_enc TEXT NULL;
ALTER TABLE admin_users ADD COLUMN IF NOT EXISTS mfa_recovery_json TEXT NULL;
ALTER TABLE admin_users ADD COLUMN IF NOT EXISTS mfa_last_step BIGINT NULL;
ALTER TABLE tenants ADD COLUMN IF NOT EXISTS mfa_required TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE tenants ADD COLUMN IF NOT EXISTS ip_allowlist VARCHAR(1000) NULL;
ALTER TABLE tenants ADD COLUMN IF NOT EXISTS max_sessions TINYINT UNSIGNED NULL;
CREATE TABLE IF NOT EXISTS user_sessions (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id    INT UNSIGNED NOT NULL,
  sid_hash   CHAR(64) NOT NULL,
  ip         VARCHAR(45) NULL,
  user_agent VARCHAR(200) NULL,
  created_at DATETIME NOT NULL DEFAULT UTC_TIMESTAMP(),
  last_seen  DATETIME NOT NULL DEFAULT UTC_TIMESTAMP(),
  revoked    TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sid (sid_hash),
  KEY idx_us_user (user_id),
  CONSTRAINT fk_us_user FOREIGN KEY (user_id) REFERENCES admin_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS password_history (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id    INT UNSIGNED NOT NULL,
  hash       VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT UTC_TIMESTAMP(),
  PRIMARY KEY (id),
  KEY idx_ph_user (user_id),
  CONSTRAINT fk_ph_user FOREIGN KEY (user_id) REFERENCES admin_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
