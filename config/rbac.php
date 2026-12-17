<?php
// Role-based access control. A role lists the permissions it holds ("area.action"); "*" is everything and "area.*" every action in an area.
// Add a permission to a role here and guard the route with RequirePermission('area.action'). Users-management scope rules
// (an it_admin only manages their own company and never a higher role) are enforced in the Users module.
return [
    'roles' => [
        'super_admin' => ['label' => 'Platform administrator', 'rank' => 4, 'permissions' => ['*']],
        'it_admin'    => ['label' => 'IT administrator', 'rank' => 3, 'permissions' => [
            'dashboard.read', 'inventory.*', 'registry.*', 'discovery.*', 'workstations.*', 'assets.*', 'collectors.*', 'monitoring.write', 'retention.write',
            'governance.*', 'iso.*', 'compliance.*', 'adoption.*', 'security.*', 'reports.*', 'audit.read', 'users.*', 'integrations.*', 'services.*']],
        'auditor'     => ['label' => 'Auditor (read-only + audit)', 'rank' => 2, 'permissions' => [
            'dashboard.read', 'inventory.read', 'registry.read', 'discovery.read', 'workstations.read', 'assets.read', 'collectors.read', 'governance.read',
            'iso.read', 'compliance.read', 'adoption.read', 'reports.read', 'audit.read', 'services.read', 'security.read']],
        'viewer'      => ['label' => 'Management viewer', 'rank' => 1, 'permissions' => [
            'dashboard.read', 'inventory.read', 'registry.read', 'discovery.read', 'workstations.read', 'assets.read', 'collectors.read', 'governance.read',
            'iso.read', 'compliance.read', 'adoption.read', 'reports.read', 'services.read']],
        // Role templates for the module packs (2.4.0). Each holds read access to the Foundation pages and full access only to its own area; a permission of a module the company has not licensed stays dormant.
        'asset_manager' => ['label' => 'Asset manager', 'rank' => 2, 'permissions' => [
            'dashboard.read', 'workstations.*', 'assets.*', 'collectors.read', 'services.*', 'reports.read', 'integrations.read']],
        'security_analyst' => ['label' => 'Security analyst', 'rank' => 2, 'permissions' => [
            'dashboard.read', 'workstations.read', 'assets.read', 'assets.security.read', 'assets.identity.read', 'security.*', 'collectors.read', 'services.read', 'discovery.read', 'inventory.read', 'registry.read', 'reports.read', 'compliance.read', 'audit.read']],
        'compliance_officer' => ['label' => 'Compliance officer', 'rank' => 2, 'permissions' => [
            'dashboard.read', 'compliance.*', 'governance.read', 'iso.read', 'inventory.read', 'registry.read', 'assets.read', 'collectors.read', 'security.read', 'reports.*', 'audit.read']],
        'ai_governance_lead' => ['label' => 'AI governance lead', 'rank' => 2, 'permissions' => [
            'dashboard.read', 'inventory.*', 'registry.*', 'discovery.*', 'adoption.*', 'governance.*', 'iso.*', 'compliance.read', 'collectors.read', 'workstations.read', 'reports.read']],
    ],
    'password_min_length' => 12,
    'max_failed_logins' => 5,
    'lockout_minutes' => 15,
    'idle_timeout_minutes' => 60,
    'absolute_timeout_hours' => 12,
];
