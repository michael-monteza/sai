DROP TABLE IF EXISTS lifecycle_document_items;
DROP TABLE IF EXISTS lifecycle_documents;
ALTER TABLE assets DROP COLUMN IF EXISTS lifecycle_status;
