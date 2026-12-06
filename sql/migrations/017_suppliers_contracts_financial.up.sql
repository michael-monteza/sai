-- Phase 9b: suppliers, contracts (warranty / support / maintenance / lease / license) and financial fields on assets.
-- Additive only. Money fields are returned only to roles holding assets.financial.read. Book value is calculated, never stored.
ALTER TABLE tenants ADD COLUMN IF NOT EXISTS currency CHAR(3) NOT NULL DEFAULT 'USD';

CREATE TABLE IF NOT EXISTS suppliers (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id      INT UNSIGNED NOT NULL,
  name           VARCHAR(150) NOT NULL,
  contact_name   VARCHAR(150) NULL,
  contact_email  VARCHAR(190) NULL,
  phone          VARCHAR(60)  NULL,
  account_number VARCHAR(100) NULL,
  website        VARCHAR(255) NULL,
  notes          VARCHAR(500) NULL,
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_supplier (tenant_id, name),
  CONSTRAINT fk_supplier_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS contracts (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id           INT UNSIGNED NOT NULL,
  supplier_id         INT UNSIGNED NULL,
  contract_type       ENUM('warranty','support','maintenance','lease','license') NOT NULL DEFAULT 'support',
  contract_number     VARCHAR(100) NULL,
  title               VARCHAR(150) NOT NULL,
  start_date          DATE NULL,
  end_date            DATE NULL,
  cost                DECIMAL(12,2) NULL,
  renewal_notice_days SMALLINT UNSIGNED NULL,
  document_url        VARCHAR(500) NULL,
  notes               VARCHAR(500) NULL,
  created_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_contract_end (tenant_id, end_date),
  CONSTRAINT fk_contract_tenant   FOREIGN KEY (tenant_id)   REFERENCES tenants(id) ON DELETE CASCADE,
  CONSTRAINT fk_contract_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS contract_assets (
  contract_id INT UNSIGNED NOT NULL,
  asset_id    INT UNSIGNED NOT NULL,
  PRIMARY KEY (contract_id, asset_id),
  KEY ix_ca_asset (asset_id),
  CONSTRAINT fk_ca_contract FOREIGN KEY (contract_id) REFERENCES contracts(id) ON DELETE CASCADE,
  CONSTRAINT fk_ca_asset    FOREIGN KEY (asset_id)    REFERENCES assets(id)    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE assets ADD COLUMN IF NOT EXISTS supplier_id         INT UNSIGNED NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS cost                DECIMAL(12,2) NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS po_number           VARCHAR(100) NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS invoice_number      VARCHAR(100) NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS salvage_value       DECIMAL(12,2) NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS depreciation_method ENUM('straight_line','none') NOT NULL DEFAULT 'straight_line';
ALTER TABLE assets ADD COLUMN IF NOT EXISTS gl_code             VARCHAR(60) NULL;
