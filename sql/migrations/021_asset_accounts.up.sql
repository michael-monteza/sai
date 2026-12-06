-- Phase 12: local accounts per device (opt-in, restricted) and the per-company switch that allows storing them.
-- Account names are personal data: the switch is off by default, and rows are only readable with assets.identity.read (administrators).
-- Current state: accounts that stop appearing are marked inactive, not deleted. No passwords or hashes are ever collected.
ALTER TABLE tenants ADD COLUMN accounts_enabled TINYINT(1) NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS asset_accounts (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id         INT UNSIGNED NOT NULL,
  asset_id          INT UNSIGNED NOT NULL,
  name              VARCHAR(190) NOT NULL,
  account_type      VARCHAR(20)  NOT NULL DEFAULT 'local',
  is_enabled        TINYINT(1) NULL,
  is_admin          TINYINT(1) NOT NULL DEFAULT 0,
  password_required TINYINT(1) NULL,
  last_logon        DATE NULL,
  is_active         TINYINT(1) NOT NULL DEFAULT 1,
  first_seen        DATETIME NOT NULL,
  last_seen         DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_account (asset_id, name),
  KEY ix_account_tenant (tenant_id),
  CONSTRAINT fk_acc_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
  CONSTRAINT fk_acc_asset  FOREIGN KEY (asset_id)  REFERENCES assets(id)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
