-- Asset lifecycle (Phase 8a-c): a lifecycle status on every asset and numbered lifecycle documents (allocation, transfer, return, turnover, pull-out, disposal).
-- Additive only. Holder name/email on a document are personal data: they are only returned to roles holding assets.pii.read.
ALTER TABLE assets ADD COLUMN IF NOT EXISTS lifecycle_status ENUM('in_stock','assigned','transferred','returned','pullout_approved','disposed','retired') NOT NULL DEFAULT 'in_stock' AFTER state;
UPDATE assets SET lifecycle_status = 'assigned' WHERE lifecycle_status = 'in_stock' AND state = 'managed' AND (employee_reference IS NOT NULL OR employee_name IS NOT NULL);

CREATE TABLE IF NOT EXISTS lifecycle_documents (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id        INT UNSIGNED NOT NULL,
  doc_type         ENUM('allocation','transfer','return','turnover_single','turnover_offboarding','pullout','disposal') NOT NULL,
  doc_year         SMALLINT UNSIGNED NOT NULL,
  seq              INT UNSIGNED NOT NULL,
  document_number  VARCHAR(30) NOT NULL,
  event_date       DATE NOT NULL,
  from_reference   VARCHAR(100) NULL,
  from_name        VARCHAR(150) NULL,
  from_email       VARCHAR(190) NULL,
  to_reference     VARCHAR(100) NULL,
  to_name          VARCHAR(150) NULL,
  to_email         VARCHAR(190) NULL,
  from_location    VARCHAR(100) NULL,
  to_location      VARCHAR(100) NULL,
  condition_rating VARCHAR(30)  NULL,
  accessories      VARCHAR(500) NULL,
  notes            VARCHAR(1000) NULL,
  pullout_valid_from DATE NULL,
  pullout_valid_to   DATE NULL,
  disposal_reason  VARCHAR(150) NULL,
  salvage_value    DECIMAL(12,2) NULL,
  releasing_officer VARCHAR(150) NULL,
  approving_officer VARCHAR(150) NULL,
  security_officer  VARCHAR(150) NULL,
  status           ENUM('issued','cancelled') NOT NULL DEFAULT 'issued',
  cancel_reason    VARCHAR(300) NULL,
  cancelled_by     VARCHAR(100) NULL,
  cancelled_at     DATETIME NULL,
  created_by       VARCHAR(100) NOT NULL,
  created_at       DATETIME NOT NULL DEFAULT UTC_TIMESTAMP(),
  PRIMARY KEY (id),
  UNIQUE KEY uq_lifecycle_seq (tenant_id, doc_type, doc_year, seq),
  UNIQUE KEY uq_lifecycle_number (tenant_id, document_number),
  KEY idx_lifecycle_tenant (tenant_id, created_at),
  CONSTRAINT fk_lifecycle_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;

-- One row per asset on a document. Host name and serial are copied so the document stays readable if the asset is later deleted.
CREATE TABLE IF NOT EXISTS lifecycle_document_items (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  document_id    INT UNSIGNED NOT NULL,
  asset_id       INT UNSIGNED NULL,
  hostname       VARCHAR(63)  NOT NULL,
  serial_number  VARCHAR(64)  NULL,
  asset_type     VARCHAR(40)  NULL,
  prev_status    VARCHAR(20)  NOT NULL,
  new_status     VARCHAR(20)  NOT NULL,
  item_condition VARCHAR(30)  NULL,
  PRIMARY KEY (id),
  KEY idx_lifecycle_item_doc (document_id),
  KEY idx_lifecycle_item_asset (asset_id),
  CONSTRAINT fk_lifecycle_item_doc FOREIGN KEY (document_id) REFERENCES lifecycle_documents(id) ON DELETE CASCADE,
  CONSTRAINT fk_lifecycle_item_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE SET NULL
) ENGINE=InnoDB;
