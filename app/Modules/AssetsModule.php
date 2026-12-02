<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, Assets, Audit, Db};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Saip\Security\Rbac;
use Slim\Routing\RouteCollectorProxy as Group;

/** The asset register ("Assets & Workstations"): every device, with AI activity for those that have an agent. */
final class AssetsModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->get('/assets', [self::class, 'list'])->add(new Need('assets.read'));
        $g->post('/assets/{id:\d+}', [self::class, 'update'])->add(new Need('assets.write'));
    }

    private function canSeePii(Request $req): bool
    {
        return Rbac::can((string)$this->user($req)['role'], 'assets.pii.read');
    }

    /** GET assets?state=all|managed|discovered|ignored (default: everything except ignored). Tenant-scoped. */
    public function list(Request $req, Response $res): Response
    {
        $t = $this->tid($req);
        Assets::syncTenant($t);
        $state = (string)$this->q($req, 'state', 'visible');
        $where = match ($state) {
            'managed', 'discovered', 'ignored' => 'a.state = ' . Db::pdo()->quote($state),
            'all' => '1 = 1',
            default => "a.state <> 'ignored'",
        };
        $pii = $this->canSeePii($req);
        $rows = Db::all(
            "SELECT a.id, a.hostname, a.serial_number, a.machine_guid, a.mac_address, a.asset_type, a.os_name, a.department, a.business_unit, a.employee_reference,
                    a.employee_name, a.employee_email, a.state, a.source, a.collector_id, a.created_at,
                    c.status collector_status, c.last_seen collector_last_seen, c.collector_version,
                    (c.last_seen IS NOT NULL AND c.last_seen >= UTC_TIMESTAMP() - INTERVAL 15 MINUTE) online,
                    COALESCE(v.ev,0) events_30d, COALESCE(v.svc,0) services_30d, COALESCE(v.shadow_ev,0) shadow_events_30d,
                    v.first_seen, v.last_event, COALESCE(v.days,0) active_days_30d
             FROM assets a
             LEFT JOIN collectors c ON c.id = a.collector_id
             LEFT JOIN (SELECT e.computer_name, COUNT(*) ev, COUNT(DISTINCT e.ai_service_id) svc, SUM(s.sanction_status = 'unsanctioned') shadow_ev,
                               MIN(e.event_timestamp) first_seen, MAX(e.event_timestamp) last_event, COUNT(DISTINCT DATE(e.event_timestamp)) days
                        FROM ai_usage_events e JOIN ai_services s ON s.id = e.ai_service_id
                        WHERE e.tenant_id = ? AND e.event_timestamp >= UTC_TIMESTAMP() - INTERVAL 30 DAY GROUP BY e.computer_name) v
                    ON v.computer_name = a.hostname AND a.collector_id IS NOT NULL
             WHERE a.tenant_id = ? AND $where
             ORDER BY events_30d DESC, a.hostname", [$t, $t]);
        if (!$pii) {
            foreach ($rows as &$r) unset($r['employee_name'], $r['employee_email']);
            unset($r);
        }
        $sum = Db::one("SELECT SUM(state = 'managed') managed, SUM(state = 'discovered') discovered, SUM(state = 'ignored') ignored,
                               SUM(collector_id IS NOT NULL AND state <> 'ignored') with_agent FROM assets WHERE tenant_id = ?", [$t]) ?? [];
        return $this->json($res, ['assets' => $rows, 'summary' => array_map('intval', $sum + ['managed' => 0, 'discovered' => 0, 'ignored' => 0, 'with_agent' => 0]), 'pii' => $pii]);
    }

    /** POST assets/{id}: edits the descriptive fields. Host name, state and agent link are not editable here. Personal fields need assets.pii.read. */
    public function update(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req);
        $asset = Db::one('SELECT * FROM assets WHERE id = ? AND tenant_id = ?', [(int)$a['id'], $t]);
        if (!$asset) throw new ApiException(404, 'not_found', 'Unknown asset.');
        $new = [
            'asset_type' => $this->str($b, 'asset_type', 40) ?? $asset['asset_type'],
            'department' => $this->str($b, 'department', 100),
            'business_unit' => $this->str($b, 'business_unit', 100),
            'employee_reference' => $this->str($b, 'employee_reference', 100),
        ];
        if ($this->canSeePii($req) && (array_key_exists('employee_name', $b) || array_key_exists('employee_email', $b))) {
            $email = $this->str($b, 'employee_email', 190);
            if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new ApiException(422, 'validation_failed', 'Enter a valid email address.', ['employee_email' => 'invalid']);
            $new['employee_name'] = $this->str($b, 'employee_name', 150);
            $new['employee_email'] = $email;
        }
        $changed = array_keys(array_filter($new, static fn ($v, $k) => $v !== $asset[$k], ARRAY_FILTER_USE_BOTH));
        $set = implode(', ', array_map(static fn ($k) => "$k = ?", array_keys($new)));
        Db::run("UPDATE assets SET $set, updated_at = UTC_TIMESTAMP() WHERE id = ?", [...array_values($new), $asset['id']]);
        // The adoption analytics and department summaries still read employee_inventory, so keep it in step for devices that have an agent.
        if ($asset['collector_id'] !== null) {
            Db::run('INSERT INTO employee_inventory (tenant_id, computer_name, employee_reference, department, business_unit) VALUES (?,?,?,?,?)
                     ON DUPLICATE KEY UPDATE employee_reference = VALUES(employee_reference), department = VALUES(department), business_unit = VALUES(business_unit)',
                [$t, $asset['hostname'], $new['employee_reference'], $new['department'], $new['business_unit']]);
        }
        // The audit trail records which fields changed, never the personal values themselves.
        Audit::log($this->actor($req), 'asset_updated', $asset['hostname'], ['fields' => $changed], $t);
        return $this->json($res, ['status' => 'ok', 'changed' => $changed]);
    }
}
