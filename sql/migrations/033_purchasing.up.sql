-- Phase 4: hardware purchasing - asset requests with approval, purchase orders with lines, and receiving that creates in-stock assets.
-- Additive only. Money (estimated and unit cost) is only accepted and returned for roles holding assets.financial.read.
ALTER TABLE assets MODIFY source ENUM('agent','network','imported','purchase') NOT NULL DEFAULT 'agent';
ALTER TABLE assets ADD COLUMN IF NOT EXISTS po_line_id INT UNSIGNED NULL;

CREATE TABLE IF NOT EXISTS purchasing_counters (
  tenant_id INT UNSIGNED NOT NULL,
  kind      VARCHAR(10)  NOT NULL,
  next_no   INT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (tenant_id, kind),
  CONSTRAINT fk_pc_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS purchase_orders (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id     INT UNSIGNED NOT NULL,
  po_number     VARCHAR(40)  NOT NULL,
  supplier_id   INT UNSIGNED NULL,
  status        ENUM('draft','ordered','partial','received','cancelled') NOT NULL DEFAULT 'draft',
  order_date    DATE NULL,
  expected_date DATE NULL,
  notes         VARCHAR(500) NULL,
  created_by    VARCHAR(100) NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_po_number (tenant_id, po_number),
  CONSTRAINT fk_po_tenant   FOREIGN KEY (tenant_id)   REFERENCES tenants(id)   ON DELETE CASCADE,
  CONSTRAINT fk_po_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS purchase_order_lines (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  po_id        INT UNSIGNED NOT NULL,
  tenant_id    INT UNSIGNED NOT NULL,
  description  VARCHAR(200) NOT NULL,
  type_key     VARCHAR(40)  NULL,
  manufacturer VARCHAR(100) NULL,
  model        VARCHAR(150) NULL,
  quantity     SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  unit_cost    DECIMAL(12,2) NULL,
  received_qty SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY ix_pol_po (po_id),
  CONSTRAINT fk_pol_po FOREIGN KEY (po_id) REFERENCES purchase_orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS asset_requests (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id     INT UNSIGNED NOT NULL,
  req_number    VARCHAR(40)  NOT NULL,
  title         VARCHAR(150) NOT NULL,
  type_key      VARCHAR(40)  NULL,
  quantity      SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  est_cost      DECIMAL(12,2) NULL,
  department    VARCHAR(100) NULL,
  justification VARCHAR(500) NULL,
  needed_by     DATE NULL,
  status        ENUM('submitted','approved','rejected','ordered','fulfilled','cancelled') NOT NULL DEFAULT 'submitted',
  requested_by  VARCHAR(100) NOT NULL,
  decided_by    VARCHAR(100) NULL,
  decided_at    DATETIME NULL,
  decision_note VARCHAR(300) NULL,
  po_id         INT UNSIGNED NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_req_number (tenant_id, req_number),
  CONSTRAINT fk_req_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
  CONSTRAINT fk_req_po     FOREIGN KEY (po_id)     REFERENCES purchase_orders(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS po_receipts (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id   INT UNSIGNED NOT NULL,
  po_id       INT UNSIGNED NOT NULL,
  line_id     INT UNSIGNED NOT NULL,
  qty         SMALLINT UNSIGNED NOT NULL,
  received_on DATE NOT NULL,
  received_by VARCHAR(100) NOT NULL,
  note        VARCHAR(300) NULL,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_rcpt_po (po_id),
  CONSTRAINT fk_rcpt_po FOREIGN KEY (po_id) REFERENCES purchase_orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
