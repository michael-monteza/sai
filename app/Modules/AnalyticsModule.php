<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{Adoption, ApiException, Audit, Db, Iso, Reports, Risk, ServiceRepo, Xlsx};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Slim\Routing\RouteCollectorProxy as Group;

/** Executive dashboard, adoption analytics, reports (JSON/CSV/XLSX) and retention settings. */
final class AnalyticsModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->get('/dashboard', [self::class, 'dashboard'])->add(new Need('dashboard.read'));
        $g->get('/dashboard/summary', [self::class, 'summary'])->add(new Need('reports.read'));
        $g->get('/adoption', [self::class, 'adoption'])->add(new Need('adoption.read'));
        $g->post('/adoption/settings', [self::class, 'adoptionSave'])->add(new Need('adoption.write'));
        $g->get('/export/adoption', [self::class, 'adoptionExport'])->add(new Need('adoption.read'));
        $g->get('/reports', [self::class, 'catalog'])->add(new Need('reports.read'));
        $g->get('/reports/{name:[a-z-]+}', [self::class, 'run'])->add(new Need('reports.read'));
        $g->get('/retention', [self::class, 'retention'])->add(new Need('reports.read'));
        $g->post('/retention', [self::class, 'retentionSave'])->add(new Need('retention.write'));
    }

    public function dashboard(Request $req, Response $res): Response
    {
        $t = $this->tid($req);
        $services = ServiceRepo::rows($t);
        $active = array_values(array_filter($services, static fn ($s) => (int)$s['active'] === 1 && $s['in_inventory']));
        $shadow = array_values(array_filter($active, static fn ($s) => $s['sanction_status'] === 'unsanctioned'));
        $byLevel = ['Low' => 0, 'Medium' => 0, 'High' => 0, 'Critical' => 0];
        foreach ($active as $s) $byLevel[Risk::level((int)$s['risk_score'], $t)]++;
        $sensitive = count(array_filter($active, static fn ($s) => (int)$s['events_30d'] > 0 && in_array($s['data_class'], ['Confidential', 'Restricted / PII'], true)));
        $col = Db::one("SELECT COUNT(*) total, COALESCE(SUM(status='authorized'),0) authorized,
                 COALESCE(SUM(status='authorized' AND last_seen >= UTC_TIMESTAMP() - INTERVAL 15 MINUTE),0) online FROM collectors WHERE tenant_id = ?", [$t]);
        $ev = Db::one('SELECT COUNT(*) events, COUNT(DISTINCT computer_name) workstations, MAX(event_timestamp) last_event FROM ai_usage_events WHERE tenant_id = ? AND event_timestamp >= UTC_TIMESTAMP() - INTERVAL 30 DAY', [$t]);
        $trend = Db::all('SELECT DATE(e.event_timestamp) d, s.sanction_status st, COUNT(*) c FROM ai_usage_events e JOIN ai_services s ON s.id = e.ai_service_id
                 WHERE e.tenant_id = ? AND e.event_timestamp >= UTC_TIMESTAMP() - INTERVAL 30 DAY GROUP BY d, st ORDER BY d', [$t]);
        $recent = array_slice(array_values(array_filter($shadow, static fn ($s) => (int)$s['events_30d'] > 0)), 0, 6);
        usort($recent, static fn ($a, $b) => strcmp((string)$b['last_seen'], (string)$a['last_seen']));
        $iso = Iso::summary($t);
        return $this->json($res, [
            'kpi' => ['total_services' => count($active), 'shadow' => count($shadow), 'shadow_active' => count(array_filter($shadow, static fn ($s) => (int)$s['events_30d'] > 0)), 'shadow_ratio' => count($active) ? round(count($shadow) / count($active) * 100, 1) : 0,
                'critical' => $byLevel['Critical'], 'high' => $byLevel['High'], 'sensitive_active' => $sensitive,
                'iso_score' => $iso['score'], 'iso_tier' => $iso['tier'], 'iso_passed' => $iso['passed'], 'iso_total' => $iso['total']],
            'asset_coverage' => \Saip\Assets::coverage($t),
            'attention' => self::attention($t, \Saip\Security\Rbac::can((string)$this->user($req)['role'], 'assets.security.read') && \Saip\Licensing::moduleOn($t, 'detail_security'), \Saip\Security\Rbac::can((string)$this->user($req)['role'], 'assets.identity.read') && \Saip\Licensing::moduleOn($t, 'detail_accounts')),
            'asset_status' => self::assetStatus($t),
            'asset_types' => (\Saip\Security\Rbac::can((string)$this->user($req)['role'], 'assets.read') && \Saip\Licensing::allows($t, 'assets.read')) ? \Saip\AssetTypes::catalog($t) : null,
            'review_conflicts' => count(\Saip\Assets::proposals($t)),
            'risk_distribution' => $byLevel, 'collectors' => $col, 'telemetry' => $ev, 'trend' => $trend, 'recent_shadow' => $recent,
            'unknown_domains' => (int)Db::val("SELECT COUNT(*) FROM discovered_domains WHERE tenant_id = ? AND status IN ('new','under_review')", [$t]),
            'pending_requests' => (int)Db::val("SELECT COUNT(*) FROM access_requests WHERE tenant_id = ? AND status = 'pending'", [$t]),
        ]);
    }

    /** Counts for the dashboard "Needs attention" list. Security counts (certificates, risky ports) are only computed for roles that may see that detail. */
    private static function attention(int $t, bool $security, bool $identity = false): array
    {
        $lic = \Saip\Licence::status($t); $ipam = \Saip\Ipam::subnets($t);
        $live = "state = 'managed' AND lifecycle_status NOT IN ('disposed','retired')";
        $out = [
            'risks_overdue' => \Saip\RiskRegister::kpis($t)['treatments_overdue'],
            'incidents_overdue' => \Saip\Incidents::kpis($t)['overdue'],
            'deviations' => (int)Db::val("SELECT COUNT(DISTINCT d.asset_id) FROM asset_deviations d JOIN assets a ON a.id = d.asset_id WHERE d.tenant_id = ? AND d.status = 'open' AND a.state <> 'ignored'", [$t]),
            'warranty_expiring' => (int)Db::val("SELECT COUNT(*) FROM assets WHERE tenant_id = ? AND $live AND warranty_expiry IS NOT NULL AND warranty_expiry <= CURDATE() + INTERVAL 90 DAY", [$t]),
            'contracts_ending' => (int)Db::val('SELECT COUNT(*) FROM contracts WHERE tenant_id = ? AND renewal_status IN (\'active\', \'renewing\') AND end_date IS NOT NULL AND end_date >= CURDATE() AND end_date <= CURDATE() + INTERVAL 90 DAY', [$t]),
            'scans_failed' => (int)Db::val("SELECT COUNT(DISTINCT s.asset_id) FROM asset_scan_status s JOIN assets a ON a.id = s.asset_id WHERE a.tenant_id = ? AND a.state = 'managed' AND s.status = 'failed'", [$t]),
            'scans_stale' => (int)Db::val("SELECT COUNT(*) FROM (SELECT s.asset_id FROM asset_scan_status s JOIN assets a ON a.id = s.asset_id WHERE a.tenant_id = ? AND a.state = 'managed' GROUP BY s.asset_id HAVING MAX(s.last_run_at) < UTC_TIMESTAMP() - INTERVAL 7 DAY) x", [$t]),
            'licence_expiring' => (int)($lic['installed'] && $lic['state'] !== 'unverified' && $lic['days_left'] !== null && $lic['days_left'] <= 60), 'licence_assets' => (int)($lic['installed'] && $lic['asset_limit'] !== null && $lic['asset_limit'] > 0 && $lic['assets_used'] * 10 >= $lic['asset_limit'] * 9),
            'ip_conflicts' => array_sum(array_column($ipam, 'conflicts')), 'alerts_open' => \Saip\Monitor::openCount($t), 'subnets_full' => count(array_filter($ipam, static fn ($x) => $x['percent'] >= 90)),
            'stock_short' => \Saip\Hardware::stockShort($t), 'disposals_undocumented' => \Saip\Hardware::undocumentedDisposals($t),
            'os_unsupported' => \Saip\Eol::summary(\Saip\Eol::overview($t))['unsupported_assets'], 'certificates_expiring' => null, 'risky_ports' => null, 'local_admins' => null,
        ];
        if ($identity) {   // account names are personal data: the count is only computed for roles that may read them
            $out['local_admins'] = (int)Db::val("SELECT COUNT(DISTINCT c.asset_id) FROM asset_accounts c JOIN assets a ON a.id = c.asset_id WHERE c.tenant_id = ? AND a.state <> 'ignored' AND c.is_active = 1 AND c.is_admin = 1 AND COALESCE(c.is_enabled, 1) = 1 AND SUBSTRING_INDEX(LOWER(c.name), CHAR(92), -1) <> 'administrator'", [$t]);
        }
        if ($security) {
            $out['certificates_expiring'] = (int)Db::val("SELECT COUNT(*) FROM asset_certificates c JOIN assets a ON a.id = c.asset_id WHERE c.tenant_id = ? AND c.is_active = 1 AND a.state <> 'ignored' AND c.store IN ('LocalMachine\\\\My','LocalMachine\\\\WebHosting') AND c.not_after IS NOT NULL AND c.not_after <= CURDATE() + INTERVAL 30 DAY", [$t]);
            $out['risky_ports'] = (int)Db::val("SELECT COUNT(DISTINCT i.asset_id) FROM asset_inventory_items i JOIN assets a ON a.id = i.asset_id WHERE a.tenant_id = ? AND a.state <> 'ignored' AND i.kind = 'port' AND i.name REGEXP '/(21|23|445|3389|5900)$' AND (i.detail LIKE '[\"0.0.0.0\"%' OR i.detail LIKE '[\"::\"%' OR i.detail LIKE '[\"*\"%')", [$t]);
        }
        return $out;
    }

    /** Asset counts by register state (all assets) and by lifecycle status (Managed assets only). */
    private static function assetStatus(int $t): array
    {
        $st = ['managed' => 0, 'discovered' => 0, 'ignored' => 0];
        foreach (Db::all('SELECT state, COUNT(*) c FROM assets WHERE tenant_id = ? GROUP BY state', [$t]) as $r) $st[$r['state']] = (int)$r['c'];
        $lc = array_fill_keys(['in_stock', 'assigned', 'transferred', 'returned', 'pullout_approved', 'disposed', 'retired'], 0);
        foreach (Db::all("SELECT lifecycle_status s, COUNT(*) c FROM assets WHERE tenant_id = ? AND state = 'managed' GROUP BY lifecycle_status", [$t]) as $r) $lc[$r['s']] = (int)$r['c'];
        return ['state' => $st, 'lifecycle' => $lc];
    }

    public function summary(Request $req, Response $res): Response
    {
        return $this->json($res, Reports::summary($this->tid($req), Reports::days($this->q($req, 'days'))));
    }

    public function adoption(Request $req, Response $res): Response { return $this->json($res, Adoption::compute($this->tid($req))); }

    public function adoptionSave(Request $req, Response $res): Response
    {
        $t = $this->tid($req);
        $s = Adoption::save($t, $this->body($req));
        Audit::log($this->actor($req), 'adoption_thresholds_changed', null, $s, $t);
        return $this->json($res, ['settings' => $s]);
    }

    public function adoptionExport(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $d = Adoption::compute($t);
        $rows = array_map(static fn ($r) => [$r['computer_name'], $r['department'], $r['level'], $r['score'], $r['active_days'], $r['services'], $r['events'], $r['sanctioned_events'], $r['last_event']], $d['workstations']);
        Audit::log($this->actor($req), 'export_adoption', null, ['rows' => count($rows)], $t);
        return $this->raw($res, $this->csv(['Computer', 'Department', 'Adoption level', 'Score', 'Active days', 'AI services', 'Observed DNS events', 'Sanctioned-service events', 'Last observed (UTC)'], $rows), 'text/csv; charset=utf-8', 'ai-adoption.csv');
    }

    /** Reports on security detail or money need the matching permission on top of reports.read. */
    private function reportAllowed(Request $req, string $name): bool
    {
        $need = \Saip\ReportBuilder::permission($name);
        return $need === null || \Saip\Security\Rbac::can((string)$this->user($req)['role'], $need);
    }

    public function catalog(Request $req, Response $res): Response
    {
        $out = [];
        foreach (Reports::catalog() as $k => [$title, $desc]) if ($this->reportAllowed($req, $k)) $out[] = ['name' => $k, 'title' => $title, 'description' => $desc];
        return $this->json($res, ['reports' => $out]);
    }

    public function run(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req);
        $cat = Reports::catalog(); $name = $a['name'];
        if (!isset($cat[$name])) throw new ApiException(404, 'not_found', 'Unknown report.');
        if (!$this->reportAllowed($req, $name)) throw new ApiException(403, 'forbidden', 'Your role may not run this report.');
        [$title, $desc, $cols] = $cat[$name];
        $days = Reports::days($this->q($req, 'days'));
        $format = (string)$this->q($req, 'format', 'json');
        if (!in_array($format, ['json', 'csv', 'xlsx'], true)) throw new ApiException(422, 'validation_failed', 'format must be json, csv or xlsx.');
        $rows = Reports::rows($name, $t, $days);
        if ($format === 'json') return $this->json($res, ['name' => $name, 'title' => $title, 'description' => $desc, 'days' => $days, 'columns' => $cols, 'rows' => $rows, 'limitations' => Reports::LIMITATIONS]);
        $table = array_map(static fn (array $r) => array_map(static fn ($k) => $r[$k] ?? null, array_keys($cols)), $rows);
        Audit::log($this->actor($req), 'report_export', $name, ['format' => $format, 'days' => $days, 'rows' => count($table)], $t);
        $file = $name . '-' . gmdate('Ymd');
        if ($format === 'xlsx') return $this->raw($res, Xlsx::build($title, array_values($cols), $table), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', "$file.xlsx");
        return $this->raw($res, $this->csv(array_values($cols), $table), 'text/csv; charset=utf-8', "$file.csv");
    }

    public function retention(Request $req, Response $res): Response { return $this->json($res, ['retention' => Reports::retention($this->tid($req))]); }

    public function retentionSave(Request $req, Response $res): Response
    {
        $t = $this->tid($req);
        $before = Reports::retention($t);
        $s = Reports::saveRetention($t, $this->body($req));
        Audit::log($this->actor($req), 'retention_settings_changed', null, $s, $t, $before, $s);
        return $this->json($res, ['retention' => $s]);
    }
}
