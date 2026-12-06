-- Release C2: IP address management. Subnets (IPv4 CIDR, optional site, VLAN, gateway and DHCP range) and single-address reservations.
-- Addresses in use are never stored here: they are read from the adapters reported by scans and from network discovery when asked.
CREATE TABLE IF NOT EXISTS subnets (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id  INT UNSIGNED NOT NULL,
  name       VARCHAR(100) NOT NULL,
  cidr       VARCHAR(18)  NOT NULL,
  site_id    INT UNSIGNED NULL,
  vlan       SMALLINT UNSIGNED NULL,
  gateway    VARCHAR(15)  NULL,
  dhcp_start VARCHAR(15)  NULL,
  dhcp_end   VARCHAR(15)  NULL,
  purpose    VARCHAR(100) NULL,
  notes      VARCHAR(300) NULL,
  created_by VARCHAR(100) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_subnet (tenant_id, cidr),
  CONSTRAINT fk_subnet_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS ip_reservations (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id  INT UNSIGNED NOT NULL,
  subnet_id  INT UNSIGNED NOT NULL,
  ip         VARCHAR(15)  NOT NULL,
  label      VARCHAR(100) NOT NULL,
  asset_id   INT UNSIGNED NULL,
  created_by VARCHAR(100) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_resv (tenant_id, ip),
  CONSTRAINT fk_resv_subnet FOREIGN KEY (subnet_id) REFERENCES subnets(id) ON DELETE CASCADE,
  CONSTRAINT fk_resv_asset  FOREIGN KEY (asset_id)  REFERENCES assets(id)  ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
