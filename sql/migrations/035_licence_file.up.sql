-- Phase 1: one signed licence file per company (modules, asset limit, expiry). Nothing here changes a company until a file is installed.
-- The file is stored as received and verified again whenever it is used; the public key lives in config/licence-public.key.
CREATE TABLE IF NOT EXISTS tenant_licences (
  tenant_id   INT UNSIGNED NOT NULL,
  licence_id  VARCHAR(64)  NOT NULL,
  file_json   TEXT         NOT NULL,
  uploaded_by VARCHAR(100) NULL,
  uploaded_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id),
  CONSTRAINT fk_tlic_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
