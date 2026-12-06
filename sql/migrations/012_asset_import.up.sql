-- Manual asset import (Phase 3): spreadsheet uploads are staged as a batch, previewed, applied, and can be undone as a whole.
-- Additive only.
ALTER TABLE assets ADD COLUMN IF NOT EXISTS location VARCHAR(100) NULL AFTER os_name;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS notes VARCHAR(500) NULL AFTER location;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS import_batch_id INT UNSIGNED NULL AFTER state_changed_by;

CREATE TABLE IF NOT EXISTS asset_import_batches (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id   INT UNSIGNED NOT NULL,
  filename    VARCHAR(150) NOT NULL,
  status      ENUM('preview','applied','undone','cancelled') NOT NULL DEFAULT 'preview',
  rows_total  INT UNSIGNED NOT NULL DEFAULT 0,
  rows_new    INT UNSIGNED NOT NULL DEFAULT 0,
  rows_update INT UNSIGNED NOT NULL DEFAULT 0,
  rows_skip   INT UNSIGNED NOT NULL DEFAULT 0,
  rows_error  INT UNSIGNED NOT NULL DEFAULT 0,
  created_by  VARCHAR(100) NOT NULL,
  created_at  DATETIME NOT NULL DEFAULT UTC_TIMESTAMP(),
  applied_at  DATETIME NULL,
  undone_at   DATETIME NULL,
  undone_by   VARCHAR(100) NULL,
  PRIMARY KEY (id),
  KEY idx_import_tenant (tenant_id, created_at),
  CONSTRAINT fk_import_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;

-- data holds the cleaned spreadsheet row (may include employee name/email) and is erased once the batch is applied, undone or cancelled.
-- before_json / after_json hold only the fields an update changed, so that an undo can restore them; they are erased when the batch is undone.
CREATE TABLE IF NOT EXISTS asset_import_rows (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  batch_id      INT UNSIGNED NOT NULL,
  row_no        INT UNSIGNED NOT NULL,
  hostname      VARCHAR(63)  NULL,
  serial_number VARCHAR(64)  NULL,
  action        ENUM('new','update','skip','error') NOT NULL,
  message       VARCHAR(300) NULL,
  asset_id      INT UNSIGNED NULL,
  data          TEXT NULL,
  before_json   TEXT NULL,
  after_json    TEXT NULL,
  PRIMARY KEY (id),
  KEY idx_import_rows_batch (batch_id, row_no),
  CONSTRAINT fk_import_row_batch FOREIGN KEY (batch_id) REFERENCES asset_import_batches(id) ON DELETE CASCADE
) ENGINE=InnoDB;
