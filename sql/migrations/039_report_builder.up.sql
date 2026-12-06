-- Release C4: saved report definitions over the existing report catalogue, and tiles pinned to the company board.
CREATE TABLE IF NOT EXISTS saved_reports (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id  INT UNSIGNED NOT NULL,
  name       VARCHAR(100) NOT NULL,
  base       VARCHAR(60)  NOT NULL,
  columns    TEXT NOT NULL,
  filters    TEXT NOT NULL,
  sort_col   VARCHAR(60) NULL,
  sort_dir   ENUM('asc','desc') NOT NULL DEFAULT 'asc',
  row_limit  SMALLINT UNSIGNED NOT NULL DEFAULT 500,
  days       SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  created_by VARCHAR(100) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_sr_tenant (tenant_id),
  CONSTRAINT fk_sr_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS board_tiles (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id  INT UNSIGNED NOT NULL,
  report_id  INT UNSIGNED NOT NULL,
  title      VARCHAR(100) NOT NULL,
  kind       ENUM('count','sum','table') NOT NULL DEFAULT 'count',
  col        VARCHAR(60) NULL,
  position   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  created_by VARCHAR(100) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_bt_tenant (tenant_id, position),
  CONSTRAINT fk_bt_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
  CONSTRAINT fk_bt_report FOREIGN KEY (report_id) REFERENCES saved_reports(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
