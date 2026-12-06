-- Phase 7b: business services / applications / components and the devices that run them. parent_id builds the hierarchy
-- (service > application > component). A binding says "this device does this job (role) for this service", optionally with the port and process.
CREATE TABLE IF NOT EXISTS business_services (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id   INT UNSIGNED NOT NULL,
  parent_id   INT UNSIGNED NULL,
  name        VARCHAR(150) NOT NULL,
  kind        VARCHAR(20)  NOT NULL DEFAULT 'service',
  criticality VARCHAR(10)  NOT NULL DEFAULT 'medium',
  owner       VARCHAR(150) NULL,
  description VARCHAR(500) NULL,
  created_by  VARCHAR(100) NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_bsvc_name (tenant_id, name),
  KEY idx_bsvc_parent (parent_id),
  CONSTRAINT fk_bsvc_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
  CONSTRAINT fk_bsvc_parent FOREIGN KEY (parent_id) REFERENCES business_services(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS service_bindings (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id     INT UNSIGNED NOT NULL,
  service_id    INT UNSIGNED NOT NULL,
  asset_id      INT UNSIGNED NOT NULL,
  role          VARCHAR(20)  NOT NULL DEFAULT 'application',
  port          SMALLINT UNSIGNED NULL,
  process       VARCHAR(100) NULL,
  source        VARCHAR(12)  NOT NULL DEFAULT 'manual',
  suggestion_id INT UNSIGNED NULL,
  created_by    VARCHAR(100) NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_bind (service_id, asset_id, role),
  KEY idx_bind_asset (asset_id),
  CONSTRAINT fk_bind_service FOREIGN KEY (service_id) REFERENCES business_services(id) ON DELETE CASCADE,
  CONSTRAINT fk_bind_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
