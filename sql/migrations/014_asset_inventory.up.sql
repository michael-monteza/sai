-- Hardware and software inventory (Phase 8d-h). Additive only.
-- Fed by the collector (snapshot once a day) and by uploaded scan files. No Windows usernames are stored.
ALTER TABLE assets ADD COLUMN IF NOT EXISTS manufacturer VARCHAR(100) NULL AFTER asset_type;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS model VARCHAR(150) NULL AFTER manufacturer;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS purchase_date DATE NULL AFTER notes;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS warranty_expiry DATE NULL AFTER purchase_date;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS vendor VARCHAR(150) NULL AFTER warranty_expiry;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS cost DECIMAL(12,2) NULL AFTER vendor;

CREATE TABLE IF NOT EXISTS asset_hardware (
  asset_id      INT UNSIGNED NOT NULL,
  tenant_id     INT UNSIGNED NOT NULL,
  bios_version  VARCHAR(100) NULL,
  os_version    VARCHAR(100) NULL,
  os_build      VARCHAR(50)  NULL,
  cpu           VARCHAR(150) NULL,
  cpu_cores     SMALLINT UNSIGNED NULL,
  ram_mb        INT UNSIGNED NULL,
  domain        VARCHAR(150) NULL,
  machine_type  VARCHAR(40)  NULL,
  tpm_present   TINYINT(1) NULL,
  secure_boot   TINYINT(1) NULL,
  source        ENUM('collector','upload','legacy') NOT NULL DEFAULT 'collector',
  scanned_at    DATETIME NOT NULL,
  PRIMARY KEY (asset_id),
  KEY idx_hw_tenant (tenant_id),
  CONSTRAINT fk_hw_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS asset_software (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  asset_id   INT UNSIGNED NOT NULL,
  tenant_id  INT UNSIGNED NOT NULL,
  name       VARCHAR(190) NOT NULL,
  version    VARCHAR(80)  NOT NULL DEFAULT '',
  publisher  VARCHAR(150) NULL,
  install_date DATE NULL,
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  first_seen DATETIME NOT NULL,
  last_seen  DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sw (asset_id, name, version),
  KEY idx_sw_tenant_name (tenant_id, name),
  CONSTRAINT fk_sw_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS asset_patches (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  asset_id    INT UNSIGNED NOT NULL,
  hotfix_id   VARCHAR(40) NOT NULL,
  description VARCHAR(150) NULL,
  installed_on DATE NULL,
  is_active   TINYINT(1) NOT NULL DEFAULT 1,
  first_seen  DATETIME NOT NULL,
  last_seen   DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_patch (asset_id, hotfix_id),
  CONSTRAINT fk_patch_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Current-state lists, replaced on every snapshot: disk, network, bitlocker, antivirus, firewall, local_admin, port.
CREATE TABLE IF NOT EXISTS asset_inventory_items (
  id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  asset_id  INT UNSIGNED NOT NULL,
  kind      ENUM('disk','network','bitlocker','antivirus','firewall','local_admin','port') NOT NULL,
  name      VARCHAR(190) NOT NULL,
  detail    VARCHAR(600) NULL,
  PRIMARY KEY (id),
  KEY idx_item_asset (asset_id, kind),
  CONSTRAINT fk_item_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE
) ENGINE=InnoDB;
