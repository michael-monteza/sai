-- Phase 2: a company's own end-of-support reference dates (they win over config/eol.php), and the alerts already sent so a job run never repeats one.
CREATE TABLE IF NOT EXISTS eol_entries (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id  INT UNSIGNED NOT NULL,
  kind       VARCHAR(10)  NOT NULL,
  pattern    VARCHAR(200) NOT NULL,
  label      VARCHAR(120) NOT NULL,
  eol_date   DATE         NOT NULL,
  created_by VARCHAR(100) NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_eol_tenant (tenant_id),
  CONSTRAINT fk_eol_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS eol_alerts_sent (
  tenant_id INT UNSIGNED NOT NULL,
  alert_key VARCHAR(190) NOT NULL,
  sent_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, alert_key),
  CONSTRAINT fk_eola_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
