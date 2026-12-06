DROP TABLE IF EXISTS asset_disposals;
DROP TABLE IF EXISTS asset_audit_items;
DROP TABLE IF EXISTS asset_audits;
DROP TABLE IF EXISTS stock_levels;
ALTER TABLE contracts DROP COLUMN IF EXISTS buyout_cost;
ALTER TABLE contracts DROP COLUMN IF EXISTS lease_end_action;
