-- Licence required (2.4.0): a company with this flag and no licence file has Foundation only. Existing companies keep 0, so nothing changes for them.
ALTER TABLE tenants ADD COLUMN IF NOT EXISTS licence_required TINYINT(1) NOT NULL DEFAULT 0;

-- The 2.3.x module switches become switches for the modules that replace them (the registry in config/modules.php). A switch that was off stays off for each of them.
INSERT IGNORE INTO tenant_modules (tenant_id, module, enabled, expires_at, updated_by)
SELECT t.tenant_id, m.n, t.enabled, t.expires_at, t.updated_by FROM tenant_modules t JOIN (
  SELECT 'assets' o, 'asset_discovery' n UNION ALL SELECT 'assets', 'network_mapping' UNION ALL SELECT 'assets', 'detail_hardware' UNION ALL SELECT 'assets', 'detail_software'
  UNION ALL SELECT 'assets', 'detail_identity' UNION ALL SELECT 'assets', 'detail_connections' UNION ALL SELECT 'assets', 'asset_management' UNION ALL SELECT 'assets', 'asset_lifecycle'
  UNION ALL SELECT 'assets', 'detail_accounts' UNION ALL SELECT 'shadow_ai', 'ai_shadow' UNION ALL SELECT 'services', 'business_services' UNION ALL SELECT 'services', 'detail_services'
  UNION ALL SELECT 'governance', 'ai_governance' UNION ALL SELECT 'governance', 'compliance' UNION ALL SELECT 'integrations', 'integrations'
  UNION ALL SELECT 'security', 'detail_security' UNION ALL SELECT 'reports', 'reports_plus'
) m ON m.o = t.module;
DELETE FROM tenant_modules WHERE module IN ('assets', 'shadow_ai', 'services', 'governance', 'security', 'reports');
