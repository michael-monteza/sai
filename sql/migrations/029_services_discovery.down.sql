DROP TABLE IF EXISTS service_suggestions;
DROP TABLE IF EXISTS asset_roles;
ALTER TABLE tenants DROP COLUMN IF EXISTS roles_enabled;
