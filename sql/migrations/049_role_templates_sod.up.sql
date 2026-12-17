-- 2.4.0 P4: four role templates for the module packs, and an optional separation-of-duties switch per company (off by default).
ALTER TABLE admin_users MODIFY COLUMN role ENUM('super_admin','it_admin','auditor','viewer','asset_manager','security_analyst','compliance_officer','ai_governance_lead') NOT NULL DEFAULT 'viewer';
ALTER TABLE tenants ADD COLUMN IF NOT EXISTS separation_of_duties TINYINT(1) NOT NULL DEFAULT 0;
