UPDATE admin_users SET role = 'viewer' WHERE role IN ('asset_manager','security_analyst','compliance_officer','ai_governance_lead');
ALTER TABLE admin_users MODIFY COLUMN role ENUM('super_admin','it_admin','auditor','viewer') NOT NULL DEFAULT 'viewer';
ALTER TABLE tenants DROP COLUMN IF EXISTS separation_of_duties;
