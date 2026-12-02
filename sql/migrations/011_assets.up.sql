-- Asset register (Phase 1): one record per device, whatever found it. Agents (collectors) attach AI activity to an asset.
-- Additive only: collectors and employee_inventory are untouched, so the previous Workstations data keeps working.
ALTER TABLE collectors ADD COLUMN IF NOT EXISTS serial_number VARCHAR(64) NULL AFTER mac_address;
ALTER TABLE collectors ADD COLUMN IF NOT EXISTS machine_guid CHAR(36) NULL AFTER serial_number;

CREATE TABLE IF NOT EXISTS assets (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id          INT UNSIGNED NOT NULL,
  hostname           VARCHAR(63)  NOT NULL,
  serial_number      VARCHAR(64)  NULL,
  machine_guid       CHAR(36)     NULL,
  mac_address        CHAR(17)     NULL,
  asset_type         VARCHAR(40)  NOT NULL DEFAULT 'Workstation',
  os_name            VARCHAR(100) NULL,
  department         VARCHAR(100) NULL,
  business_unit      VARCHAR(100) NULL,
  employee_reference VARCHAR(100) NULL,
  employee_name      VARCHAR(150) NULL,          -- personal data: only shown to roles holding assets.pii.read
  employee_email     VARCHAR(190) NULL,          -- personal data: only shown to roles holding assets.pii.read
  state              ENUM('discovered','managed','ignored') NOT NULL DEFAULT 'discovered',
  source             ENUM('agent','network','imported')     NOT NULL DEFAULT 'agent',
  collector_id       INT UNSIGNED NULL,          -- the agent on this device, if any; AI usage is only observed through it
  created_at         DATETIME     NOT NULL DEFAULT UTC_TIMESTAMP(),
  updated_at         DATETIME     NULL,
  state_changed_at   DATETIME     NULL,
  state_changed_by   VARCHAR(100) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_asset_collector (collector_id),
  KEY idx_asset_state  (tenant_id, state),
  KEY idx_asset_host   (tenant_id, hostname),
  KEY idx_asset_serial (tenant_id, serial_number),
  KEY idx_asset_guid   (tenant_id, machine_guid),
  KEY idx_asset_mac    (tenant_id, mac_address),
  CONSTRAINT fk_asset_tenant    FOREIGN KEY (tenant_id)    REFERENCES tenants(id),
  CONSTRAINT fk_asset_collector FOREIGN KEY (collector_id) REFERENCES collectors(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Backfill: every existing collector becomes a Discovered asset carrying its department mapping. An administrator adopts it later.
INSERT INTO assets (tenant_id, hostname, mac_address, department, business_unit, employee_reference, state, source, collector_id)
SELECT c.tenant_id, c.computer_name, c.mac_address, i.department, i.business_unit, i.employee_reference, 'discovered', 'agent', c.id
FROM collectors c
LEFT JOIN employee_inventory i ON i.tenant_id = c.tenant_id AND i.computer_name = c.computer_name
WHERE NOT EXISTS (SELECT 1 FROM assets a WHERE a.collector_id = c.id);
