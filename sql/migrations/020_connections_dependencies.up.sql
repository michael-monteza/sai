-- Phase 11: summarised network connections per device and the dependency edges derived from them.
-- One row per distinct (device, process, remote address, port, protocol): a busy PC never produces millions of rows.
-- Connection rows expire by retention; dependency edges are never deleted automatically, they turn stale when they stop appearing.
CREATE TABLE IF NOT EXISTS asset_connections (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id      INT UNSIGNED NOT NULL,
  asset_id       INT UNSIGNED NOT NULL,
  process_name   VARCHAR(100) NOT NULL DEFAULT '',
  remote_address VARCHAR(45)  NOT NULL,
  remote_port    SMALLINT UNSIGNED NOT NULL,
  protocol       VARCHAR(5)   NOT NULL DEFAULT 'TCP',
  first_seen     DATETIME NOT NULL,
  last_seen      DATETIME NOT NULL,
  seen_count     INT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY uq_conn (asset_id, process_name, remote_address, remote_port, protocol),
  KEY ix_conn_seen (tenant_id, last_seen),
  CONSTRAINT fk_conn_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dependency_edges (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id     INT UNSIGNED NOT NULL,
  from_asset_id INT UNSIGNED NOT NULL,
  to_asset_id   INT UNSIGNED NOT NULL,
  port          SMALLINT UNSIGNED NOT NULL,
  protocol      VARCHAR(5)  NOT NULL DEFAULT 'TCP',
  process_name  VARCHAR(100) NOT NULL DEFAULT '',
  source        ENUM('observed','inferred') NOT NULL DEFAULT 'observed',
  confidence    TINYINT UNSIGNED NOT NULL DEFAULT 90,
  first_seen    DATETIME NOT NULL,
  last_seen     DATETIME NOT NULL,
  seen_count    INT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY uq_edge (from_asset_id, to_asset_id, port, protocol),
  KEY ix_edge_to (to_asset_id),
  KEY ix_edge_tenant (tenant_id),
  CONSTRAINT fk_edge_tenant FOREIGN KEY (tenant_id)     REFERENCES tenants(id) ON DELETE CASCADE,
  CONSTRAINT fk_edge_from   FOREIGN KEY (from_asset_id) REFERENCES assets(id)  ON DELETE CASCADE,
  CONSTRAINT fk_edge_to     FOREIGN KEY (to_asset_id)   REFERENCES assets(id)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
