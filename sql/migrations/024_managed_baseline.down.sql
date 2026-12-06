DROP TABLE IF EXISTS asset_deviations;
DROP TABLE IF EXISTS asset_licensed_software;
DROP TABLE IF EXISTS asset_baseline_changes;
DROP TABLE IF EXISTS asset_baseline;
ALTER TABLE asset_hardware DROP COLUMN IF EXISTS hostname_seen;
ALTER TABLE asset_hardware DROP COLUMN IF EXISTS os_name;
ALTER TABLE asset_hardware DROP COLUMN IF EXISTS serial_number;
ALTER TABLE asset_hardware DROP COLUMN IF EXISTS model;
ALTER TABLE asset_hardware DROP COLUMN IF EXISTS manufacturer;
