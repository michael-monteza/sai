-- Phase 10: scan runs (what was scanned, how it went) and two new scan categories, services and certificates.
-- Additive only. Services and certificates are current state: rows that stop appearing are marked inactive, not deleted.
-- Certificate rows hold public certificate details only. Private keys are never read by the collector.
CREATE TABLE IF NOT EXISTS asset_scan_runs (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id     INT UNSIGNED NOT NULL,
  asset_id      INT UNSIGNED NOT NULL,
  agent_type    ENUM('collector','standalone','upload','unknown') NOT NULL DEFAULT 'unknown',
  agent_version VARCHAR(20) NULL,
  preset        VARCHAR(60)  NULL,
  status        ENUM('complete','partial','failed') NOT NULL DEFAULT 'complete',
  items         INT UNSIGNED NOT NULL DEFAULT 0,
  duration_ms   INT UNSIGNED NULL,
  categories    TEXT NULL,
  received_at   DATETIME NOT NULL DEFAULT UTC_TIMESTAMP(),
  PRIMARY KEY (id),
  KEY ix_run_asset (asset_id, received_at),
  CONSTRAINT fk_run_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
  CONSTRAINT fk_run_asset  FOREIGN KEY (asset_id)  REFERENCES assets(id)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Last result per category for each asset (what the Scans tab shows).
CREATE TABLE IF NOT EXISTS asset_scan_status (
  asset_id    INT UNSIGNED NOT NULL,
  category    VARCHAR(20)  NOT NULL,
  status      ENUM('ok','skipped','failed') NOT NULL,
  items       INT UNSIGNED NOT NULL DEFAULT 0,
  reason      VARCHAR(200) NULL,
  last_run_at DATETIME NOT NULL,
  last_ok_at  DATETIME NULL,
  PRIMARY KEY (asset_id, category),
  CONSTRAINT fk_ss_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS asset_services (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  asset_id     INT UNSIGNED NOT NULL,
  tenant_id    INT UNSIGNED NOT NULL,
  name         VARCHAR(190) NOT NULL,
  display_name VARCHAR(255) NULL,
  state        VARCHAR(20)  NULL,
  start_mode   VARCHAR(20)  NULL,
  run_as       VARCHAR(190) NULL,
  is_active    TINYINT(1) NOT NULL DEFAULT 1,
  first_seen   DATETIME NOT NULL,
  last_seen    DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_svc (asset_id, name),
  KEY ix_svc_tenant (tenant_id),
  CONSTRAINT fk_svc_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS asset_certificates (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  asset_id    INT UNSIGNED NOT NULL,
  tenant_id   INT UNSIGNED NOT NULL,
  thumbprint  CHAR(40) NOT NULL,
  store       VARCHAR(40)  NULL,
  subject     VARCHAR(300) NULL,
  issuer      VARCHAR(300) NULL,
  not_before  DATE NULL,
  not_after   DATE NULL,
  key_size    SMALLINT UNSIGNED NULL,
  self_signed TINYINT(1) NULL,
  is_active   TINYINT(1) NOT NULL DEFAULT 1,
  first_seen  DATETIME NOT NULL,
  last_seen   DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cert (asset_id, thumbprint, store),
  KEY ix_cert_expiry (tenant_id, not_after),
  CONSTRAINT fk_cert_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
