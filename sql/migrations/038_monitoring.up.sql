-- Release C3: health rules and alerts. A rule watches one metric (silent devices, low disk space, full subnets, failed scans) against a threshold;
-- an evaluation (daily job or "Run now") opens an alert per offender, keeps it while the problem lasts and resolves it when it clears.
CREATE TABLE IF NOT EXISTS monitor_rules (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id  INT UNSIGNED NOT NULL,
  name       VARCHAR(100) NOT NULL,
  metric     ENUM('silent_hours','disk_free_percent','subnet_used_percent','scan_failed') NOT NULL,
  threshold  INT UNSIGNED NOT NULL,
  type_key   VARCHAR(40) NULL,
  severity   ENUM('info','warning','critical') NOT NULL DEFAULT 'warning',
  enabled    TINYINT(1) NOT NULL DEFAULT 1,
  created_by VARCHAR(100) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_mr_tenant (tenant_id),
  CONSTRAINT fk_mr_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS monitor_alerts (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id       INT UNSIGNED NOT NULL,
  rule_id         INT UNSIGNED NULL,
  rule_name       VARCHAR(100) NOT NULL,
  subject_key     VARCHAR(80)  NOT NULL,
  subject_label   VARCHAR(190) NOT NULL,
  message         VARCHAR(300) NOT NULL,
  severity        ENUM('info','warning','critical') NOT NULL,
  status          ENUM('open','acknowledged','resolved') NOT NULL DEFAULT 'open',
  first_seen      DATETIME NOT NULL,
  last_seen       DATETIME NOT NULL,
  acknowledged_by VARCHAR(100) NULL,
  acknowledged_at DATETIME NULL,
  resolved_at     DATETIME NULL,
  PRIMARY KEY (id),
  KEY ix_ma_status (tenant_id, status),
  KEY ix_ma_rule (rule_id, subject_key),
  CONSTRAINT fk_ma_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
  CONSTRAINT fk_ma_rule   FOREIGN KEY (rule_id)   REFERENCES monitor_rules(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
