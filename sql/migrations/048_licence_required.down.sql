-- Back to the 2.3.x switches: each old module takes the state of its main replacement; the new-only rows are removed.
INSERT IGNORE INTO tenant_modules (tenant_id, module, enabled, expires_at, updated_by)
SELECT t.tenant_id, m.o, t.enabled, t.expires_at, t.updated_by FROM tenant_modules t JOIN (
  SELECT 'asset_discovery' n, 'assets' o UNION ALL SELECT 'ai_shadow', 'shadow_ai' UNION ALL SELECT 'detail_services', 'services' UNION ALL SELECT 'ai_governance', 'governance'
  UNION ALL SELECT 'detail_security', 'security' UNION ALL SELECT 'reports_plus', 'reports'
) m ON m.n = t.module;
DELETE FROM tenant_modules WHERE module IN ('asset_discovery', 'network_mapping', 'detail_hardware', 'detail_software', 'detail_identity', 'detail_connections', 'asset_management', 'asset_lifecycle',
  'detail_accounts', 'ai_shadow', 'business_services', 'detail_services', 'ai_governance', 'compliance', 'detail_security', 'reports_plus', 'enterprise_access');
ALTER TABLE tenants DROP COLUMN IF EXISTS licence_required;
