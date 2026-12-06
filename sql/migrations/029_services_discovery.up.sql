-- Phase 6b: services discovery. asset_roles holds what the opt-in "roles" scan category reads (Windows features, IIS sites, share names, DHCP scopes,
-- DNS zones); it is stored only while the company has switched role collection on (tenants.roles_enabled), like local accounts.
ALTER TABLE tenants ADD COLUMN IF NOT EXISTS roles_enabled TINYINT(1) NOT NULL DEFAULT 0;
CREATE TABLE IF NOT EXISTS asset_roles (
  id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  asset_id  INT UNSIGNED NOT NULL,
  tenant_id INT UNSIGNED NOT NULL,
  kind      VARCHAR(20)  NOT NULL,
  name      VARCHAR(190) NOT NULL,
  detail    VARCHAR(200) NULL,
  last_seen DATETIME     NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_role (asset_id, kind, name),
  KEY idx_role_tenant (tenant_id),
  CONSTRAINT fk_role_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- One row per (rule, device): a suggestion that a service runs on a device, with the evidence. new -> accepted | dismissed. active = the latest
-- evidence still matches. A dismissed suggestion stays dismissed.
CREATE TABLE IF NOT EXISTS service_suggestions (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id   INT UNSIGNED NOT NULL,
  asset_id    INT UNSIGNED NOT NULL,
  rule_key    VARCHAR(40)  NOT NULL,
  confidence  VARCHAR(8)   NOT NULL,
  evidence    VARCHAR(500) NOT NULL,
  status      VARCHAR(10)  NOT NULL DEFAULT 'new',
  active      TINYINT(1)   NOT NULL DEFAULT 1,
  first_seen  DATETIME     NOT NULL,
  last_seen   DATETIME     NOT NULL,
  decided_by  VARCHAR(100) NULL,
  decided_at  DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sugg (tenant_id, asset_id, rule_key),
  KEY idx_sugg_status (tenant_id, status),
  CONSTRAINT fk_sugg_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE,
  CONSTRAINT fk_sugg_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
