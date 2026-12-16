<?php
// Licensable modules (Phase 0). A permission "area.action" belongs to the modules that list its area; areas that no module lists
// (dashboard, users, tenants, audit, monitoring, retention, settings) are the always-on core. A company's switches live in
// tenant_modules; with no row a module is ON, so existing companies keep everything. Add a module here, nothing else is needed.
return [
    'assets'       => ['label' => 'Assets & Workstations', 'about' => 'Asset register, import, network discovery, lifecycle, baseline, downloads.', 'areas' => ['assets', 'workstations', 'collectors']],
    'shadow_ai'    => ['label' => 'Shadow AI', 'about' => 'AI register, discovery of AI domains, adoption, collector reports.', 'areas' => ['inventory', 'registry', 'discovery', 'adoption', 'collectors']],
    'services'     => ['label' => 'Services discovery', 'about' => 'Detected services per device, with a queue to accept or dismiss; server roles and shares collection.', 'areas' => ['services']],
    'governance'   => ['label' => 'Governance & Compliance', 'about' => 'Policies, access requests, ISO 42001 controls, NIST and Data Privacy Act readiness.', 'areas' => ['governance', 'iso', 'compliance']],
    'integrations' => ['label' => 'Integrations', 'about' => 'SIEM, webhooks, API tokens and download bundles with keys.', 'areas' => ['integrations']],
    'security'     => ['label' => 'Security posture', 'about' => 'Fleet security pages: TPM, Secure Boot, firewall, antivirus, BitLocker and patches.', 'areas' => ['security']],
    'reports'      => ['label' => 'Reports', 'about' => 'Reports and exports.', 'areas' => ['reports']],
];
