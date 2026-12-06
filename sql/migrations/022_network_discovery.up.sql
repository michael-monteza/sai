-- Phase 13: network discovery. Approved address ranges (scopes) with a recorded authorization, and the hosts the discovery agent found.
-- A scope is only ever scanned when an administrator has approved it and recorded who authorised the scan. Only private address ranges are accepted.
-- Hosts the agent finds that match no known device become Discovered assets (source 'network'); nothing is merged automatically.
CREATE TABLE IF NOT EXISTS network_scan_scopes (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id          INT UNSIGNED NOT NULL,
  name               VARCHAR(100) NOT NULL,
  cidr               VARCHAR(18)  NOT NULL,
  enabled            TINYINT(1) NOT NULL DEFAULT 1,
  rate_per_sec       SMALLINT UNSIGNED NOT NULL DEFAULT 20,
  authorization_note VARCHAR(500) NOT NULL,
  authorized_by      VARCHAR(100) NOT NULL,
  authorized_at      DATETIME NOT NULL,
  last_run_at        DATETIME NULL,
  last_hosts         INT UNSIGNED NULL,
  created_by         VARCHAR(100) NOT NULL,
  created_at         DATETIME NOT NULL DEFAULT UTC_TIMESTAMP(),
  PRIMARY KEY (id),
  UNIQUE KEY uq_scope (tenant_id, cidr),
  CONSTRAINT fk_scope_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS network_hosts (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id  INT UNSIGNED NOT NULL,
  scope_id   INT UNSIGNED NULL,
  ip         VARCHAR(15) NOT NULL,
  mac        CHAR(17) NULL,
  hostname   VARCHAR(63) NULL,
  asset_id   INT UNSIGNED NULL,
  open_ports TEXT NULL,
  tls        TEXT NULL,
  first_seen DATETIME NOT NULL,
  last_seen  DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_host (tenant_id, ip),
  KEY ix_host_asset (asset_id),
  CONSTRAINT fk_nh_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
  CONSTRAINT fk_nh_scope  FOREIGN KEY (scope_id)  REFERENCES network_scan_scopes(id) ON DELETE SET NULL,
  CONSTRAINT fk_nh_asset  FOREIGN KEY (asset_id)  REFERENCES assets(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
