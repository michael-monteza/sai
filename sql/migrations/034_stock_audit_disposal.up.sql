-- Phase 5: minimum stock levels per asset type, lease end handling, physical audits (stocktakes) and disposal records.
-- Additive only. Audit items keep a snapshot of the asset (tag, host name, serial, expected place) so the record survives later changes.
ALTER TABLE contracts ADD COLUMN IF NOT EXISTS lease_end_action ENUM('return','buy','extend') NULL;
ALTER TABLE contracts ADD COLUMN IF NOT EXISTS buyout_cost DECIMAL(12,2) NULL;

CREATE TABLE IF NOT EXISTS stock_levels (
  tenant_id INT UNSIGNED NOT NULL,
  type_key  VARCHAR(40)  NOT NULL,
  min_qty   SMALLINT UNSIGNED NOT NULL,
  PRIMARY KEY (tenant_id, type_key),
  CONSTRAINT fk_sl_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS asset_audits (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id        INT UNSIGNED NOT NULL,
  name             VARCHAR(150) NOT NULL,
  scope_location   VARCHAR(150) NULL,
  scope_department VARCHAR(100) NULL,
  status           ENUM('open','closed') NOT NULL DEFAULT 'open',
  created_by       VARCHAR(100) NOT NULL,
  created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  closed_by        VARCHAR(100) NULL,
  closed_at        DATETIME NULL,
  PRIMARY KEY (id),
  KEY ix_aa_tenant (tenant_id),
  CONSTRAINT fk_aa_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS asset_audit_items (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  audit_id          INT UNSIGNED NOT NULL,
  tenant_id         INT UNSIGNED NOT NULL,
  asset_id          INT UNSIGNED NULL,
  asset_tag         VARCHAR(40)  NULL,
  hostname          VARCHAR(63)  NOT NULL,
  serial_number     VARCHAR(64)  NULL,
  expected_location VARCHAR(150) NULL,
  result            ENUM('pending','found','missing','moved') NOT NULL DEFAULT 'pending',
  found_location    VARCHAR(150) NULL,
  note              VARCHAR(300) NULL,
  checked_by        VARCHAR(100) NULL,
  checked_at        DATETIME NULL,
  PRIMARY KEY (id),
  KEY ix_aai_audit (audit_id, result),
  CONSTRAINT fk_aai_audit FOREIGN KEY (audit_id) REFERENCES asset_audits(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS asset_disposals (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id      INT UNSIGNED NOT NULL,
  asset_id       INT UNSIGNED NULL,
  asset_tag      VARCHAR(40)  NULL,
  hostname       VARCHAR(63)  NOT NULL,
  method         ENUM('recycle','sell','donate','destroy','return_to_vendor') NOT NULL,
  disposed_on    DATE NOT NULL,
  data_wiped     TINYINT(1) NOT NULL DEFAULT 0,
  proceeds       DECIMAL(12,2) NULL,
  certificate_ref VARCHAR(100) NULL,
  note           VARCHAR(300) NULL,
  recorded_by    VARCHAR(100) NOT NULL,
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_disp_asset (asset_id),
  KEY ix_disp_tenant (tenant_id),
  CONSTRAINT fk_disp_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
  CONSTRAINT fk_disp_asset  FOREIGN KEY (asset_id)  REFERENCES assets(id)  ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
