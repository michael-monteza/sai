<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, AssetTypes, Audit, Db, Hardware};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Saip\Security\Rbac;
use Slim\Routing\RouteCollectorProxy as Group;

/**
 * Stock levels, leases, physical audits and disposal records. Everything is scoped to the signed-in company.
 * Recording a disposal and closing an audit need assets.lifecycle; the rest of the changes need assets.write. Money needs assets.financial.read.
 */
final class HardwareModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->get('/hardware/stock', [self::class, 'stock'])->add(new Need('assets.read'));
        $g->post('/hardware/stock/levels', [self::class, 'setLevel'])->add(new Need('assets.write'));
        $g->get('/hardware/leases', [self::class, 'leases'])->add(new Need('assets.read'));
        $g->get('/hardware/audits', [self::class, 'audits'])->add(new Need('assets.read'));
        $g->post('/hardware/audits', [self::class, 'startAudit'])->add(new Need('assets.write'));
        $g->get('/hardware/audits/{id:\d+}', [self::class, 'audit'])->add(new Need('assets.read'));
        $g->post('/hardware/audits/{id:\d+}/check', [self::class, 'check'])->add(new Need('assets.write'));
        $g->post('/hardware/audits/{id:\d+}/close', [self::class, 'close'])->add(new Need('assets.lifecycle'));
        $g->get('/hardware/disposals', [self::class, 'disposals'])->add(new Need('assets.read'));
        $g->post('/hardware/disposals', [self::class, 'dispose'])->add(new Need('assets.lifecycle'));
    }

    private function money(Request $req): bool { return Rbac::can((string)$this->user($req)['role'], 'assets.financial.read'); }

    private function audited(int $id, int $t): array
    {
        return Db::one('SELECT * FROM asset_audits WHERE id = ? AND tenant_id = ?', [$id, $t]) ?? throw new ApiException(404, 'not_found', 'Not found.');
    }

    // ---------------- stock ----------------
    public function stock(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $rows = Hardware::stock($t);
        return $this->json($res, ['data' => $rows, 'short' => count(array_filter($rows, static fn ($r) => $r['short'] > 0)), 'in_stock' => array_sum(array_column($rows, 'in_stock'))]);
    }

    /** POST stock/levels {type_key, min_qty}: 0 or empty removes the minimum. */
    public function setLevel(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $k = (string)($b['type_key'] ?? '');
        if (!AssetTypes::info($k)) throw new ApiException(422, 'validation_failed', 'Unknown asset type.', ['type_key' => 'invalid']);
        $m = $b['min_qty'] ?? 0; if ($m === '' || $m === null) $m = 0;
        if (!is_numeric($m) || (int)$m < 0 || (int)$m > 100000) throw new ApiException(422, 'validation_failed', 'Minimum must be a number from 0 to 100000.', ['min_qty' => 'invalid']);
        if ((int)$m === 0) Db::run('DELETE FROM stock_levels WHERE tenant_id = ? AND type_key = ?', [$t, $k]);
        else Db::run('INSERT INTO stock_levels (tenant_id, type_key, min_qty) VALUES (?,?,?) ON DUPLICATE KEY UPDATE min_qty = VALUES(min_qty)', [$t, $k, (int)$m]);
        Audit::log($this->actor($req), 'stock_level_set', AssetTypes::label($k), ['min' => (int)$m], $t);
        return $this->json($res, ['status' => 'ok']);
    }

    // ---------------- leases ----------------
    public function leases(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $money = $this->money($req);
        $rows = Db::all("SELECT c.id, c.title, c.contract_number, c.start_date, c.end_date, c.renewal_status, c.lease_end_action, c.buyout_cost, s.name AS supplier_name,
                                (SELECT COUNT(*) FROM contract_assets x WHERE x.contract_id = c.id) AS asset_count,
                                CASE WHEN c.end_date IS NULL THEN NULL ELSE DATEDIFF(c.end_date, CURDATE()) END AS days_left
                         FROM contracts c LEFT JOIN suppliers s ON s.id = c.supplier_id WHERE c.tenant_id = ? AND c.contract_type = 'lease' AND c.renewal_status <> 'cancelled' ORDER BY (c.end_date IS NULL), c.end_date", [$t]);
        foreach ($rows as &$r) { $r['asset_count'] = (int)$r['asset_count']; if (!$money) unset($r['buyout_cost']); }
        unset($r);
        return $this->json($res, ['data' => $rows, 'money' => $money, 'currency' => (string)Db::val('SELECT currency FROM tenants WHERE id = ?', [$t])]);
    }

    // ---------------- audits ----------------
    public function audits(Request $req, Response $res): Response
    {
        $t = $this->tid($req);
        $rows = Db::all('SELECT a.*, (SELECT COUNT(*) FROM asset_audit_items i WHERE i.audit_id = a.id) AS total,
                                (SELECT COUNT(*) FROM asset_audit_items i WHERE i.audit_id = a.id AND i.result = \'pending\') AS pending,
                                (SELECT COUNT(*) FROM asset_audit_items i WHERE i.audit_id = a.id AND i.result = \'missing\') AS missing
                         FROM asset_audits a WHERE a.tenant_id = ? ORDER BY a.id DESC LIMIT 500', [$t]);
        foreach ($rows as &$r) { $r['total'] = (int)$r['total']; $r['pending'] = (int)$r['pending']; $r['missing'] = (int)$r['missing']; }
        unset($r);
        return $this->json($res, ['data' => $rows, 'locations' => array_column(Db::all("SELECT DISTINCT location FROM assets WHERE tenant_id = ? AND state = 'managed' AND location IS NOT NULL AND location <> '' ORDER BY location LIMIT 300", [$t]), 'location'),
            'departments' => array_column(Db::all("SELECT DISTINCT department FROM assets WHERE tenant_id = ? AND state = 'managed' AND department IS NOT NULL AND department <> '' ORDER BY department LIMIT 300", [$t]), 'department')]);
    }

    public function startAudit(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $b = $this->body($req);
        $r = Hardware::startAudit($t, (string)$this->str($b, 'name', 150, true), $this->str($b, 'location', 150), $this->str($b, 'department', 100), $this->actor($req));
        Audit::log($this->actor($req), 'asset_audit_started', (string)$b['name'], ['items' => $r['items']], $t);
        return $this->json($res, $r, 201);
    }

    public function audit(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $au = $this->audited((int)$a['id'], $t);
        return $this->json($res, ['audit' => $au, 'counts' => Hardware::auditCounts((int)$au['id']), 'results' => Hardware::RESULTS,
            'items' => Db::all('SELECT id, asset_id, asset_tag, hostname, serial_number, expected_location, result, found_location, note, checked_by, checked_at FROM asset_audit_items WHERE audit_id = ? ORDER BY hostname LIMIT 5000', [$au['id']])]);
    }

    /** POST audits/{id}/check {item_ids:[...], result, found_location?, note?}: only while the audit is open. */
    public function check(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $au = $this->audited((int)$a['id'], $t);
        if ($au['status'] !== 'open') throw new ApiException(409, 'conflict', 'This audit is closed.');
        $r = (string)($b['result'] ?? ''); if (!isset(Hardware::RESULTS[$r])) throw new ApiException(422, 'validation_failed', 'Unknown result.', ['result' => 'invalid']);
        $ids = array_values(array_unique(array_map('intval', is_array($b['item_ids'] ?? null) ? $b['item_ids'] : [])));
        if (!$ids || count($ids) > 1000) throw new ApiException(422, 'validation_failed', 'Choose between 1 and 1000 items.', ['item_ids' => 'invalid']);
        $loc = $this->str($b, 'found_location', 150); if ($r === 'moved' && $loc === null) throw new ApiException(422, 'validation_failed', 'Say where it was found.', ['found_location' => 'required']);
        $in = implode(',', $ids);
        $n = Db::run("UPDATE asset_audit_items SET result = ?, found_location = ?, note = ?, checked_by = ?, checked_at = UTC_TIMESTAMP() WHERE audit_id = ? AND id IN ($in)",
            [$r, $r === 'moved' ? $loc : null, $this->str($b, 'note', 300), $r === 'pending' ? null : $this->actor($req), $au['id']]);
        Audit::log($this->actor($req), 'asset_audit_checked', $au['name'], ['result' => $r, 'items' => count($ids)], $t);
        return $this->json($res, ['status' => 'ok', 'counts' => Hardware::auditCounts((int)$au['id'])]);
    }

    /** POST audits/{id}/close {unchecked_missing?}: unchecked items stop the close unless they are explicitly counted as missing. Assets themselves are not changed. */
    public function close(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $au = $this->audited((int)$a['id'], $t);
        if ($au['status'] !== 'open') throw new ApiException(409, 'conflict', 'This audit is already closed.');
        $c = Hardware::auditCounts((int)$au['id']);
        if ($c['pending'] > 0) {
            if (empty($b['unchecked_missing'])) throw new ApiException(409, 'conflict', "{$c['pending']} item(s) have not been checked. Check them, or close and count them as missing.");
            Db::run("UPDATE asset_audit_items SET result = 'missing', note = COALESCE(note, 'Not checked when the audit closed'), checked_by = ?, checked_at = UTC_TIMESTAMP() WHERE audit_id = ? AND result = 'pending'", [$this->actor($req), $au['id']]);
        }
        Db::run("UPDATE asset_audits SET status = 'closed', closed_by = ?, closed_at = UTC_TIMESTAMP() WHERE id = ?", [$this->actor($req), $au['id']]);
        $c = Hardware::auditCounts((int)$au['id']);
        Audit::log($this->actor($req), 'asset_audit_closed', $au['name'], ['found' => $c['found'], 'moved' => $c['moved'], 'missing' => $c['missing']], $t);
        return $this->json($res, ['status' => 'ok', 'counts' => $c]);
    }

    // ---------------- disposals ----------------
    public function disposals(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $money = $this->money($req);
        $rows = Db::all("SELECT a.id AS asset_id, a.asset_tag, a.hostname, a.serial_number, d.id AS record_id, d.method, d.disposed_on, d.data_wiped, d.proceeds, d.certificate_ref, d.note, d.recorded_by
                         FROM assets a LEFT JOIN asset_disposals d ON d.asset_id = a.id WHERE a.tenant_id = ? AND a.lifecycle_status = 'disposed' ORDER BY (d.id IS NOT NULL), a.hostname LIMIT 2000", [$t]);
        foreach ($rows as &$r) { if (!$money) unset($r['proceeds']); $r['documented'] = $r['record_id'] !== null; }
        unset($r);
        return $this->json($res, ['data' => $rows, 'methods' => Hardware::METHODS, 'money' => $money, 'currency' => (string)Db::val('SELECT currency FROM tenants WHERE id = ?', [$t]),
            'undocumented' => count(array_filter($rows, static fn ($r) => !$r['documented']))]);
    }

    /** POST disposals {asset_id, method, disposed_on, data_wiped, proceeds?, certificate_ref?, note?}: for an asset that is already Disposed; sending it again corrects the record. */
    public function dispose(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $b = $this->body($req);
        $as = Db::one('SELECT id, asset_tag, hostname, lifecycle_status FROM assets WHERE id = ? AND tenant_id = ?', [(int)($b['asset_id'] ?? 0), $t]) ?? throw new ApiException(404, 'not_found', 'Not found.');
        if ($as['lifecycle_status'] !== 'disposed') throw new ApiException(409, 'conflict', 'Only a disposed asset can have a disposal record. Issue a disposal document first.');
        $m = (string)($b['method'] ?? ''); if (!isset(Hardware::METHODS[$m])) throw new ApiException(422, 'validation_failed', 'Unknown disposal method.', ['method' => 'invalid']);
        $d = $this->str($b, 'disposed_on', 10, true); $dt = \DateTime::createFromFormat('!Y-m-d', (string)$d);
        if (!$dt || $dt->format('Y-m-d') !== $d || $d > date('Y-m-d')) throw new ApiException(422, 'validation_failed', 'Disposal date must be a past or current date (YYYY-MM-DD).', ['disposed_on' => 'invalid']);
        $p = null;
        if ($this->money($req) && isset($b['proceeds']) && $b['proceeds'] !== '') { if (!is_numeric($b['proceeds']) || (float)$b['proceeds'] < 0 || (float)$b['proceeds'] > 9999999999) throw new ApiException(422, 'validation_failed', 'Proceeds must be an amount of 0 or more.', ['proceeds' => 'invalid']); $p = number_format((float)$b['proceeds'], 2, '.', ''); }
        $wiped = !empty($b['data_wiped']) ? 1 : 0;
        if ($m === 'sell' && !$wiped) throw new ApiException(422, 'validation_failed', 'Confirm the data was wiped before a device is sold.', ['data_wiped' => 'required']);
        Db::run('INSERT INTO asset_disposals (tenant_id, asset_id, asset_tag, hostname, method, disposed_on, data_wiped, proceeds, certificate_ref, note, recorded_by) VALUES (?,?,?,?,?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE method = VALUES(method), disposed_on = VALUES(disposed_on), data_wiped = VALUES(data_wiped), proceeds = IF(?, VALUES(proceeds), proceeds), certificate_ref = VALUES(certificate_ref), note = VALUES(note), recorded_by = VALUES(recorded_by)',
            [$t, $as['id'], $as['asset_tag'], $as['hostname'], $m, $d, $wiped, $p, $this->str($b, 'certificate_ref', 100), $this->str($b, 'note', 300), $this->actor($req), $p !== null ? 1 : 0]);
        Audit::log($this->actor($req), 'asset_disposal_recorded', $as['hostname'], ['method' => $m, 'data_wiped' => (bool)$wiped], $t);   // never the proceeds
        return $this->json($res, ['status' => 'ok'], 201);
    }
}
