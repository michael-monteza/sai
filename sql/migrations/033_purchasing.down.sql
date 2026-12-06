DROP TABLE IF EXISTS po_receipts;
DROP TABLE IF EXISTS asset_requests;
DROP TABLE IF EXISTS purchase_order_lines;
DROP TABLE IF EXISTS purchase_orders;
DROP TABLE IF EXISTS purchasing_counters;
ALTER TABLE assets DROP COLUMN IF EXISTS po_line_id;
UPDATE assets SET source = 'imported' WHERE source = 'purchase';
ALTER TABLE assets MODIFY source ENUM('agent','network','imported') NOT NULL DEFAULT 'agent';
