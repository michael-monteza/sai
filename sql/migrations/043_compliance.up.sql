-- Compliance frameworks (Phase 1). The framework catalogues (NIST AI RMF, NIST CSF 2.0, NPC / Data Privacy Act checklist) live in config/frameworks.php
-- so they are replaced with every release. This table holds each company's own answer per control. ISO/IEC 42001 keeps its own register (iso_controls).
CREATE TABLE IF NOT EXISTS tenant_control_status (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id     INT UNSIGNED NOT NULL,
  framework     VARCHAR(30)  NOT NULL,
  control_ref   VARCHAR(30)  NOT NULL,
  status        ENUM('not_started','partial','implemented','evidenced') NOT NULL DEFAULT 'not_started',
  owner         VARCHAR(100) NULL,
  evidence      VARCHAR(300) NULL,
  notes         VARCHAR(500) NULL,
  last_reviewed DATE NULL,
  next_review   DATE NULL,
  updated_at    DATETIME NOT NULL DEFAULT UTC_TIMESTAMP(),
  updated_by    VARCHAR(100) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tcs (tenant_id, framework, control_ref),
  CONSTRAINT fk_tcs_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- How the company stands in law toward the personal data it handles. Chosen when the company is added; the NPC / Data Privacy Act view reads it.
ALTER TABLE tenants ADD COLUMN IF NOT EXISTS privacy_role ENUM('controller','processor') NOT NULL DEFAULT 'controller';
