<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, Assets, AssetTypes, Audit, Db, TypeRules};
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
        $g->get('/assets/summary', [self::class, 'summary'])->add(new Need('assets.read'));
        $g->get('/assets/types', [self::class, 'types'])->add(new Need('assets.read'));
        $g->post('/assets/types/detect', [self::class, 'detect'])->add(new Need('assets.write'));
        $g->get('/assets/type-rules', [self::class, 'rules'])->add(new Need('assets.read'));
        $g->post('/assets/type-rules', [self::class, 'ruleCreate'])->add(new Need('assets.write'));
        $g->post('/assets/type-rules/{id:\d+}/delete', [self::class, 'ruleDelete'])->add(new Need('assets.write'));
        $g->post('/assets/type-rules/{id:\d+}/toggle', [self::class, 'ruleToggle'])->add(new Need('assets.write'));
        $g->post('/assets/bulk', [self::class, 'bulk'])->add(new Need('assets.write'));
        $g->post('/assets/{id:\d+}', [self::class, 'update'])->add(new Need('assets.write'));
        $g->post('/assets/{id:\d+}/link', [self::class, 'link'])->add(new Need('assets.write'));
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
        AssetTypes::backfill($t);
        $state = (string)$this->q($req, 'state', 'visible');
        $where = match ($state) {
            'managed', 'discovered', 'ignored' => 'a.state = ' . Db::pdo()->quote($state),
            'all' => '1 = 1',
            default => "a.state <> 'ignored'",
        };
        $pii = $this->canSeePii($req);
        $vis = \Saip\Licensing::visibleStates($t);   // asset_discovery shows discovered and ignored, asset_management shows managed
        $where = $vis ? "($where) AND a.state IN (" . implode(',', array_map(static fn ($x) => Db::pdo()->quote($x), $vis)) . ')' : '1 = 0';
        $rows = Db::all(
            "SELECT a.id, a.hostname, a.asset_tag, a.barcode, a.rfid, a.subtype, a.catalog_item, a.part_number, a.manufacturer, a.model, a.owner, a.cost_center, a.site, a.room, a.room_id, a.rack_id,
                    a.environment, a.use_policy, a.service_level, a.sensitivity, a.security_risk, a.regulatory_risk, a.under_change_control, a.purchase_date, a.in_service_date, a.useful_life_months,
                    a.end_of_life_date, a.retired_date, a.warranty_start, a.warranty_term_months, a.warranty_expiry, a.vendor, a.serial_number, a.machine_guid, a.mac_address, a.asset_type, a.type_key, a.type_source, a.type_rule, a.lifecycle_status, a.os_name, a.location, a.notes, a.department, a.business_unit, a.employee_reference,
                    a.employee_name, a.employee_email, a.state, a.source, a.collector_id, a.created_at, c.computer_name,
                    c.status collector_status, c.last_seen collector_last_seen, c.collector_version,
                    (c.last_seen IS NOT NULL AND c.last_seen >= UTC_TIMESTAMP() - INTERVAL 15 MINUTE) online,
                    COALESCE(v.ev,0) events_30d, COALESCE(v.svc,0) services_30d, COALESCE(v.shadow_ev,0) shadow_events_30d,
                    v.first_seen, v.last_event, COALESCE(v.days,0) active_days_30d,
                    (SELECT COUNT(*) FROM asset_deviations dv WHERE dv.asset_id = a.id AND dv.status = 'open') deviations
             FROM assets a
             LEFT JOIN collectors c ON c.id = a.collector_id
             LEFT JOIN (SELECT e.computer_name, COUNT(*) ev, COUNT(DISTINCT e.ai_service_id) svc, SUM(s.sanction_status = 'unsanctioned') shadow_ev,
                               MIN(e.event_timestamp) first_seen, MAX(e.event_timestamp) last_event, COUNT(DISTINCT DATE(e.event_timestamp)) days
                        FROM ai_usage_events e JOIN ai_services s ON s.id = e.ai_service_id
                        WHERE e.tenant_id = ? AND e.event_timestamp >= UTC_TIMESTAMP() - INTERVAL 30 DAY GROUP BY e.computer_name) v
                    ON v.computer_name = c.computer_name
             WHERE a.tenant_id = ? AND $where
             ORDER BY events_30d DESC, a.hostname", [$t, $t]);
        $prop = Assets::proposals($t);
        foreach ($rows as &$r) {
            $r['proposal'] = $prop[(int)$r['id']] ?? null;
            $r['category'] = AssetTypes::info($r['type_key'])['category'] ?? null;
            if (!$pii) unset($r['employee_name'], $r['employee_email']);
        }
        unset($r);
        $sum = Db::one("SELECT SUM(state = 'managed') managed, SUM(state = 'discovered') discovered, SUM(state = 'ignored') ignored,
                               SUM(collector_id IS NOT NULL AND state <> 'ignored') with_agent FROM assets WHERE tenant_id = ?", [$t]) ?? [];
        $sum = array_map('intval', $sum + ['managed' => 0, 'discovered' => 0, 'ignored' => 0, 'with_agent' => 0]);
        $sum['conflicts'] = count($prop);
        $sum['deviations'] = count(array_filter($rows, static fn ($r) => (int)$r['deviations'] > 0));
        return $this->json($res, ['assets' => $rows, 'summary' => $sum, 'pii' => $pii]);
    }

    /** GET assets/types: the category and type catalog with this company's counts. */
    public function types(Request $req, Response $res): Response
    {
        return $this->json($res, AssetTypes::catalog($this->tid($req)));
    }

    /** POST assets/types/detect: run type detection over every asset that has no manual type. */
    public function detect(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $r = TypeRules::apply($t);
        Audit::log($this->actor($req), 'asset_types_detected', null, $r, $t);
        return $this->json($res, $r);
    }

    public function rules(Request $req, Response $res): Response
    {
        return $this->json($res, ['rules' => TypeRules::rules($this->tid($req)), 'fields' => TypeRules::FIELDS]);
    }

    public function ruleCreate(Request $req, Response $res): Response
    {
        $t = $this->tid($req); [$field, $pattern, $type, $prio] = TypeRules::checkRule($this->body($req));
        if ((int)Db::val('SELECT COUNT(*) FROM asset_type_rules WHERE tenant_id = ?', [$t]) >= 200) throw new ApiException(409, 'limit', 'At most 200 own rules.');
        Db::run('INSERT INTO asset_type_rules (tenant_id, field, pattern, type_key, priority, created_by) VALUES (?,?,?,?,?,?)', [$t, $field, $pattern, $type, $prio, $this->actor($req)]);
        $id = (int)Db::insertId();
        Audit::log($this->actor($req), 'asset_type_rule_created', "$field ~ $pattern", ['type' => $type, 'priority' => $prio], $t);
        return $this->json($res, ['id' => $id], 201);
    }

    public function ruleDelete(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $r = Db::one('SELECT field, pattern FROM asset_type_rules WHERE id = ? AND tenant_id = ?', [(int)$a['id'], $t]);
        if (!$r) throw new ApiException(404, 'not_found', 'Unknown rule.');
        Db::run('DELETE FROM asset_type_rules WHERE id = ? AND tenant_id = ?', [(int)$a['id'], $t]);
        Audit::log($this->actor($req), 'asset_type_rule_deleted', $r['field'] . ' ~ ' . $r['pattern'], null, $t);
        return $this->json($res, ['deleted' => 1]);
    }

    public function ruleToggle(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req);
        if (!Db::val('SELECT 1 FROM asset_type_rules WHERE id = ? AND tenant_id = ?', [(int)$a['id'], $t])) throw new ApiException(404, 'not_found', 'Unknown rule.');
        Db::run('UPDATE asset_type_rules SET enabled = ? WHERE id = ? AND tenant_id = ?', [empty($b['enabled']) ? 0 : 1, (int)$a['id'], $t]);
        return $this->json($res, ['ok' => true]);
    }

    /** GET assets/summary: the numbers behind the sidebar badges. */
    public function summary(Request $req, Response $res): Response
    {
        $t = $this->tid($req);
        Assets::syncTenant($t);
        return $this->json($res, ['discovered' => (int)Db::val("SELECT COUNT(*) FROM assets WHERE tenant_id = ? AND state = 'discovered'", [$t]), 'conflicts' => count(Assets::proposals($t))]);
    }

    /** POST assets/bulk {action: adopt|ignore|restore, ids: [...]}. Adopt and Ignore apply to Discovered assets; Restore brings an Ignored one back to Discovered. */
    public function bulk(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $ids = $this->ids($b);
        $action = (string)($b['action'] ?? '');
        if ($action === 'set_type') {   // bulk "Set type": any state, e.g. to classify the Unclassified ones
            $key = (string)($b['type_key'] ?? '');
            if (!AssetTypes::info($key)) throw new ApiException(422, 'validation_failed', 'Unknown asset type.', ['type_key' => 'invalid']);
            $rows = Db::all('SELECT id, hostname FROM assets WHERE tenant_id = ? AND id IN (' . $this->in($ids) . ')', array_merge([$t], $ids));
            if (!$rows) throw new ApiException(404, 'not_found', 'No matching assets.');
            $set = array_column($rows, 'id');
            Db::run('UPDATE assets SET type_key = ?, asset_type = ?, type_source = \'manual\', type_rule = NULL, updated_at = UTC_TIMESTAMP() WHERE tenant_id = ? AND id IN (' . $this->in($set) . ')', array_merge([$key, AssetTypes::label($key), $t], $set));
            Audit::log($this->actor($req), 'asset_set_type', implode(', ', array_slice(array_column($rows, 'hostname'), 0, 5)), ['count' => count($rows), 'type' => $key], $t);
            return $this->json($res, ['changed' => count($rows), 'skipped' => 0]);
        }
        if (in_array($action, ['adopt', 'ignore', 'restore'], true) && !\Saip\Licensing::moduleOn($t, 'asset_discovery')) throw new ApiException(403, 'module_not_licensed', 'Asset discovery is not licensed for this company.');
        if ($action === 'adopt' && !\Saip\Licensing::moduleOn($t, 'asset_management')) throw new ApiException(403, 'module_not_licensed', 'Asset management is not licensed for this company: discovered assets cannot be adopted.');
        $rule = ['adopt' => ['discovered', 'managed'], 'ignore' => ['discovered', 'ignored'], 'restore' => ['ignored', 'discovered']][$action] ?? null;
        if (!$rule) throw new ApiException(422, 'validation_failed', 'Action must be adopt, ignore or restore.', ['action' => 'invalid']);
        $rows = Db::all('SELECT id, hostname, state FROM assets WHERE tenant_id = ? AND id IN (' . $this->in($ids) . ')', array_merge([$t], $ids));
        if (!$rows) throw new ApiException(404, 'not_found', 'No matching assets.');
        $apply = array_values(array_filter($rows, static fn ($r) => $r['state'] === $rule[0]));
        if ($apply && $action === 'adopt') \Saip\Licence::assertRoom($t, count($apply));
        if ($apply) {
            $set = array_column($apply, 'id');
            Db::run('UPDATE assets SET state = ?, state_changed_at = UTC_TIMESTAMP(), state_changed_by = ?, updated_at = UTC_TIMESTAMP() WHERE tenant_id = ? AND id IN (' . $this->in($set) . ')',
                array_merge([$rule[1], $this->actor($req), $t], $set));
            Audit::log($this->actor($req), 'asset_' . $action, implode(', ', array_slice(array_column($apply, 'hostname'), 0, 5)), ['count' => count($apply), 'to' => $rule[1]], $t);
        }
        return $this->json($res, ['changed' => count($apply), 'skipped' => count($rows) - count($apply)]);
    }

    /**
     * POST assets/{id}/link {target_id}: the Discovered agent asset {id} IS the device recorded as {target_id} (an asset with no agent).
     * The agent moves onto the target, empty target fields are filled from the agent's data, the target becomes Managed and the duplicate row is removed.
     */
    public function link(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req);
        $src = Db::one('SELECT * FROM assets WHERE id = ? AND tenant_id = ?', [(int)$a['id'], $t]);
        $dst = isset($b['target_id']) ? Db::one('SELECT * FROM assets WHERE id = ? AND tenant_id = ?', [(int)$b['target_id'], $t]) : null;
        if (!$src || !$dst) throw new ApiException(404, 'not_found', 'Unknown asset.');
        if ($src['collector_id'] === null || $src['state'] !== 'discovered') throw new ApiException(409, 'not_linkable', 'Only a Discovered asset that has an agent can be linked.');
        if ($dst['collector_id'] !== null || $dst['state'] === 'ignored' || $dst['id'] === $src['id']) throw new ApiException(409, 'not_linkable', 'The target must be an asset with no agent.');
        $pdo = Db::pdo(); $pdo->beginTransaction();
        try {
            $cid = (int)$src['collector_id'];
            Db::run('UPDATE assets SET collector_id = NULL WHERE id = ?', [$src['id']]);
            Db::run('UPDATE assets SET collector_id = ?, state = ?, source = ?, state_changed_at = UTC_TIMESTAMP(), state_changed_by = ?, updated_at = UTC_TIMESTAMP(),
                     serial_number = COALESCE(serial_number, ?), machine_guid = COALESCE(machine_guid, ?), mac_address = COALESCE(mac_address, ?), os_name = COALESCE(os_name, ?),
                     department = COALESCE(department, ?), business_unit = COALESCE(business_unit, ?), employee_reference = COALESCE(employee_reference, ?)
                     WHERE id = ?',
                [$cid, 'managed', $dst['source'], $this->actor($req), $src['serial_number'], $src['machine_guid'], $src['mac_address'], $src['os_name'],
                 $src['department'], $src['business_unit'], $src['employee_reference'], $dst['id']]);
            Db::run('DELETE FROM assets WHERE id = ?', [$src['id']]);
            // keep the department mapping used by adoption analytics in step, keyed by the agent's computer name
            $m = Db::one('SELECT a.department, a.business_unit, a.employee_reference, c.computer_name FROM assets a JOIN collectors c ON c.id = a.collector_id WHERE a.id = ?', [$dst['id']]);
            if ($m) Db::run('INSERT INTO employee_inventory (tenant_id, computer_name, employee_reference, department, business_unit) VALUES (?,?,?,?,?)
                             ON DUPLICATE KEY UPDATE employee_reference = VALUES(employee_reference), department = VALUES(department), business_unit = VALUES(business_unit)',
                [$t, $m['computer_name'], $m['employee_reference'], $m['department'], $m['business_unit']]);
            $pdo->commit();
        } catch (\Throwable $e) { $pdo->rollBack(); throw $e; }
        Audit::log($this->actor($req), 'asset_linked', $dst['hostname'], ['agent_host' => $src['hostname']], $t);
        return $this->json($res, ['status' => 'ok', 'asset_id' => (int)$dst['id']]);
    }

    /** POST assets/{id}: edits the descriptive fields. Host name, state and agent link are not editable here. Personal fields need assets.pii.read. */
    /** Values the Details form offers. Free text is allowed nowhere else, so reports can group on them. */
    public const LISTS = [
        'environment' => ['Production', 'Test', 'Development', 'Disaster recovery'],
        'use_policy' => ['Office', 'Home', 'Shared', 'Kiosk', 'Lab'],
        'service_level' => ['Critical', 'High', 'Standard', 'Low'],
        'sensitivity' => ['Public', 'Internal', 'Confidential', 'Restricted / PII'],
        'security_risk' => ['Low', 'Medium', 'High', 'Critical'],
        'regulatory_risk' => ['Low', 'Medium', 'High', 'Critical'],
    ];
    /** Set by lifecycle documents only (allocation, transfer, return, turnover). Changing them here would skip the numbered paper trail. */
    private const LOCKED = ['location', 'employee_reference', 'employee_name', 'employee_email'];

    private function date(array $b, string $k): ?string
    {
        $v = $this->str($b, $k, 10); if ($v === null) return null;
        $d = \DateTime::createFromFormat('!Y-m-d', $v);
        if (!$d || $d->format('Y-m-d') !== $v) throw new ApiException(422, 'validation_failed', "$k must be a date (YYYY-MM-DD).", [$k => 'invalid']);
        return $v;
    }

    private function months(array $b, string $k): ?int
    {
        $v = $b[$k] ?? null; if ($v === null || $v === '') return null;
        if (!is_numeric($v) || (int)$v != $v || (int)$v < 0 || (int)$v > 1200) throw new ApiException(422, 'validation_failed', "$k must be a number of months (0 to 1200).", [$k => 'invalid']);
        return (int)$v;
    }

    public function update(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req);
        $asset = Db::one('SELECT a.*, c.computer_name FROM assets a LEFT JOIN collectors c ON c.id = a.collector_id WHERE a.id = ? AND a.tenant_id = ?', [(int)$a['id'], $t]);
        if (!$asset) throw new ApiException(404, 'not_found', 'Unknown asset.');
        foreach (self::LOCKED as $k) {
            if (array_key_exists($k, $b) && $this->str($b, $k, 190) !== ($asset[$k] ?? null)) {
                throw new ApiException(422, 'locked_by_lifecycle', 'Assigned user and location change only through a lifecycle document (allocation, transfer or return).', [$k => 'locked']);
            }
        }
        $new = [
            'asset_type' => $asset['asset_type'],
            'department' => $this->str($b, 'department', 100),
            'business_unit' => $this->str($b, 'business_unit', 100),
            'notes' => $this->str($b, 'notes', 500),
        ];
        // New ITAM fields change only when the request carries them, so older clients that send the original few fields do not blank them.
        $has = static fn (string $k): bool => array_key_exists($k, $b);
        if ($has('type_key') || $has('asset_type')) {
            $wantKey = $has('type_key') ? $this->str($b, 'type_key', 40) : null;
            [$tk, $lbl] = AssetTypes::normalise($this->str($b, 'asset_type', 40), $wantKey);
            if ($wantKey !== null && $tk === null) throw new ApiException(422, 'validation_failed', 'Unknown asset type.', ['type_key' => 'invalid']);
            if ($tk !== null && $tk !== $asset['type_key']) { $new['type_key'] = $tk; $new['asset_type'] = $lbl; $new['type_source'] = 'manual'; $new['type_rule'] = null; }   // a person's choice is never overwritten by detection
            elseif ($tk === null && $lbl !== null && $lbl !== $asset['asset_type'] && $asset['type_key'] === null) $new['asset_type'] = $lbl;
        }
        foreach (['barcode' => 100, 'rfid' => 100, 'subtype' => 60, 'catalog_item' => 150, 'part_number' => 100, 'manufacturer' => 100, 'model' => 150, 'owner' => 150,
                  'cost_center' => 60, 'site' => 100, 'room' => 100, 'vendor' => 150] as $k => $max) if ($has($k)) $new[$k] = $this->str($b, $k, $max);
        foreach (self::LISTS as $k => $allowed) if ($has($k)) {
            $v = $this->str($b, $k, 40);
            if ($v !== null && !in_array($v, $allowed, true)) throw new ApiException(422, 'validation_failed', "$k must be one of: " . implode(', ', $allowed) . '.', [$k => 'invalid']);
            $new[$k] = $v;
        }
        if ($has('under_change_control')) $new['under_change_control'] = empty($b['under_change_control']) ? 0 : 1;
        foreach (['purchase_date', 'in_service_date', 'end_of_life_date', 'warranty_start', 'warranty_expiry'] as $k) if ($has($k)) $new[$k] = $this->date($b, $k);
        foreach (['useful_life_months', 'warranty_term_months'] as $k) if ($has($k)) $new[$k] = $this->months($b, $k);
        if ($has('asset_tag')) {
            $tag = $this->str($b, 'asset_tag', 40);
            if ($tag !== null && !preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,39}$/', $tag)) throw new ApiException(422, 'validation_failed', 'Asset tag: letters, digits and . _ / - only.', ['asset_tag' => 'invalid']);
            if ($tag === null && $asset['asset_tag'] !== null) throw new ApiException(422, 'validation_failed', 'An asset tag cannot be removed, only changed.', ['asset_tag' => 'required']);
            if ($tag !== null && $tag !== $asset['asset_tag']) {
                if (Db::val('SELECT 1 FROM assets WHERE tenant_id = ? AND asset_tag = ? AND id <> ?', [$t, $tag, $asset['id']])) throw new ApiException(409, 'duplicate', 'Another asset already has this tag.', ['asset_tag' => 'duplicate']);
                $new['asset_tag'] = $tag;
            }
        }
        // Warranty expiry follows from start + term when it was left empty.
        $ws = $new['warranty_start'] ?? $asset['warranty_start']; $wt = $new['warranty_term_months'] ?? $asset['warranty_term_months'];
        if (($has('warranty_start') || $has('warranty_term_months')) && ($new['warranty_expiry'] ?? $asset['warranty_expiry']) === null && $ws && $wt) {
            $new['warranty_expiry'] = (new \DateTime($ws))->modify('+' . (int)$wt . ' months')->format('Y-m-d');
        }
        $changed = array_keys(array_filter($new, static fn ($v, $k) => $v !== $asset[$k] && !(is_int($v) && (string)$v === (string)$asset[$k]), ARRAY_FILTER_USE_BOTH));
        $set = implode(', ', array_map(static fn ($k) => "`$k` = ?", array_keys($new)));
        Db::run("UPDATE assets SET $set, updated_at = UTC_TIMESTAMP() WHERE id = ?", [...array_values($new), $asset['id']]);
        // The adoption analytics and department summaries still read employee_inventory (keyed by the agent's computer name), so keep it in step.
        if ($asset['computer_name'] !== null) {
            Db::run('INSERT INTO employee_inventory (tenant_id, computer_name, employee_reference, department, business_unit) VALUES (?,?,?,?,?)
                     ON DUPLICATE KEY UPDATE employee_reference = VALUES(employee_reference), department = VALUES(department), business_unit = VALUES(business_unit)',
                [$t, $asset['computer_name'], $asset['employee_reference'], $new['department'], $new['business_unit']]);
        }
        // The audit trail records which fields changed, never the personal values themselves.
        Audit::log($this->actor($req), 'asset_updated', $asset['hostname'], ['fields' => $changed], $t);
        return $this->json($res, ['status' => 'ok', 'changed' => $changed]);
    }
}
