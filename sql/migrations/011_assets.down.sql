DROP TABLE IF EXISTS assets;
ALTER TABLE collectors DROP COLUMN IF EXISTS machine_guid;
ALTER TABLE collectors DROP COLUMN IF EXISTS serial_number;
