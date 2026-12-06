-- Phase 1b: automatic asset type detection. type_source says where the type came from (NULL = legacy/default, 'guess' = detected by a rule,
-- 'manual' = chosen by a person and never overwritten). type_rule is the rule that produced a guess (the evidence shown in the console).
ALTER TABLE assets ADD COLUMN IF NOT EXISTS type_source VARCHAR(10) NULL AFTER type_key;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS type_rule VARCHAR(120) NULL AFTER type_source;
-- A company's own rules; they win over the built-in ones in config/type_rules.php (priority 100 and up by default).
CREATE TABLE IF NOT EXISTS asset_type_rules (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id  INT UNSIGNED NOT NULL,
  field      VARCHAR(20)  NOT NULL,
  pattern    VARCHAR(200) NOT NULL,
  type_key   VARCHAR(40)  NOT NULL,
  priority   SMALLINT     NOT NULL DEFAULT 100,
  enabled    TINYINT(1)   NOT NULL DEFAULT 1,
  created_by VARCHAR(100) NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_atr_tenant (tenant_id),
  CONSTRAINT fk_atr_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
