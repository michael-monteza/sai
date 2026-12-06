-- Phase 0: per-company module licence switches. No row = the module is on (existing companies keep every feature).
-- A row with enabled = 0, or with an expires_at in the past, turns the module off for that company.
CREATE TABLE IF NOT EXISTS tenant_modules (
  tenant_id  INT UNSIGNED NOT NULL,
  module     VARCHAR(40)  NOT NULL,
  enabled    TINYINT(1)   NOT NULL DEFAULT 1,
  expires_at DATETIME     NULL,
  updated_by VARCHAR(100) NULL,
  updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, module),
  CONSTRAINT fk_tmod_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
