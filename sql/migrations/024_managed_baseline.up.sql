-- Phase 20: managed (authorised) configuration versus discovered (scanner) configuration.
-- Managed values are changed only through a recorded change (reason + reference); the scanner never edits them.
-- Discovered values are copied from the scan and are read-only in the console.
ALTER TABLE asset_hardware ADD COLUMN IF NOT EXISTS manufacturer  VARCHAR(100) NULL;
ALTER TABLE asset_hardware ADD COLUMN IF NOT EXISTS model         VARCHAR(150) NULL;
ALTER TABLE asset_hardware ADD COLUMN IF NOT EXISTS serial_number VARCHAR(100) NULL;
ALTER TABLE asset_hardware ADD COLUMN IF NOT EXISTS os_name       VARCHAR(100) NULL;
ALTER TABLE asset_hardware ADD COLUMN IF NOT EXISTS hostname_seen VARCHAR(100) NULL;

CREATE TABLE IF NOT EXISTS asset_baseline (
  asset_id      INT UNSIGNED NOT NULL,
  tenant_id     INT UNSIGNED NOT NULL,
  manufacturer  VARCHAR(100) NULL,
  model         VARCHAR(150) NULL,
  serial_number VARCHAR(100) NULL,
  cpu           VARCHAR(150) NULL,
  cpu_cores     SMALLINT UNSIGNED NULL,
  ram_gb        DECIMAL(8,1) NULL,
  storage_gb    DECIMAL(10,1) NULL,
  os_name       VARCHAR(100) NULL,
  os_version    VARCHAR(100) NULL,
  bios_version  VARCHAR(100) NULL,
  domain        VARCHAR(150) NULL,
  mac_addresses VARCHAR(300) NULL,          -- authorised adapters, comma separated
  antivirus     VARCHAR(150) NULL,          -- authorised product name (contains match)
  disk_encryption_required TINYINT(1) NULL, -- NULL = not part of the baseline
  tpm_required         TINYINT(1) NULL,
  secure_boot_required TINYINT(1) NULL,
  firewall_required    TINYINT(1) NULL,
  software_enforced    TINYINT(1) NOT NULL DEFAULT 0, -- 1: software not in the licensed list is a deviation
  updated_by    VARCHAR(100) NULL,
  updated_at    DATETIME NOT NULL,
  PRIMARY KEY (asset_id),
  KEY idx_bl_tenant (tenant_id),
  CONSTRAINT fk_bl_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS asset_baseline_changes (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id  INT UNSIGNED NOT NULL,
  asset_id   INT UNSIGNED NOT NULL,
  field      VARCHAR(40)  NOT NULL,
  old_value  VARCHAR(400) NULL,
  new_value  VARCHAR(400) NULL,
  change_ref VARCHAR(60)  NOT NULL,          -- change ticket or request number
  reason     VARCHAR(300) NOT NULL,
  origin     ENUM('manual','accept_discovered','initial') NOT NULL DEFAULT 'manual',
  changed_by VARCHAR(100) NOT NULL,
  changed_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_blc_asset (asset_id, id),
  CONSTRAINT fk_blc_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS asset_licensed_software (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id  INT UNSIGNED NOT NULL,
  asset_id   INT UNSIGNED NOT NULL,
  name       VARCHAR(190) NOT NULL,          -- matched against the discovered software name (contains, case-insensitive)
  publisher  VARCHAR(150) NULL,
  license_type ENUM('perpetual','subscription','oem','open_source','freeware','other') NOT NULL DEFAULT 'other',
  license_ref  VARCHAR(100) NULL,            -- licence or contract reference, never the key itself
  expires_on DATE NULL,
  created_by VARCHAR(100) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_lic (asset_id, name),
  CONSTRAINT fk_lic_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- One row per field that differs. status open = flagged; resolved = matches again (kept as history).
CREATE TABLE IF NOT EXISTS asset_deviations (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id  INT UNSIGNED NOT NULL,
  asset_id   INT UNSIGNED NOT NULL,
  field      VARCHAR(40)  NOT NULL,
  detail     VARCHAR(190) NOT NULL DEFAULT '',   -- for per-item deviations (a software name); empty for single-value fields
  severity   ENUM('high','medium','low') NOT NULL DEFAULT 'medium',
  expected   VARCHAR(400) NULL,
  actual     VARCHAR(400) NULL,
  status     ENUM('open','resolved') NOT NULL DEFAULT 'open',
  first_seen DATETIME NOT NULL,
  last_seen  DATETIME NOT NULL,
  resolved_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_dev (asset_id, field, detail),
  KEY idx_dev_tenant (tenant_id, status),
  CONSTRAINT fk_dev_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE
) ENGINE=InnoDB;
