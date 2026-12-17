-- 2.4.0 P7: enrollment tokens, forced approval, approver record, company marker, package build, agent IP allow-list.
CREATE TABLE IF NOT EXISTS enrollment_tokens (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id     INT UNSIGNED NOT NULL,
  name          VARCHAR(80) NOT NULL,
  token_hash    CHAR(64) NOT NULL,
  expires_at    DATETIME NOT NULL,
  max_uses      SMALLINT UNSIGNED NOT NULL DEFAULT 25,
  uses          SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  bind_hostname VARCHAR(63) NULL,
  bind_serial   VARCHAR(80) NULL,
  bind_guid     CHAR(36) NULL,
  revoked       TINYINT(1) NOT NULL DEFAULT 0,
  created_by    VARCHAR(60) NULL,
  created_at    DATETIME NOT NULL DEFAULT UTC_TIMESTAMP(),
  PRIMARY KEY (id),
  UNIQUE KEY uq_enr_hash (token_hash),
  KEY idx_enr_tenant (tenant_id),
  CONSTRAINT fk_enr_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE tenants ADD COLUMN IF NOT EXISTS force_approval TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE tenants ADD COLUMN IF NOT EXISTS legacy_key_enabled TINYINT(1) NOT NULL DEFAULT 1;
ALTER TABLE tenants ADD COLUMN IF NOT EXISTS legacy_key_until DATETIME NULL;
ALTER TABLE tenants ADD COLUMN IF NOT EXISTS agent_ip_allowlist VARCHAR(1000) NULL;
ALTER TABLE tenants ADD COLUMN IF NOT EXISTS company_marker CHAR(24) NULL;
UPDATE tenants SET company_marker = SUBSTRING(SHA2(CONCAT(id, UUID(), RAND()), 256), 1, 24) WHERE company_marker IS NULL;
ALTER TABLE collectors ADD COLUMN IF NOT EXISTS enrolled_via VARCHAR(12) NULL;
ALTER TABLE collectors ADD COLUMN IF NOT EXISTS enrollment_token_id INT UNSIGNED NULL;
ALTER TABLE collectors ADD COLUMN IF NOT EXISTS package_build VARCHAR(40) NULL;
ALTER TABLE collectors ADD COLUMN IF NOT EXISTS enrolled_ip VARCHAR(45) NULL;
ALTER TABLE collectors ADD COLUMN IF NOT EXISTS approved_by VARCHAR(60) NULL;
ALTER TABLE collectors ADD COLUMN IF NOT EXISTS approved_at DATETIME NULL;
