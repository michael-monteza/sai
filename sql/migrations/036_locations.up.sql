-- Release C, phase C1: sites, rooms and racks, and where an asset sits (room, rack, first unit and height in units).
-- Additive only. The free-text site / room / location columns on assets stay as they are; "Create from asset text" can turn them into records.
CREATE TABLE IF NOT EXISTS sites (
  id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  name      VARCHAR(100) NOT NULL,
  address   VARCHAR(250) NULL,
  notes     VARCHAR(300) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_site (tenant_id, name),
  CONSTRAINT fk_site_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS rooms (
  id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  site_id   INT UNSIGNED NOT NULL,
  name      VARCHAR(100) NOT NULL,
  floor     VARCHAR(40)  NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_room (site_id, name),
  CONSTRAINT fk_room_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS racks (
  id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  room_id   INT UNSIGNED NOT NULL,
  name      VARCHAR(100) NOT NULL,
  units     SMALLINT UNSIGNED NOT NULL DEFAULT 42,
  PRIMARY KEY (id),
  UNIQUE KEY uq_rack (room_id, name),
  CONSTRAINT fk_rack_room FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS room_id INT UNSIGNED NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS rack_id INT UNSIGNED NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS rack_u  SMALLINT UNSIGNED NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS rack_h  SMALLINT UNSIGNED NULL;
ALTER TABLE assets ADD INDEX IF NOT EXISTS ix_asset_room (room_id);
ALTER TABLE assets ADD INDEX IF NOT EXISTS ix_asset_rack (rack_id);
