-- ITAM details on the asset record (Phase 9a). Status, assigned user and location stay controlled by lifecycle documents.
ALTER TABLE tenants ADD COLUMN IF NOT EXISTS asset_tag_prefix VARCHAR(12) NOT NULL DEFAULT 'AST';
ALTER TABLE tenants ADD COLUMN IF NOT EXISTS asset_tag_next   INT UNSIGNED NOT NULL DEFAULT 1;

ALTER TABLE assets ADD COLUMN IF NOT EXISTS asset_tag           VARCHAR(40)  NULL AFTER hostname;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS barcode             VARCHAR(100) NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS rfid                VARCHAR(100) NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS subtype             VARCHAR(60)  NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS catalog_item        VARCHAR(150) NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS part_number         VARCHAR(100) NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS owner               VARCHAR(150) NULL;   -- accountable person or team; the assigned user is the custodian
ALTER TABLE assets ADD COLUMN IF NOT EXISTS cost_center         VARCHAR(60)  NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS site                VARCHAR(100) NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS room                VARCHAR(100) NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS environment         VARCHAR(30)  NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS use_policy          VARCHAR(40)  NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS service_level       VARCHAR(40)  NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS sensitivity         VARCHAR(30)  NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS security_risk       VARCHAR(20)  NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS regulatory_risk     VARCHAR(20)  NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS under_change_control TINYINT(1)  NOT NULL DEFAULT 0;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS in_service_date     DATE NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS useful_life_months  SMALLINT UNSIGNED NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS end_of_life_date    DATE NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS retired_date        DATE NULL;           -- set when a disposal document is issued, never typed
ALTER TABLE assets ADD COLUMN IF NOT EXISTS warranty_start      DATE NULL;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS warranty_term_months SMALLINT UNSIGNED NULL;

ALTER TABLE assets ADD UNIQUE INDEX IF NOT EXISTS uq_asset_tag (tenant_id, asset_tag);
