-- Phase 3: contract renewal tracking (status, auto-renew, who handles it), a vendor register (category, status, risk, next review)
-- and the renewal alerts already sent, so a job run never repeats one. Additive only.
ALTER TABLE contracts ADD COLUMN IF NOT EXISTS renewal_status ENUM('active','renewing','renewed','cancelled') NOT NULL DEFAULT 'active';
ALTER TABLE contracts ADD COLUMN IF NOT EXISTS auto_renew TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE contracts ADD COLUMN IF NOT EXISTS renewal_owner VARCHAR(100) NULL;
ALTER TABLE contracts ADD COLUMN IF NOT EXISTS renewed_on DATE NULL;
ALTER TABLE suppliers ADD COLUMN IF NOT EXISTS category VARCHAR(40) NULL;
ALTER TABLE suppliers ADD COLUMN IF NOT EXISTS status ENUM('active','under_review','inactive') NOT NULL DEFAULT 'active';
ALTER TABLE suppliers ADD COLUMN IF NOT EXISTS risk ENUM('low','medium','high') NULL;
ALTER TABLE suppliers ADD COLUMN IF NOT EXISTS next_review DATE NULL;
CREATE TABLE IF NOT EXISTS contract_alerts_sent (
  tenant_id INT UNSIGNED NOT NULL,
  alert_key VARCHAR(190) NOT NULL,
  sent_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, alert_key),
  CONSTRAINT fk_cas_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
