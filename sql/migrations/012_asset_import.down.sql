DROP TABLE IF EXISTS asset_import_rows;
DROP TABLE IF EXISTS asset_import_batches;
ALTER TABLE assets DROP COLUMN IF EXISTS import_batch_id;
ALTER TABLE assets DROP COLUMN IF EXISTS notes;
ALTER TABLE assets DROP COLUMN IF EXISTS location;
