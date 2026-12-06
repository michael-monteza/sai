-- Phase 0b: asset type taxonomy (categories and types live in config/asset_types.php). The old free-text assets.asset_type stays as the
-- display label so reports, lifecycle documents and imports keep working; type_key is the controlled value, filled by AssetTypes::backfill.
-- NULL type_key = Unclassified (text that matches no known type or alias).
ALTER TABLE assets ADD COLUMN IF NOT EXISTS type_key VARCHAR(40) NULL AFTER asset_type;
ALTER TABLE assets ADD INDEX IF NOT EXISTS idx_assets_type (tenant_id, type_key);
