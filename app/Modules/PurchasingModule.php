<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, Assets, AssetTypes, Audit, Db, Purchasing};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Saip\Security\Rbac;
use Slim\Routing\RouteCollectorProxy as Group;

/**
 * Hardware purchasing: requests with an approval step, purchase orders with lines, and receiving that creates in-stock assets.
 * Everything is scoped to the signed-in company. Money is only accepted and returned for roles holding assets.financial.read.
 * Deciding on a request needs assets.lifecycle, and nobody can decide on their own request.
 */
final class PurchasingModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->get('/purchasing/requests', [self::class, 'requests'])->add(new Need('assets.read'));
        $g->post('/purchasing/requests', [self::class, 'createRequest'])->add(new Need('assets.write'));
        $g->post('/purchasing/requests/{id:\d+}/decide', [self::class, 'decide'])->add(new Need('assets.lifecycle'));
        $g->post('/purchasing/requests/{id:\d+}/cancel', [self::class, 'cancelRequest'])->add(new Need('assets.write'));
        $g->get('/purchasing/orders', [self::class, 'orders'])->add(new Need('assets.read'));
        $g->get('/purchasing/orders/{id:\d+}', [self::class, 'order'])->add(new Need('assets.read'));
        $g->post('/purchasing/orders', [self::class, 'createOrder'])->add(new Need('assets.write'));
        $g->post('/purchasing/orders/{id:\d+}/place', [self::class, 'place'])->add(new Need('assets.write'));
        $g->post('/purchasing/orders/{id:\d+}/cancel', [self::class, 'cancelOrder'])->add(new Need('assets.write'));
        $g->post('/purchasing/orders/{id:\d+}/receive', [self::class, 'receive'])->add(new Need('assets.write'));
    }

    private function money(Request $req): bool { return Rbac::can((string)$this->user($req)['role'], 'assets.financial.read'); }

    private function amount(mixed $v, string $k): ?string
    {
        if ($v === null || $v === '') return null;
        if (!is_numeric($v) || (float)$v < 0 || (float)$v > 9999999999) throw new ApiException(422, 'validation_failed', "$k must be an amount of 0 or more.", [$k => 'invalid']);
        return number_format((float)$v, 2, '.', '');
    }

    private function date(array $b, string $k): ?string
    {
        $v = $this->str($b, $k, 10); if ($v === null) return null;
        $d = \DateTime::createFromFormat('!Y-m-d', $v);
        if (!$d || $d->format('Y-m-d') !== $v) throw new ApiException(422, 'validation_failed', "$k must be a date (YYYY-MM-DD).", [$k => 'invalid']);
        return $v;
    }

    private function typeKey(mixed $v): ?string
    {
        if ($v === null || $v === '') return null;
        if (!is_string($v) || !AssetTypes::info($v)) throw new ApiException(422, 'validation_failed', 'Unknown asset type.', ['type_key' => 'invalid']);
        return $v;
    }

    private function owned(string $table, int $id, int $t): array
    {
        return Db::one("SELECT * FROM `$table` WHERE id = ? AND tenant_id = ?", [$id, $t]) ?? throw new ApiException(404, 'not_found', 'Not found.');
    }

    // ---------------- requests ----------------
    public function requests(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $money = $this->money($req);
        $rows = Db::all('SELECT r.*, p.po_number FROM asset_requests r LEFT JOIN purchase_orders p ON p.id = r.po_id WHERE r.tenant_id = ? ORDER BY r.id DESC LIMIT 2000', [$t]);
        foreach ($rows as &$r) { if (!$money) unset($r['est_cost']); $r['type_label'] = $r['type_key'] ? AssetTypes::label($r['type_key']) : null; }
        unset($r);
        return $this->json($res, ['data' => $rows, 'statuses' => Purchasing::REQ_STATUS, 'money' => $money, 'currency' => (string)Db::val('SELECT currency FROM tenants WHERE id = ?', [$t])]);
    }

    public function createRequest(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $b = $this->body($req);
        $qty = (int)($b['quantity'] ?? 1); if ($qty < 1 || $qty > 1000) throw new ApiException(422, 'validation_failed', 'Quantity must be between 1 and 1000.', ['quantity' => 'invalid']);
        $title = $this->str($b, 'title', 150, true); $type = $this->typeKey($b['type_key'] ?? null);
        $est = $this->money($req) ? $this->amount($b['est_cost'] ?? null, 'est_cost') : null;
        $num = Purchasing::number($t, 'req');
        Db::run('INSERT INTO asset_requests (tenant_id, req_number, title, type_key, quantity, est_cost, department, justification, needed_by, requested_by) VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$t, $num, $title, $type, $qty, $est, $this->str($b, 'department', 100), $this->str($b, 'justification', 500), $this->date($b, 'needed_by'), $this->actor($req)]);
        $id = (int)Db::insertId();
        Audit::log($this->actor($req), 'asset_request_created', $num, ['title' => $title, 'quantity' => $qty], $t);
        return $this->json($res, ['id' => $id, 'req_number' => $num], 201);
    }

    /** POST requests/{id}/decide {decision: approve|reject, note}. Only a submitted request, and never by the person who made it. */
    public function decide(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $r = $this->owned('asset_requests', (int)$a['id'], $t);
        $d = (string)($b['decision'] ?? ''); if (!in_array($d, ['approve', 'reject'], true)) throw new ApiException(422, 'validation_failed', 'Decision must be approve or reject.', ['decision' => 'invalid']);
        if ($r['status'] !== 'submitted') throw new ApiException(409, 'conflict', 'Only a submitted request can be decided.');
        if ($r['requested_by'] === $this->actor($req)) throw new ApiException(409, 'conflict', 'You cannot decide on your own request.');
        $note = $this->str($b, 'note', 300);
        Db::run('UPDATE asset_requests SET status = ?, decided_by = ?, decided_at = UTC_TIMESTAMP(), decision_note = ? WHERE id = ? AND tenant_id = ?', [$d === 'approve' ? 'approved' : 'rejected', $this->actor($req), $note, $r['id'], $t]);
        Audit::log($this->actor($req), $d === 'approve' ? 'asset_request_approved' : 'asset_request_rejected', $r['req_number'], [], $t);
        return $this->json($res, ['status' => 'ok']);
    }

    public function cancelRequest(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $r = $this->owned('asset_requests', (int)$a['id'], $t);
        if (!in_array($r['status'], ['submitted', 'approved'], true)) throw new ApiException(409, 'conflict', 'Only a submitted or approved request can be cancelled.');
        Db::run("UPDATE asset_requests SET status = 'cancelled' WHERE id = ? AND tenant_id = ?", [$r['id'], $t]);
        Audit::log($this->actor($req), 'asset_request_cancelled', $r['req_number'], [], $t);
        return $this->json($res, ['status' => 'ok']);
    }

    // ---------------- orders ----------------
    public function orders(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $money = $this->money($req);
        $rows = Db::all('SELECT p.id, p.po_number, p.status, p.order_date, p.expected_date, p.supplier_id, s.name AS supplier_name, p.created_by,
                                (SELECT COALESCE(SUM(l.quantity),0) FROM purchase_order_lines l WHERE l.po_id = p.id) AS qty,
                                (SELECT COALESCE(SUM(l.received_qty),0) FROM purchase_order_lines l WHERE l.po_id = p.id) AS received,
                                (SELECT SUM(l.quantity * l.unit_cost) FROM purchase_order_lines l WHERE l.po_id = p.id) AS total,
                                CASE WHEN p.expected_date IS NULL OR p.status NOT IN (\'ordered\', \'partial\') THEN NULL ELSE DATEDIFF(p.expected_date, CURDATE()) END AS days_to_expected
                         FROM purchase_orders p LEFT JOIN suppliers s ON s.id = p.supplier_id WHERE p.tenant_id = ? ORDER BY p.id DESC LIMIT 2000', [$t]);
        foreach ($rows as &$r) { $r['qty'] = (int)$r['qty']; $r['received'] = (int)$r['received']; if (!$money) unset($r['total']); }
        unset($r);
        return $this->json($res, ['data' => $rows, 'statuses' => Purchasing::PO_STATUS, 'money' => $money, 'currency' => (string)Db::val('SELECT currency FROM tenants WHERE id = ?', [$t])]);
    }

    public function order(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $money = $this->money($req); $p = $this->owned('purchase_orders', (int)$a['id'], $t);
        $lines = Db::all('SELECT * FROM purchase_order_lines WHERE po_id = ? ORDER BY id', [$p['id']]);
        foreach ($lines as &$l) { if (!$money) unset($l['unit_cost']); $l['type_label'] = $l['type_key'] ? AssetTypes::label($l['type_key']) : null; }
        unset($l);
        $assets = Db::all('SELECT a.id, a.asset_tag, a.serial_number, a.po_line_id FROM assets a WHERE a.tenant_id = ? AND a.po_line_id IN (SELECT id FROM purchase_order_lines WHERE po_id = ?) ORDER BY a.id', [$t, $p['id']]);
        $p['supplier_name'] = $p['supplier_id'] ? Db::val('SELECT name FROM suppliers WHERE id = ?', [$p['supplier_id']]) : null;
        return $this->json($res, ['order' => $p, 'lines' => $lines, 'receipts' => Db::all('SELECT id, line_id, qty, received_on, received_by, note FROM po_receipts WHERE po_id = ? ORDER BY id', [$p['id']]), 'assets' => $assets, 'money' => $money]);
    }

    /** POST orders {supplier_id?, request_id?, expected_date?, notes?, lines:[{description,type_key,manufacturer,model,quantity,unit_cost}]}. A request fills in one line when no lines are sent. */
    public function createOrder(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $money = $this->money($req);
        $sup = isset($b['supplier_id']) && $b['supplier_id'] !== '' ? (int)$b['supplier_id'] : null;
        if ($sup !== null) $this->owned('suppliers', $sup, $t);
        $request = null;
        if (!empty($b['request_id'])) {
            $request = $this->owned('asset_requests', (int)$b['request_id'], $t);
            if ($request['status'] !== 'approved') throw new ApiException(409, 'conflict', 'Only an approved request can be turned into an order.');
        }
        $in = is_array($b['lines'] ?? null) ? $b['lines'] : [];
        if (!$in && $request) $in = [['description' => $request['title'], 'type_key' => $request['type_key'], 'quantity' => $request['quantity'], 'unit_cost' => $money ? $request['est_cost'] : null]];
        if (!$in || count($in) > 50) throw new ApiException(422, 'validation_failed', 'An order needs between 1 and 50 lines.', ['lines' => 'invalid']);
        $lines = [];
        foreach ($in as $i => $l) {
            if (!is_array($l)) throw new ApiException(422, 'validation_failed', 'Line ' . ($i + 1) . ' is not valid.', ['lines' => 'invalid']);
            $desc = trim((string)($l['description'] ?? '')); if ($desc === '' || mb_strlen($desc) > 200) throw new ApiException(422, 'validation_failed', 'Line ' . ($i + 1) . ' needs a description (200 characters at most).', ['lines' => 'invalid']);
            $q = (int)($l['quantity'] ?? 1); if ($q < 1 || $q > 1000) throw new ApiException(422, 'validation_failed', 'Line ' . ($i + 1) . ': quantity must be between 1 and 1000.', ['lines' => 'invalid']);
            $lines[] = [$desc, $this->typeKey($l['type_key'] ?? null), $this->cut($l['manufacturer'] ?? null, 100), $this->cut($l['model'] ?? null, 150), $q, $money ? $this->amount($l['unit_cost'] ?? null, 'unit_cost') : null];
        }
        $num = $this->str($b, 'po_number', 40);
        if ($num !== null) { if (Db::val('SELECT 1 FROM purchase_orders WHERE tenant_id = ? AND po_number = ?', [$t, $num])) throw new ApiException(409, 'duplicate', 'This PO number is already used.', ['po_number' => 'duplicate']); }
        else $num = Purchasing::number($t, 'po');
        $pdo = Db::pdo(); $pdo->beginTransaction();
        try {
            Db::run('INSERT INTO purchase_orders (tenant_id, po_number, supplier_id, expected_date, notes, created_by) VALUES (?,?,?,?,?,?)', [$t, $num, $sup, $this->date($b, 'expected_date'), $this->str($b, 'notes', 500), $this->actor($req)]);
            $id = (int)Db::insertId();
            foreach ($lines as $l) Db::run('INSERT INTO purchase_order_lines (po_id, tenant_id, description, type_key, manufacturer, model, quantity, unit_cost) VALUES (?,?,?,?,?,?,?,?)', [$id, $t, ...$l]);
            if ($request) Db::run("UPDATE asset_requests SET status = 'ordered', po_id = ? WHERE id = ? AND tenant_id = ?", [$id, $request['id'], $t]);
            $pdo->commit();
        } catch (\Throwable $e) { $pdo->rollBack(); throw $e; }
        Audit::log($this->actor($req), 'purchase_order_created', $num, ['lines' => count($lines), 'request' => $request['req_number'] ?? null], $t);
        return $this->json($res, ['id' => $id, 'po_number' => $num], 201);
    }

    private function cut(mixed $v, int $max): ?string
    {
        if ($v === null || $v === '') return null; if (!is_string($v)) throw new ApiException(422, 'validation_failed', 'Text expected.');
        $v = trim($v); return $v === '' ? null : mb_substr($v, 0, $max);
    }

    public function place(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $p = $this->owned('purchase_orders', (int)$a['id'], $t);
        if ($p['status'] !== 'draft') throw new ApiException(409, 'conflict', 'Only a draft order can be placed.');
        Db::run("UPDATE purchase_orders SET status = 'ordered', order_date = CURDATE() WHERE id = ? AND tenant_id = ?", [$p['id'], $t]);
        Audit::log($this->actor($req), 'purchase_order_placed', $p['po_number'], [], $t);
        return $this->json($res, ['status' => 'ok']);
    }

    public function cancelOrder(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $p = $this->owned('purchase_orders', (int)$a['id'], $t);
        if (!in_array($p['status'], ['draft', 'ordered'], true) || Db::val('SELECT 1 FROM po_receipts WHERE po_id = ?', [$p['id']])) throw new ApiException(409, 'conflict', 'Only an order with nothing received can be cancelled.');
        Db::run("UPDATE purchase_orders SET status = 'cancelled' WHERE id = ? AND tenant_id = ?", [$p['id'], $t]);
        Db::run("UPDATE asset_requests SET status = 'approved', po_id = NULL WHERE po_id = ? AND tenant_id = ? AND status = 'ordered'", [$p['id'], $t]);   // the request can be ordered again
        Audit::log($this->actor($req), 'purchase_order_cancelled', $p['po_number'], [], $t);
        return $this->json($res, ['status' => 'ok']);
    }

    /** POST orders/{id}/receive {line_id, qty, serials?:[...], received_on?, note?}: creates one in-stock asset per unit received. */
    public function receive(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $p = $this->owned('purchase_orders', (int)$a['id'], $t);
        if (!in_array($p['status'], ['ordered', 'partial'], true)) throw new ApiException(409, 'conflict', 'Only a placed order can receive items.');
        $line = Db::one('SELECT * FROM purchase_order_lines WHERE id = ? AND po_id = ?', [(int)($b['line_id'] ?? 0), $p['id']]) ?? throw new ApiException(422, 'validation_failed', 'Choose a line of this order.', ['line_id' => 'invalid']);
        $qty = (int)($b['qty'] ?? 0); $left = (int)$line['quantity'] - (int)$line['received_qty'];
        if ($qty < 1 || $qty > $left) throw new ApiException(422, 'validation_failed', "Quantity must be between 1 and $left (what is still to arrive).", ['qty' => 'invalid']);
        $serials = [];
        foreach (is_array($b['serials'] ?? null) ? $b['serials'] : [] as $s) { $s = trim((string)$s); if ($s !== '') $serials[] = $s; }
        if (count($serials) > $qty) throw new ApiException(422, 'validation_failed', 'More serial numbers than units.', ['serials' => 'invalid']);
        if (count(array_unique(array_map('mb_strtolower', $serials))) !== count($serials) || array_filter($serials, static fn ($s) => mb_strlen($s) > 64)) throw new ApiException(422, 'validation_failed', 'Serial numbers must be unique and 64 characters at most.', ['serials' => 'invalid']);
        if ($serials && Db::val('SELECT 1 FROM assets WHERE tenant_id = ? AND serial_number IN (' . implode(',', array_fill(0, count($serials), '?')) . ') LIMIT 1', [$t, ...$serials])) throw new ApiException(409, 'duplicate', 'A serial number is already in the register.', ['serials' => 'duplicate']);
        $on = $this->date($b, 'received_on') ?? date('Y-m-d'); if ($on > date('Y-m-d')) throw new ApiException(422, 'validation_failed', 'The receiving date cannot be in the future.', ['received_on' => 'invalid']);
        \Saip\Licence::assertRoom($t, $qty);
        $ids = Purchasing::receive($t, $p, $line, $qty, $serials, $on, $this->actor($req), $this->str($b, 'note', 300));
        Audit::log($this->actor($req), 'purchase_order_received', $p['po_number'], ['line' => $line['description'], 'qty' => $qty], $t);
        return $this->json($res, ['status' => 'ok', 'asset_ids' => $ids], 201);
    }
}
