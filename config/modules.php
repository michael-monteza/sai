<?php
// Module registry (2.4.0). The single source of truth for what can be licensed.
//
//  core      Foundation: always on, never licensed. A permission whose area is listed here (and that no module claims) is core.
//  modules   Licensable modules. A module owns permissions by pattern: "area.action" (exact), "area.sub.*" or "area.*" (prefix). For a permission the most specific
//            matching pattern wins; every module that holds that pattern grants it (any one of them being on is enough).
//              pack        the pack it is sold in (AI+, Discovery+, Assets+, Security+, Compliance+, add-ons)
//              legacy      the 2.3.x module switch it replaces. Old switches and v1 licence files that name it still work: they expand to the modules listing it.
//              depends     modules that must also be licensed       needs_any   at least one of these must be licensed
//              features    named parts inside the module that a licence can restrict (omitted in a licence = all of them)
//              scan        agent scan categories the module owns (enforced in the agent configuration and at ingest in a later step)
//  presets   Bundles used by tools/licence-issue.php. They are NOT known to the server: a licence file always lists every module it grants.
//  limits    Counted limits a licence can carry (null = unlimited).
// A company's switches live in tenant_modules and can only narrow what a licence grants. With no licence file a company keeps every module (upgraded installs) unless
// its "licence required" flag is set, in which case it has Foundation only until a licence is installed.
return [
    'core' => [
        'label' => 'Foundation',
        'about' => 'Dashboard, sign-in, users, companies, audit log, settings, the licence page, agent enrollment and downloads, and the agent device record with its minimum identity.',
        'areas' => ['dashboard', 'users', 'tenants', 'audit', 'monitoring', 'retention', 'settings', 'collectors'],
    ],

    'modules' => [
        'ai_shadow' => ['pack' => 'ai-plus', 'legacy' => 'shadow_ai', 'label' => 'Shadow AI',
            'about' => 'AI register, domain discovery, adoption, risk matrix and scoring, AI usage. Always includes agent discovery.',
            'permissions' => ['inventory.*', 'registry.*', 'discovery.*', 'adoption.*'], 'depends' => ['asset_discovery'], 'needs_any' => [], 'features' => [], 'scan' => ['connections']],
        'ai_governance' => ['pack' => 'ai-plus', 'legacy' => 'governance', 'label' => 'AI governance',
            'about' => 'AI usage policies, access requests and ISO/IEC 42001 readiness.',
            'permissions' => ['governance.*', 'iso.*'], 'depends' => [], 'needs_any' => [], 'features' => [], 'scan' => []],

        'asset_discovery' => ['pack' => 'discovery-plus', 'legacy' => 'assets', 'label' => 'Asset discovery',
            'about' => 'Discovered assets from agents and scans, the review queue and matching, and agent devices.',
            'permissions' => ['assets.read', 'assets.write', 'workstations.*'], 'depends' => [], 'needs_any' => [], 'features' => [], 'scan' => ['identity']],
        'network_mapping' => ['pack' => 'discovery-plus', 'legacy' => 'assets', 'label' => 'Network mapping',
            'about' => 'Network discovery, SNMP, VMware, IP address management, asset and network maps, dependencies.',
            'permissions' => ['assets.network.*'], 'depends' => ['asset_discovery'], 'needs_any' => [], 'features' => [], 'scan' => ['network']],
        'detail_hardware' => ['pack' => 'discovery-plus', 'legacy' => 'assets', 'label' => 'Hardware details',
            'about' => 'CPU, memory, BIOS, machine type and disks per device.',
            'permissions' => [], 'depends' => [], 'needs_any' => ['asset_discovery', 'asset_management'], 'features' => [], 'scan' => ['hardware']],
        'detail_software' => ['pack' => 'discovery-plus', 'legacy' => 'assets', 'label' => 'Software details',
            'about' => 'Installed software and versions per device.',
            'permissions' => [], 'depends' => [], 'needs_any' => ['asset_discovery', 'asset_management'], 'features' => [], 'scan' => ['software']],
        'detail_identity' => ['pack' => 'discovery-plus', 'legacy' => 'assets', 'label' => 'Identity details',
            'about' => 'Domain, operating system and build, manufacturer and model per device (the minimum identity is always on).',
            'permissions' => [], 'depends' => [], 'needs_any' => ['asset_discovery', 'asset_management'], 'features' => [], 'scan' => ['identity']],
        'detail_connections' => ['pack' => 'discovery-plus', 'legacy' => 'assets', 'label' => 'Connections and dependencies',
            'about' => 'Network adapters and connections between devices.',
            'permissions' => [], 'depends' => [], 'needs_any' => ['asset_discovery', 'asset_management'], 'features' => [], 'scan' => ['connections', 'network']],
        'business_services' => ['pack' => 'discovery-plus', 'legacy' => 'services', 'label' => 'Business services',
            'about' => 'Business services, their applications and components, bound to devices.',
            'permissions' => ['services.*'], 'depends' => [], 'needs_any' => ['asset_discovery', 'asset_management'], 'features' => [], 'scan' => []],

        'asset_management' => ['pack' => 'assets-plus', 'legacy' => 'assets', 'label' => 'Asset management',
            'about' => 'Managed register: adopt, create and import assets, tags, types, sites and racks, baselines and deviations.',
            'permissions' => ['assets.read', 'assets.write', 'assets.import', 'assets.baseline.*'], 'depends' => [], 'needs_any' => [], 'features' => [], 'scan' => []],
        'asset_lifecycle' => ['pack' => 'assets-plus', 'legacy' => 'assets', 'label' => 'Lifecycle and procurement',
            'about' => 'Lifecycle documents, warranty and end of life, purchasing, renewals and financial data.',
            'permissions' => ['assets.lifecycle', 'assets.financial.*'], 'depends' => ['asset_management'], 'needs_any' => [], 'features' => [], 'scan' => []],

        'detail_security' => ['pack' => 'security-plus', 'legacy' => 'security', 'label' => 'Security details',
            'about' => 'Security posture, patches, certificates, exposed ports and privileged services.',
            'permissions' => ['security.*', 'assets.security.*'], 'depends' => [], 'needs_any' => ['asset_discovery', 'asset_management'], 'features' => [], 'scan' => ['security', 'certificates', 'ports']],
        'detail_services' => ['pack' => 'security-plus', 'legacy' => 'services', 'label' => 'Services details',
            'about' => 'Discovered services per device, server roles and shares.',
            'permissions' => ['services.*'], 'depends' => [], 'needs_any' => ['asset_discovery', 'asset_management'], 'features' => [], 'scan' => ['services', 'roles']],
        'detail_accounts' => ['pack' => 'accounts-plus', 'legacy' => 'assets', 'label' => 'Accounts',
            'about' => 'Local accounts and local administrators per device.',
            'permissions' => ['assets.identity.*'], 'depends' => [], 'needs_any' => ['asset_discovery', 'asset_management'], 'features' => [], 'scan' => ['accounts']],

        'compliance' => ['pack' => 'compliance-plus', 'legacy' => 'governance', 'label' => 'Compliance',
            'about' => 'NIST AI RMF and CSF 2.0, Data Privacy Act readiness, privacy registers, incident register, risk register and evidence packs.',
            'permissions' => ['compliance.*'], 'depends' => [], 'needs_any' => [], 'features' => ['frameworks', 'privacy', 'incidents', 'risks', 'evidence_packs'], 'scan' => []],

        'integrations' => ['pack' => 'integrations-plus', 'legacy' => 'integrations', 'label' => 'Integrations',
            'about' => 'SIEM, webhooks, API tokens and download bundles with keys.',
            'permissions' => ['integrations.*'], 'depends' => [], 'needs_any' => [], 'features' => [], 'scan' => []],
        'reports_plus' => ['pack' => 'reports-plus', 'legacy' => 'reports', 'label' => 'Reports and analytics',
            'about' => 'Reports, report builder, My Board and exports.',
            'permissions' => ['reports.*'], 'depends' => [], 'needs_any' => [], 'features' => [], 'scan' => []],
        'enterprise_access' => ['pack' => 'enterprise', 'legacy' => null, 'label' => 'Enterprise access controls',
            'about' => 'Single sign-on, MFA enforcement, custom roles and access reviews (added in later 2.4.0 phases).',
            'permissions' => [], 'depends' => [], 'needs_any' => [], 'features' => ['sso', 'mfa_enforcement', 'custom_roles', 'access_review'], 'scan' => []],
    ],

    'limits' => ['managed_assets', 'discovered_assets', 'collectors', 'users', 'api_tokens'],

    // Issuer presets (tools/licence-issue.php). Packs are the "+" bundles; editions combine them.
    'presets' => [
        'ai-plus'           => ['label' => 'AI+', 'modules' => ['ai_shadow', 'ai_governance']],
        'discovery-plus'    => ['label' => 'Discovery+', 'modules' => ['asset_discovery', 'network_mapping', 'detail_hardware', 'detail_software', 'detail_identity', 'detail_connections', 'business_services']],
        'assets-plus'       => ['label' => 'Assets+', 'modules' => ['asset_management', 'asset_lifecycle']],
        'security-plus'     => ['label' => 'Security+', 'modules' => ['asset_discovery', 'detail_security', 'detail_services']],
        'accounts-plus'     => ['label' => 'Accounts', 'modules' => ['asset_discovery', 'detail_accounts']],
        'compliance-plus'   => ['label' => 'Compliance+', 'modules' => ['compliance']],
        'integrations-plus' => ['label' => 'Integrations+', 'modules' => ['integrations']],
        'reports-plus'      => ['label' => 'Reports+', 'modules' => ['reports_plus']],
    ],
    'editions' => [
        'starter'      => ['label' => 'Starter', 'about' => 'Foundation plus one pack of the customer\'s choice (use --packs).', 'packs' => [], 'max_packs' => 1, 'extra' => []],
        'professional' => ['label' => 'Professional', 'about' => 'Foundation plus up to three packs, and Reports+.', 'packs' => [], 'max_packs' => 3, 'extra' => ['reports-plus']],
        'enterprise'   => ['label' => 'Enterprise', 'about' => 'Every pack, Integrations+, Reports+, Accounts and the enterprise access controls.',
            'packs' => ['ai-plus', 'discovery-plus', 'assets-plus', 'security-plus', 'accounts-plus', 'compliance-plus', 'integrations-plus', 'reports-plus'], 'max_packs' => null, 'extra' => [], 'modules' => ['enterprise_access']],
        'trial'        => ['label' => 'Trial', 'about' => 'AI+ and Discovery+ for evaluation, with small limits.', 'packs' => ['ai-plus', 'discovery-plus'], 'max_packs' => null, 'extra' => [],
            'limits' => ['managed_assets' => 25, 'collectors' => 5, 'users' => 5], 'trial_days' => 30, 'grace_days' => 0, 'after_expiry' => 'read_only'],
    ],
    // Compliance features an edition grants when the issuer is told the edition (omitted = all features of the module).
    'edition_features' => ['professional' => ['compliance' => ['frameworks', 'risks']]],
];
