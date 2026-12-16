<?php
declare(strict_types=1);

namespace Saip;

/**
 * Read-only reporting over observed telemetry. Every query is tenant-scoped and bound by a day window.
 * Figures are observed DNS / connection events, not verified sessions or time spent.
 */
final class Reports
{
    public const LIMITATIONS = [
        'DNS events show that a hostname was resolved on a workstation, not that a session took place or how long it lasted.',
        'Event ID 3 records only the destination IP (and a hostname when available); it is optional and off by default.',
        'Only Windows workstations running Sysmon and an authorized collector are covered. Personal devices, mobile, browsers with encrypted DNS and unlisted tools are not.',
        'Activity on a workstation is not attributed to a person; figures are for governance and enablement, not employee monitoring.',
        'A hostname absent from the registry is not counted as AI usage until it is classified in Domain Discovery.',
    ];

    /** name => [title, description, columns key=>label] */
    public static function catalog(): array
    {
        return [
            'usage-by-service' => ['AI usage by service', 'Observed activity per registered AI service.', [
                'service_name' => 'Service', 'provider' => 'Provider', 'sanction_status' => 'Classification', 'dns_events' => 'DNS events',
                'connections' => 'Network connections', 'workstations' => 'Workstations', 'first_observed' => 'First observed (UTC)', 'last_observed' => 'Last observed (UTC)']],
            'sanctioned-vs-unsanctioned' => ['Sanctioned vs unsanctioned', 'Activity grouped by service classification.', [
                'sanction_status' => 'Classification', 'services' => 'Services observed', 'dns_events' => 'DNS events', 'workstations' => 'Workstations', 'share_pct' => 'Share of events %']],
            'top-domains' => ['Top domains', 'Most-observed registered domains.', [
                'domain' => 'Domain', 'service_name' => 'Service', 'sanction_status' => 'Classification', 'dns_events' => 'DNS events', 'workstations' => 'Workstations', 'last_observed' => 'Last observed (UTC)']],
            'network-activity' => ['Network activity (Event ID 3)', 'Connections matched to registered services.', [
                'service_name' => 'Service', 'destination_host' => 'Destination host', 'destination_port' => 'Port', 'match_basis' => 'Matched by', 'connections' => 'Connections', 'workstations' => 'Workstations', 'last_observed' => 'Last observed (UTC)']],
            'workstation-activity' => ['Workstation activity', 'Observed events per monitored workstation.', [
                'computer_name' => 'Computer', 'services' => 'AI services', 'dns_events' => 'DNS events', 'sanctioned_events' => 'Sanctioned events', 'unsanctioned_events' => 'Unsanctioned / under review events', 'last_observed' => 'Last observed (UTC)']],
            'discovery' => ['Domain discovery', 'Hostnames reported that are not in the registry.', [
                'domain' => 'Domain', 'status' => 'Status', 'hit_count' => 'Hits', 'workstations' => 'Workstations', 'first_seen' => 'First seen (UTC)', 'last_seen' => 'Last seen (UTC)']],
            'unmonitored-assets' => ['Managed assets not scanned', 'Managed devices without an authorized agent. AI use on them is not observed.', [
                'hostname' => 'Host name', 'asset_type' => 'Type', 'serial_number' => 'Serial number', 'department' => 'Department', 'business_unit' => 'Business unit',
                'location' => 'Location', 'source' => 'Source', 'agent' => 'Agent', 'last_seen' => 'Agent last seen (UTC)', 'added' => 'Added (UTC)']],
            'lifecycle-documents' => ['Lifecycle documents', 'Allocation, transfer, return, turnover, pull-out and disposal documents. No personal data.', [
                'document_number' => 'Document', 'doc_type' => 'Type', 'event_date' => 'Date', 'status' => 'Status', 'assets' => 'Assets', 'created_by' => 'Issued by', 'created_at' => 'Issued (UTC)']],
            'assets-by-lifecycle' => ['Assets by lifecycle status', 'Number of assets in each lifecycle status.', ['lifecycle_status' => 'Lifecycle status', 'assets' => 'Assets']],
            'software-inventory' => ['Installed software', 'Software reported by agents and scan files, with the number of devices that have it installed.', [
                'name' => 'Software', 'version' => 'Version', 'publisher' => 'Publisher', 'devices' => 'Devices']],
            'warranty-expiry' => ['Warranty expiry', 'Managed assets whose warranty has ended or ends within the chosen number of days.', [
                'asset_tag' => 'Asset tag', 'hostname' => 'Host name', 'asset_type' => 'Type', 'department' => 'Department', 'vendor' => 'Vendor', 'warranty_expiry' => 'Warranty ends', 'days_left' => 'Days left']],
            'contracts-ending' => ['Contracts ending', 'Contracts that have ended or end within the chosen number of days. No cost is shown.', [
                'title' => 'Contract', 'contract_type' => 'Type', 'supplier' => 'Supplier', 'contract_number' => 'Number', 'end_date' => 'Ends', 'days_left' => 'Days left', 'assets' => 'Assets covered']],
            'assets-by-supplier' => ['Assets by supplier', 'Number of assets and contracts per supplier.', ['supplier' => 'Supplier', 'assets' => 'Assets', 'contracts' => 'Contracts']],
            'asset-value-by-department' => ['Asset value by department', 'Purchase cost and book value (straight-line, calculated today) per department. Needs the financial permission.', [
                'department' => 'Department', 'assets' => 'Assets', 'priced' => 'Assets with a cost', 'cost' => 'Purchase cost', 'book_value' => 'Book value today']],
            'refresh-forecast' => ['Refresh forecast', 'Managed assets that reach end of life within the chosen number of days (end-of-life date, or in-service date plus useful life).', [
                'asset_tag' => 'Asset tag', 'hostname' => 'Host name', 'asset_type' => 'Type', 'department' => 'Department', 'end_of_life' => 'End of life', 'days_left' => 'Days left']],
            'unsupported-software' => ['Operating systems and software past or near end of support', 'Managed devices running an operating system or software whose vendor support has ended or ends within the chosen number of days. Reference dates: bundled list and your own entries; verify them with the vendor.', [
                'asset_tag' => 'Asset tag', 'hostname' => 'Host name', 'department' => 'Department', 'kind' => 'Kind', 'product' => 'Product', 'detail' => 'Found as', 'end_of_support' => 'End of support', 'days_left' => 'Days left']],
            'certificate-expiry' => ['Certificate expiry', 'Machine certificates (personal and web hosting stores) that have expired or expire within the chosen number of days. Needs the security permission.', [
                'hostname' => 'Host name', 'subject' => 'Subject', 'issuer' => 'Issuer', 'store' => 'Store', 'not_after' => 'Expires', 'days_left' => 'Days left', 'self_signed' => 'Self-signed']],
            'privileged-services' => ['Services running as privileged accounts', 'Running services that use LocalSystem or a named account instead of a low-privilege service account. Needs the security permission.', [
                'hostname' => 'Host name', 'service' => 'Service', 'display_name' => 'Display name', 'run_as' => 'Runs as', 'start_mode' => 'Starts']],
            'local-administrators' => ['Local administrators', 'Enabled local accounts with administrator rights, other than the built-in Administrator account. Account names are personal data: needs the identity permission, and the company must have account scanning switched on.', [
                'hostname' => 'Host name', 'account' => 'Account', 'account_type' => 'Type', 'password_required' => 'Password required', 'last_logon' => 'Last logon', 'last_seen' => 'Last seen (UTC)']],
            'exposed-ports' => ['Exposed risky ports','Devices listening on all addresses on remote-access or legacy ports (FTP, Telnet, RDP, VNC, SMB). Needs the security permission.', [
                'hostname' => 'Host name', 'port' => 'Port', 'what' => 'Usually', 'process' => 'Program', 'address' => 'Listening on']],
            'dependencies' => ['Device dependencies', 'Observed and manual links between devices: which device depends on which, and on what port.', [
                'from_host' => 'Depends on (from)', 'to_host' => 'Provider (to)', 'port' => 'Port', 'protocol' => 'Protocol', 'process' => 'Program', 'source' => 'Source', 'last_seen' => 'Last seen (UTC)']],
            'scan-problems' => ['Scan problems', 'Managed devices whose last scan of a category failed, plus devices not scanned for 7 days or more.', [
                'hostname' => 'Host name', 'problem' => 'Problem', 'category' => 'Category', 'reason' => 'Reason', 'last_run_at' => 'Last scan (UTC)', 'last_ok_at' => 'Last success (UTC)']],
            'collector-health' => ['Collector health', 'Status and sync state of each collector.', [
                'computer_name' => 'Computer', 'status' => 'Status', 'collector_version' => 'Version', 'last_seen' => 'Last seen (UTC)', 'config_version_applied' => 'Config version',
                'spool_depth' => 'Spool depth', 'failed_submissions' => 'Failed submissions', 'last_error' => 'Last error']],
            'compliance-controls' => ['Control status by framework', 'Every NIST AI RMF, NIST CSF 2.0 and NPC checklist control with its recorded status, owner, evidence and review dates. Needs the compliance permission.', [
                'framework' => 'Framework', 'ref' => 'Control', 'title' => 'Title', 'status' => 'Status', 'owner' => 'Owner', 'evidence' => 'Evidence', 'last_reviewed' => 'Last reviewed', 'next_review' => 'Next review', 'flag' => 'Flag']],
            'compliance-crosswalk' => ['Control crosswalk to ISO 42001', 'Each framework control with the ISO/IEC 42001 controls it relates to and how many of those are marked compliant. Needs the compliance permission.', [
                'framework' => 'Framework', 'ref' => 'Control', 'title' => 'Title', 'status' => 'Status', 'iso_controls' => 'Related ISO 42001 controls', 'iso_compliant' => 'ISO controls compliant']],
            'compliance-evidence' => ['Evidence freshness', 'Controls with recorded evidence and how old the last review is, flagging reviews overdue, evidence over a year old and evidence with no review date. Needs the compliance permission.', [
                'framework' => 'Framework', 'ref' => 'Control', 'title' => 'Title', 'status' => 'Status', 'evidence' => 'Evidence', 'last_reviewed' => 'Last reviewed', 'age_days' => 'Days since review', 'next_review' => 'Next review', 'flag' => 'Flag']],
            'incident-log' => ['Incident log', 'Security incidents and personal data breaches with dates, severity, counts and the state of the NPC notification. Counts only, no details of people. Needs the compliance permission.', [
                'reference' => 'Reference', 'title' => 'Incident', 'kind' => 'Kind', 'severity' => 'Severity', 'status' => 'Status', 'aware_at' => 'Aware (UTC)', 'affected_count' => 'People affected', 'npc_required' => 'NPC notice needed', 'npc_notified_at' => 'NPC notified (UTC)', 'clock' => 'Notification clock']],
            'risk-register' => ['Risk register', 'Risks with likelihood, impact, treatment, residual score, owner, due date and acceptance. Needs the compliance permission.', [
                'reference' => 'Reference', 'title' => 'Risk', 'category' => 'Category', 'inherent' => 'Inherent score', 'treatment' => 'Treatment', 'residual' => 'Residual score', 'status' => 'Status', 'owner' => 'Owner', 'due_date' => 'Due', 'flag' => 'Flag']],
            'privacy-inventory' => ['Personal data in AI services', 'AI services recorded as handling personal data: types, purpose, lawful basis, retention, transfers abroad, vendor and assessment status. Needs the compliance permission.', [
                'service_name' => 'Service', 'provider' => 'Provider', 'data_class' => 'Data class', 'data_types' => 'Personal data types', 'sensitive' => 'Sensitive', 'purpose' => 'Purpose', 'lawful_basis' => 'Lawful basis',
                'retention' => 'Retention', 'cross_border' => 'Transfers abroad', 'transfer_countries' => 'Countries', 'processor' => 'Vendor', 'dpa_status' => 'Agreement', 'pia_status' => 'Assessment', 'pia_next_review' => 'Next review']],
            'privacy-assessments' => ['Privacy impact assessment status', 'Every AI service handling personal data with the state of its privacy impact assessment, flagging missing and overdue ones. Needs the compliance permission.', [
                'service_name' => 'Service', 'pia_status' => 'Status', 'pia_outcome' => 'Outcome', 'pia_date' => 'Assessed on', 'pia_next_review' => 'Next review', 'pia_reviewer' => 'Reviewer', 'pia_reference' => 'Reference', 'flag' => 'Flag']],
            'privacy-vendors' => ['Vendors and data processing agreements', 'Vendors that process personal data, where they are, and the state and dates of the written agreement. Needs the compliance permission.', [
                'name' => 'Vendor', 'country' => 'Country', 'dpa_status' => 'Agreement', 'dpa_signed_on' => 'Signed on', 'dpa_expires_on' => 'Ends on', 'reference' => 'Reference', 'services' => 'AI services', 'flag' => 'Flag']],
            'registry' => ['AI services & DNS registry', 'Registered services with their domains and matching rules.', [
                'service_name' => 'Service', 'provider' => 'Provider', 'sanction_status' => 'Classification', 'domain' => 'Domain', 'domain_type' => 'Domain type', 'matching_rule' => 'Matching', 'active' => 'Active', 'archived' => 'Archived']],
        ];
    }

    public static function days(mixed $v): int
    {
        $d = is_numeric($v) ? (int)$v : 30;
        return max(1, min(365, $d));
    }

    /** @return list<array<string,mixed>> */
    public static function rows(string $name, int $t, int $days): array
    {
        $since = 'UTC_TIMESTAMP() - INTERVAL ? DAY';
        switch ($name) {
            case 'usage-by-service':
                return Db::all("SELECT s.service_name, s.provider, s.sanction_status,
                        COALESCE(u.ev,0) dns_events, COALESCE(n.c,0) connections, COALESCE(u.ws,0) workstations, u.first_observed, u.last_observed
                    FROM ai_services s
                    LEFT JOIN (SELECT ai_service_id, COUNT(*) ev, COUNT(DISTINCT computer_name) ws, MIN(event_timestamp) first_observed, MAX(event_timestamp) last_observed
                               FROM ai_usage_events WHERE tenant_id = ? AND event_timestamp >= $since GROUP BY ai_service_id) u ON u.ai_service_id = s.id
                    LEFT JOIN (SELECT ai_service_id, COUNT(*) c FROM network_connection_events WHERE tenant_id = ? AND event_timestamp >= $since GROUP BY ai_service_id) n ON n.ai_service_id = s.id
                    WHERE s.tenant_id = ? AND s.archived = 0 AND (u.ev IS NOT NULL OR n.c IS NOT NULL)
                    ORDER BY dns_events DESC, s.service_name", [$t, $days, $t, $days, $t]);
            case 'sanctioned-vs-unsanctioned':
                $rows = Db::all("SELECT s.sanction_status, COUNT(DISTINCT s.id) services, COUNT(*) dns_events, COUNT(DISTINCT e.computer_name) workstations
                    FROM ai_usage_events e JOIN ai_services s ON s.id = e.ai_service_id
                    WHERE e.tenant_id = ? AND e.event_timestamp >= $since GROUP BY s.sanction_status ORDER BY dns_events DESC", [$t, $days]);
                $total = array_sum(array_column($rows, 'dns_events'));
                foreach ($rows as &$r) $r['share_pct'] = $total ? round($r['dns_events'] / $total * 100, 1) : 0;
                return $rows;
            case 'top-domains':
                return Db::all("SELECT e.query_domain domain, s.service_name, s.sanction_status, COUNT(*) dns_events, COUNT(DISTINCT e.computer_name) workstations, MAX(e.event_timestamp) last_observed
                    FROM ai_usage_events e JOIN ai_services s ON s.id = e.ai_service_id
                    WHERE e.tenant_id = ? AND e.event_timestamp >= $since GROUP BY e.query_domain, s.service_name, s.sanction_status ORDER BY dns_events DESC LIMIT 500", [$t, $days]);
            case 'network-activity':
                return Db::all("SELECT s.service_name, COALESCE(n.destination_host, n.destination_ip) destination_host, n.destination_port, n.match_basis,
                        COUNT(*) connections, COUNT(DISTINCT n.computer_name) workstations, MAX(n.event_timestamp) last_observed
                    FROM network_connection_events n LEFT JOIN ai_services s ON s.id = n.ai_service_id
                    WHERE n.tenant_id = ? AND n.event_timestamp >= $since GROUP BY s.service_name, destination_host, n.destination_port, n.match_basis ORDER BY connections DESC LIMIT 500", [$t, $days]);
            case 'workstation-activity':
                return Db::all("SELECT e.computer_name, COUNT(DISTINCT e.ai_service_id) services, COUNT(*) dns_events,
                        SUM(s.sanction_status = 'sanctioned') sanctioned_events, SUM(s.sanction_status <> 'sanctioned') unsanctioned_events, MAX(e.event_timestamp) last_observed
                    FROM ai_usage_events e JOIN ai_services s ON s.id = e.ai_service_id
                    WHERE e.tenant_id = ? AND e.event_timestamp >= $since GROUP BY e.computer_name ORDER BY dns_events DESC", [$t, $days]);
            case 'discovery':
                return Db::all("SELECT d.domain, d.status, d.hit_count, (SELECT COUNT(*) FROM discovered_domain_hosts h WHERE h.discovered_id = d.id) workstations, d.first_seen, d.last_seen
                    FROM discovered_domains d WHERE d.tenant_id = ? AND d.last_seen >= $since ORDER BY d.hit_count DESC LIMIT 1000", [$t, $days]);
            case 'unmonitored-assets':
                return Db::all("SELECT a.hostname, a.asset_type, a.serial_number, a.department, a.business_unit, a.location, a.source,
                        CASE WHEN c.id IS NULL THEN 'no agent' ELSE c.status END agent, c.last_seen, a.created_at added
                    FROM assets a LEFT JOIN collectors c ON c.id = a.collector_id
                    WHERE a.tenant_id = ? AND a.state = 'managed' AND a.lifecycle_status NOT IN ('disposed','retired') AND (c.id IS NULL OR c.status <> 'authorized') ORDER BY a.hostname", [$t]);
            case 'lifecycle-documents':
                return Db::all("SELECT d.document_number, d.doc_type, d.event_date, d.status, COUNT(i.id) assets, d.created_by, d.created_at
                    FROM lifecycle_documents d LEFT JOIN lifecycle_document_items i ON i.document_id = d.id WHERE d.tenant_id = ? GROUP BY d.id ORDER BY d.id DESC LIMIT 5000", [$t]);
            case 'assets-by-lifecycle':
                return Db::all("SELECT lifecycle_status, COUNT(*) assets FROM assets WHERE tenant_id = ? AND state <> 'ignored' GROUP BY lifecycle_status ORDER BY assets DESC", [$t]);
            case 'software-inventory':
                return Db::all("SELECT s.name, s.version, s.publisher, COUNT(*) devices FROM asset_software s JOIN assets a ON a.id = s.asset_id
                    WHERE s.tenant_id = ? AND s.is_active = 1 AND a.state <> 'ignored' GROUP BY s.name, s.version, s.publisher ORDER BY devices DESC, s.name LIMIT 5000", [$t]);
            case 'warranty-expiry':
                return Db::all('SELECT id asset_id, asset_tag, hostname, asset_type, department, vendor, warranty_expiry, DATEDIFF(warranty_expiry, CURDATE()) days_left FROM assets
                    WHERE tenant_id = ? AND state = \'managed\' AND lifecycle_status NOT IN (\'disposed\',\'retired\') AND warranty_expiry IS NOT NULL AND warranty_expiry <= CURDATE() + INTERVAL ? DAY ORDER BY warranty_expiry LIMIT 5000', [$t, $days]);
            case 'contracts-ending':
                return Db::all('SELECT c.title, c.contract_type, s.name supplier, c.contract_number, c.end_date, DATEDIFF(c.end_date, CURDATE()) days_left, COUNT(ca.asset_id) assets
                    FROM contracts c LEFT JOIN suppliers s ON s.id = c.supplier_id LEFT JOIN contract_assets ca ON ca.contract_id = c.id
                    WHERE c.tenant_id = ? AND c.end_date IS NOT NULL AND c.renewal_status <> \'cancelled\' AND c.end_date <= CURDATE() + INTERVAL ? DAY GROUP BY c.id ORDER BY c.end_date LIMIT 5000', [$t, $days]);
            case 'assets-by-supplier':
                return Db::all('SELECT s.name supplier, (SELECT COUNT(*) FROM assets a WHERE a.supplier_id = s.id AND a.state <> \'ignored\') assets, (SELECT COUNT(*) FROM contracts c WHERE c.supplier_id = s.id) contracts
                    FROM suppliers s WHERE s.tenant_id = ? ORDER BY assets DESC, s.name', [$t]);
            case 'asset-value-by-department':
                $by = [];
                foreach (Db::all('SELECT department, cost, salvage_value, purchase_date, in_service_date, useful_life_months, depreciation_method FROM assets WHERE tenant_id = ? AND state = \'managed\' AND lifecycle_status NOT IN (\'disposed\',\'retired\')', [$t]) as $a) {
                    $d = $a['department'] ?: '(no department)'; $by[$d] ??= ['department' => $d, 'assets' => 0, 'priced' => 0, 'cost' => 0.0, 'book_value' => 0.0]; $by[$d]['assets']++;
                    if ($a['cost'] === null) continue;
                    $dep = \Saip\Modules\ProcurementModule::depreciation($a);
                    $by[$d]['priced']++; $by[$d]['cost'] += (float)$a['cost']; $by[$d]['book_value'] += (float)($dep['book_value'] ?? $a['cost']);
                }
                foreach ($by as &$r) { $r['cost'] = round($r['cost'], 2); $r['book_value'] = round($r['book_value'], 2); }
                unset($r); usort($by, static fn ($x, $y) => $y['cost'] <=> $x['cost']);
                return array_values($by);
            case 'unsupported-software':
                $o = Eol::overview($t); $out = [];
                foreach ([['os', 'Operating system'], ['software', 'Software']] as [$k, $lbl]) foreach ($o[$k] as $r) if ($r['days_left'] <= $days) $out[] = ['asset_id' => $r['asset_id'], 'asset_tag' => $r['asset_tag'], 'hostname' => $r['hostname'], 'department' => $r['department'], 'kind' => $lbl, 'product' => $r['product'], 'detail' => $r['detail'], 'end_of_support' => $r['date'], 'days_left' => $r['days_left']];
                usort($out, static fn ($x, $y) => $x['days_left'] <=> $y['days_left']);
                return array_slice($out, 0, 5000);
            case 'refresh-forecast':
                return Db::all('SELECT asset_id, asset_tag, hostname, asset_type, department, eol end_of_life, DATEDIFF(eol, CURDATE()) days_left FROM (
                        SELECT id asset_id, asset_tag, hostname, asset_type, department, COALESCE(end_of_life_date, IF(useful_life_months IS NOT NULL AND COALESCE(in_service_date, purchase_date) IS NOT NULL, DATE_ADD(COALESCE(in_service_date, purchase_date), INTERVAL useful_life_months MONTH), NULL)) eol
                        FROM assets WHERE tenant_id = ? AND state = \'managed\' AND lifecycle_status NOT IN (\'disposed\',\'retired\')) x
                    WHERE eol IS NOT NULL AND eol <= CURDATE() + INTERVAL ? DAY ORDER BY eol LIMIT 5000', [$t, $days]);
            case 'certificate-expiry':
                return Db::all('SELECT a.id asset_id, a.hostname, c.subject, c.issuer, c.store, c.not_after, DATEDIFF(c.not_after, CURDATE()) days_left, c.self_signed FROM asset_certificates c JOIN assets a ON a.id = c.asset_id
                    WHERE c.tenant_id = ? AND c.is_active = 1 AND a.state <> \'ignored\' AND c.store IN (\'LocalMachine\\\\My\', \'LocalMachine\\\\WebHosting\') AND c.not_after IS NOT NULL AND c.not_after <= CURDATE() + INTERVAL ? DAY ORDER BY c.not_after LIMIT 5000', [$t, $days]);
            case 'compliance-controls':
            case 'compliance-evidence':
            case 'compliance-crosswalk':
                $iso = array_column(Db::all('SELECT control_code, compliant FROM iso_controls WHERE tenant_id = ?', [$t]), 'compliant', 'control_code');
                $out = [];
                foreach (array_keys(Compliance::frameworks()) as $fw) {
                    $f = Compliance::framework($t, $fw);
                    foreach ($f['controls'] as $c) {
                        $age = $c['last_reviewed'] ? (int)floor((time() - strtotime($c['last_reviewed'] . ' UTC')) / 86400) : null;
                        $flag = $c['review_overdue'] ? 'Review overdue' : ($c['evidence_stale'] ? 'Evidence over a year old' : (($c['evidence'] && !$c['last_reviewed']) ? 'No review date' : ($c['status'] === 'not_started' ? 'Not started' : '')));
                        if ($name === 'compliance-controls') $out[] = ['framework' => $f['short'], 'ref' => $c['ref'], 'title' => $c['title'], 'status' => $c['status'], 'owner' => $c['owner'], 'evidence' => $c['evidence'], 'last_reviewed' => $c['last_reviewed'], 'next_review' => $c['next_review'], 'flag' => $flag];
                        elseif ($name === 'compliance-evidence') { if ($c['evidence'] || $c['last_reviewed']) $out[] = ['framework' => $f['short'], 'ref' => $c['ref'], 'title' => $c['title'], 'status' => $c['status'], 'evidence' => $c['evidence'], 'last_reviewed' => $c['last_reviewed'], 'age_days' => $age, 'next_review' => $c['next_review'], 'flag' => $flag]; }
                        else { $ok = count(array_filter($c['iso'], static fn ($k) => (int)($iso[$k] ?? 0) === 1)); $out[] = ['framework' => $f['short'], 'ref' => $c['ref'], 'title' => $c['title'], 'status' => $c['status'], 'iso_controls' => implode(', ', $c['iso']), 'iso_compliant' => $c['iso'] ? "$ok of " . count($c['iso']) : '-']; }
                    }
                }
                return $out;
            case 'incident-log':
                return array_map(static fn ($r) => ['reference' => $r['reference'], 'title' => $r['title'], 'kind' => $r['kind'], 'severity' => $r['severity'], 'status' => $r['status'], 'aware_at' => $r['aware_at'], 'affected_count' => $r['affected_count'], 'npc_required' => $r['npc_required'], 'npc_notified_at' => $r['npc_notified_at'], 'clock' => $r['clock']], Incidents::list($t));
            case 'risk-register':
                return array_map(static fn ($r) => ['reference' => $r['reference'], 'title' => $r['title'], 'category' => $r['category'], 'inherent' => $r['inherent'], 'treatment' => $r['treatment'], 'residual' => $r['residual'], 'status' => $r['status'],
                    'owner' => $r['owner'], 'due_date' => $r['due_date'], 'flag' => $r['treatment_overdue'] ? 'Treatment overdue' : ($r['review_overdue'] ? 'Acceptance review overdue' : ($r['accepted_high'] ? 'Accepted at high level' : ''))], RiskRegister::list($t));
            case 'privacy-inventory':
                return array_map(static fn ($r) => ['service_name' => $r['service_name'], 'provider' => $r['provider'], 'data_class' => $r['data_class'], 'data_types' => $r['data_types'], 'sensitive' => $r['sensitive_data'] ? 'Yes' : 'No', 'purpose' => $r['purpose'],
                    'lawful_basis' => $r['lawful_basis'], 'retention' => $r['retention'], 'cross_border' => $r['cross_border'] ? 'Yes' : 'No', 'transfer_countries' => $r['transfer_countries'], 'processor' => $r['processor_name'], 'dpa_status' => $r['dpa_status'],
                    'pia_status' => $r['pia_status'], 'pia_next_review' => $r['pia_next_review']], array_values(array_filter(Privacy::services($t), static fn ($r) => $r['in_scope'])));
            case 'privacy-assessments':
                return array_map(static fn ($r) => ['service_name' => $r['service_name'], 'pia_status' => $r['pia_status'], 'pia_outcome' => $r['pia_outcome'], 'pia_date' => $r['pia_date'], 'pia_next_review' => $r['pia_next_review'],
                    'pia_reviewer' => $r['pia_reviewer'], 'pia_reference' => $r['pia_reference'], 'flag' => $r['pia_overdue'] ? 'Review overdue' : ($r['pia_gap'] ? 'No completed assessment' : '')], array_values(array_filter(Privacy::services($t), static fn ($r) => $r['in_scope'] || $r['pia_overdue'])));
            case 'privacy-vendors':
                $today = gmdate('Y-m-d');
                return array_map(static fn ($p) => ['name' => $p['name'], 'country' => $p['country'], 'dpa_status' => $p['dpa_status'], 'dpa_signed_on' => $p['dpa_signed_on'], 'dpa_expires_on' => $p['dpa_expires_on'], 'reference' => $p['reference'], 'services' => $p['services'],
                    'flag' => ($p['dpa_status'] === 'expired' || ($p['dpa_expires_on'] && $p['dpa_expires_on'] < $today)) ? 'Agreement expired' : (in_array($p['dpa_status'], ['none', 'requested'], true) ? 'No signed agreement' : '')], Privacy::processors($t));
            case 'privileged-services':
                return Db::all('SELECT a.id asset_id, a.hostname, s.name service, s.display_name, s.run_as, s.start_mode FROM asset_services s JOIN assets a ON a.id = s.asset_id
                    WHERE s.tenant_id = ? AND s.is_active = 1 AND s.state = \'Running\' AND a.state <> \'ignored\' AND s.run_as IS NOT NULL AND LOWER(s.run_as) NOT IN (\'nt authority\\\\localservice\', \'nt authority\\\\networkservice\', \'localservice\', \'networkservice\')
                    ORDER BY (LOWER(s.run_as) = \'localsystem\'), a.hostname, s.name LIMIT 5000', [$t]);
            case 'local-administrators':
                return Db::all("SELECT a.id asset_id, a.hostname, c.name account, c.account_type, c.password_required, c.last_logon, c.last_seen FROM asset_accounts c JOIN assets a ON a.id = c.asset_id
                    WHERE c.tenant_id = ? AND c.is_active = 1 AND c.is_admin = 1 AND COALESCE(c.is_enabled, 1) = 1 AND a.state <> 'ignored' AND SUBSTRING_INDEX(LOWER(c.name), CHAR(92), -1) <> 'administrator'
                    ORDER BY a.hostname, c.name LIMIT 5000", [$t]);
            case 'exposed-ports':
                $risky = ['21' => 'FTP', '23' => 'Telnet', '445' => 'SMB file sharing', '3389' => 'Remote Desktop', '5900' => 'VNC'];
                $out = [];
                foreach (Db::all('SELECT a.id asset_id, a.hostname, i.name, i.detail FROM asset_inventory_items i JOIN assets a ON a.id = i.asset_id WHERE a.tenant_id = ? AND i.kind = \'port\' AND a.state <> \'ignored\' ORDER BY a.hostname', [$t]) as $r) {
                    $port = (string)preg_replace('~^[A-Za-z]+/~', '', (string)$r['name']); $d = json_decode((string)$r['detail'], true) ?: [];
                    if (isset($risky[$port]) && in_array($d[0] ?? '', ['0.0.0.0', '::', '*'], true)) $out[] = ['asset_id' => $r['asset_id'], 'hostname' => $r['hostname'], 'port' => (int)$port, 'what' => $risky[$port], 'process' => $d[1] ?? '', 'address' => $d[0]];
                }
                return $out;
            case 'dependencies':
                return Db::all('SELECT f.hostname from_host, o.hostname to_host, e.port, e.protocol, e.process_name process, e.source, e.last_seen FROM dependency_edges e
                    JOIN assets f ON f.id = e.from_asset_id JOIN assets o ON o.id = e.to_asset_id WHERE e.tenant_id = ? ORDER BY f.hostname, o.hostname LIMIT 5000', [$t]);
            case 'scan-problems':
                $failed = Db::all("SELECT a.id asset_id, a.hostname, 'Failed' problem, s.category, s.reason, s.last_run_at, s.last_ok_at FROM asset_scan_status s JOIN assets a ON a.id = s.asset_id WHERE a.tenant_id = ? AND a.state = 'managed' AND s.status = 'failed' ORDER BY a.hostname, s.category", [$t]);
                $stale = Db::all("SELECT a.id asset_id, a.hostname, 'Not scanned for 7 days or more' problem, NULL category, NULL reason, MAX(s.last_run_at) last_run_at, MAX(s.last_ok_at) last_ok_at FROM asset_scan_status s JOIN assets a ON a.id = s.asset_id
                    WHERE a.tenant_id = ? AND a.state = 'managed' GROUP BY a.id HAVING MAX(s.last_run_at) < UTC_TIMESTAMP() - INTERVAL 7 DAY ORDER BY a.hostname", [$t]);
                return array_merge($failed, $stale);
            case 'collector-health':
                return Db::all('SELECT computer_name, status, collector_version, last_seen, config_version_applied, spool_depth, failed_submissions, last_error
                    FROM collectors WHERE tenant_id = ? ORDER BY computer_name', [$t]);
            case 'registry':
                return Db::all('SELECT s.service_name, s.provider, s.sanction_status, d.domain, d.domain_type, d.matching_rule, d.active, s.archived
                    FROM ai_services s LEFT JOIN ai_domains d ON d.ai_service_id = s.id WHERE s.tenant_id = ? ORDER BY s.service_name, d.domain', [$t]);
        }
        throw new ApiException(404, 'not_found', 'Unknown report.');
    }

    /** Dashboard summary: KPIs, trend, top services, coverage and limitations. */
    public static function summary(int $t, int $days): array
    {
        $since = 'UTC_TIMESTAMP() - INTERVAL ? DAY';
        $cls = Db::all("SELECT s.sanction_status st, COUNT(*) ev, COUNT(DISTINCT e.computer_name) ws FROM ai_usage_events e JOIN ai_services s ON s.id = e.ai_service_id
            WHERE e.tenant_id = ? AND e.event_timestamp >= $since GROUP BY st", [$t, $days]);
        $ev = ['sanctioned' => 0, 'unsanctioned' => 0, 'under_review' => 0, 'excluded' => 0];
        foreach ($cls as $r) $ev[$r['st']] = (int)$r['ev'];
        $total = array_sum($ev);
        $tot = Db::one("SELECT COUNT(DISTINCT computer_name) ws, MAX(event_timestamp) last_event FROM ai_usage_events WHERE tenant_id = ? AND event_timestamp >= $since", [$t, $days]);
        $col = Db::one("SELECT SUM(status = 'authorized') authorized, SUM(status = 'authorized' AND last_seen >= UTC_TIMESTAMP() - INTERVAL 15 MINUTE) online,
                SUM(status = 'authorized' AND spool_depth > 0) buffering FROM collectors WHERE tenant_id = ?", [$t]);
        $authorized = (int)($col['authorized'] ?? 0);
        return [
            'days' => $days,
            'totals' => [
                'dns_events' => $total, 'workstations_with_activity' => (int)$tot['ws'], 'last_event' => $tot['last_event'],
                'sanctioned_events' => $ev['sanctioned'], 'unsanctioned_events' => $ev['unsanctioned'], 'under_review_events' => $ev['under_review'],
                'sanctioned_pct' => $total ? round($ev['sanctioned'] / $total * 100, 1) : null,
                'unsanctioned_pct' => $total ? round(($ev['unsanctioned'] + $ev['under_review']) / $total * 100, 1) : null,
                'network_connections' => (int)Db::val("SELECT COUNT(*) FROM network_connection_events WHERE tenant_id = ? AND event_timestamp >= $since", [$t, $days]),
                'new_discoveries' => (int)Db::val("SELECT COUNT(*) FROM discovered_domains WHERE tenant_id = ? AND status IN ('new','under_review')", [$t]),
            ],
            'trend' => Db::all("SELECT DATE(e.event_timestamp) d, SUM(s.sanction_status = 'sanctioned') sanctioned, SUM(s.sanction_status <> 'sanctioned') unsanctioned
                FROM ai_usage_events e JOIN ai_services s ON s.id = e.ai_service_id WHERE e.tenant_id = ? AND e.event_timestamp >= $since GROUP BY d ORDER BY d", [$t, $days]),
            'top_services' => array_slice(self::rows('usage-by-service', $t, $days), 0, 8),
            'coverage' => [
                'authorized_collectors' => $authorized, 'online' => (int)($col['online'] ?? 0), 'buffering' => (int)($col['buffering'] ?? 0),
                'network_events_enabled' => DomainRegistry::monitoring($t)['network_events'],
                'online_pct' => $authorized ? round((int)$col['online'] / $authorized * 100) : null,
            ],
            'limitations' => self::LIMITATIONS,
        ];
    }

    public static function retention(int $t): array
    {
        $s = ['retention_events_days' => 0, 'retention_discovery_days' => 0, 'retention_heartbeat_days' => 90];
        foreach (Db::all("SELECT setting_key, setting_value FROM settings WHERE tenant_id = ? AND setting_key LIKE 'retention\\_%'", [$t]) as $r) {
            if (isset($s[$r['setting_key']])) $s[$r['setting_key']] = (int)$r['setting_value'];
        }
        return $s;
    }

    public static function saveRetention(int $t, array $in): array
    {
        $s = self::retention($t);
        foreach ($s as $k => $_) {
            if (!array_key_exists($k, $in)) continue;
            if (!is_numeric($in[$k]) || (int)$in[$k] != $in[$k] || $in[$k] < 0 || $in[$k] > 3650) {
                throw new ApiException(422, 'validation_failed', "$k must be a whole number of days between 0 (keep forever) and 3650.", [$k => 'invalid']);
            }
            $s[$k] = (int)$in[$k];
            Db::run('INSERT INTO settings (tenant_id, setting_key, setting_value) VALUES (?,?,?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)', [$t, $k, (string)$s[$k]]);
        }
        return $s;
    }
}
