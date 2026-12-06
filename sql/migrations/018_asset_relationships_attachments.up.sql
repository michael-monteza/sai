-- Phase 9c: relationships between assets and links to supporting documents.
-- Additive only. Relationships are one directed row per pair and type; the "other side" (child of, required by) is read from the same row.
CREATE TABLE IF NOT EXISTS asset_relationships (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id     INT UNSIGNED NOT NULL,
  from_asset_id INT UNSIGNED NOT NULL,
  to_asset_id   INT UNSIGNED NOT NULL,
  rel_type      ENUM('parent_of','depends_on') NOT NULL,
  source        ENUM('manual','observed') NOT NULL DEFAULT 'manual',
  notes         VARCHAR(255) NULL,
  created_by    VARCHAR(100) NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_rel (from_asset_id, to_asset_id, rel_type),
  KEY ix_rel_to (to_asset_id),
  KEY ix_rel_tenant (tenant_id),
  CONSTRAINT fk_rel_tenant FOREIGN KEY (tenant_id)     REFERENCES tenants(id) ON DELETE CASCADE,
  CONSTRAINT fk_rel_from   FOREIGN KEY (from_asset_id) REFERENCES assets(id)  ON DELETE CASCADE,
  CONSTRAINT fk_rel_to     FOREIGN KEY (to_asset_id)   REFERENCES assets(id)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS asset_attachments (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id  INT UNSIGNED NOT NULL,
  asset_id   INT UNSIGNED NOT NULL,
  kind       ENUM('invoice','purchase_order','warranty','manual','other') NOT NULL DEFAULT 'other',
  label      VARCHAR(150) NOT NULL,
  url        VARCHAR(500) NOT NULL,
  created_by VARCHAR(100) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_att_asset (asset_id),
  CONSTRAINT fk_att_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
  CONSTRAINT fk_att_asset  FOREIGN KEY (asset_id)  REFERENCES assets(id)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
