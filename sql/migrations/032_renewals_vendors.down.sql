DROP TABLE IF EXISTS contract_alerts_sent;
ALTER TABLE suppliers DROP COLUMN IF EXISTS next_review;
ALTER TABLE suppliers DROP COLUMN IF EXISTS risk;
ALTER TABLE suppliers DROP COLUMN IF EXISTS status;
ALTER TABLE suppliers DROP COLUMN IF EXISTS category;
ALTER TABLE contracts DROP COLUMN IF EXISTS renewed_on;
ALTER TABLE contracts DROP COLUMN IF EXISTS renewal_owner;
ALTER TABLE contracts DROP COLUMN IF EXISTS auto_renew;
ALTER TABLE contracts DROP COLUMN IF EXISTS renewal_status;
