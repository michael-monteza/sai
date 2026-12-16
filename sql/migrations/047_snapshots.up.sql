-- Compliance evidence snapshots (Phase 5): a frozen, hashed copy of the compliance position at a point in time, with one-time sign-off.
-- payload is never changed after it is written; only the sign-off columns are filled in, once.
CREATE TABLE IF NOT EXISTS compliance_snapshots (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id     INT UNSIGNED NOT NULL,
  label         VARCHAR(150) NOT NULL,
  kind          ENUM('manual','scheduled') NOT NULL DEFAULT 'manual',
  taken_at      DATETIME NOT NULL DEFAULT UTC_TIMESTAMP(),
  taken_by      VARCHAR(100) NOT NULL,
  app_version   VARCHAR(20) NOT NULL,
  summary       TEXT NOT NULL,
  payload       LONGTEXT NOT NULL,
  payload_hash  CHAR(64) NOT NULL,
  signed_by     VARCHAR(100) NULL,
  signed_actor  VARCHAR(100) NULL,
  signed_at     DATETIME NULL,
  sign_note     VARCHAR(300) NULL,
  PRIMARY KEY (id),
  KEY idx_snap_tenant (tenant_id, taken_at),
  CONSTRAINT fk_snap_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
