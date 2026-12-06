<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, Audit, Db, Renewals};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Saip\Security\Rbac;
use Slim\Routing\RouteCollectorProxy as Group;

/**
 * Suppliers, contracts and the financial block of an asset. Everything is scoped to the signed-in company.
 * Money (asset cost, salvage value, contract cost) is only returned and accepted for roles holding assets.financial.read.
 */
final class ProcurementModule extends Controller
{
    public const TYPES = ['warranty' => 'Warranty', 'support' => 'Support', 'maintenance' => 'Maintenance', 'lease' => 'Lease', 'license' => 'Software license'];

    public static function register(Group $g): void
    {
        $g->get('/assets/suppliers', [self::class, 'suppliers'])->add(new Need('assets.read'));
        $g->post('/assets/suppliers', [self::class, 'saveSupplier'])->add(new Need('assets.write'));
        $g->post('/assets/suppliers/{id:\d+}', [self::class, 'saveSupplier'])->add(new Need('assets.write'));
        $g->delete('/assets/suppliers/{id:\d+}', [self::class, 'deleteSupplier'])->add(new Need('assets.write'));
        $g->get('/assets/contracts', [self::class, 'contracts'])->add(new Need('assets.read'));
        $g->post('/assets/contracts', [self::class, 'saveContract'])->add(new Need('assets.write'));
        $g->post('/assets/contracts/{id:\d+}', [self::class, 'saveContract'])->add(new Need('assets.write'));
        $g->delete('/assets/contracts/{id:\d+}', [self::class, 'deleteContract'])->add(new Need('assets.write'));
        $g->post('/assets/contracts/{id:\d+}/assets', [self::class, 'linkAssets'])->add(new Need('assets.write'));
        $g->get('/assets/{id:\d+}/financial', [self::class, 'financial'])->add(new Need('assets.financial.read'));
        $g->post('/assets/{id:\d+}/financial', [self::class, 'saveFinancial'])->add(new Need('assets.financial.read'));
    }

    private function money(Request $req): bool { return Rbac::can((string)$this->user($req)['role'], 'assets.financial.read'); }

    private function date(array $b, string $k): ?string
    {
        $v = $this->str($b, $k, 10); if ($v === null) return null;
        $d = \DateTime::createFromFormat('!Y-m-d', $v);
        if (!$d || $d->format('Y-m-d') !== $v) throw new ApiException(422, 'validation_failed', "$k must be a date (YYYY-MM-DD).", [$k => 'invalid']);
        return $v;
    }

    private function amount(array $b, string $k): ?string
    {
        $v = $b[$k] ?? null; if ($v === null || $v === '') return null;
        if (!is_numeric($v) || (float)$v < 0 || (float)$v > 9999999999) throw new ApiException(422, 'validation_failed', "$k must be an amount of 0 or more.", [$k => 'invalid']);
        return number_format((float)$v, 2, '.', '');
    }

    private function url(array $b, string $k): ?string
    {
        $v = $this->str($b, $k, 500); if ($v === null) return null;
        if (!filter_var($v, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $v)) throw new ApiException(422, 'validation_failed', "$k must be an http or https link.", [$k => 'invalid']);
        return $v;
    }

    /** @return array<string,mixed> */
    private function owned(string $table, int $id, int $tenant): array
    {
        $r = Db::one("SELECT * FROM `$table` WHERE id = ? AND tenant_id = ?", [$id, $tenant]);
        if (!$r) throw new ApiException(404, 'not_found', 'Not found.');
        return $r;
    }

    // ---------------- suppliers ----------------
    public function suppliers(Request $req, Response $res): Response
    {
        $t = $this->tid($req);
        return $this->json($res, ['data' => Db::all('SELECT s.*, (SELECT COUNT(*) FROM assets a WHERE a.supplier_id = s.id) AS asset_count, (SELECT COUNT(*) FROM contracts c WHERE c.supplier_id = s.id) AS contract_count,
                                                            (SELECT MIN(c.end_date) FROM contracts c WHERE c.supplier_id = s.id AND c.renewal_status IN (\'active\', \'renewing\') AND c.end_date >= CURDATE()) AS next_contract_end,
                                                            CASE WHEN s.next_review IS NULL THEN NULL ELSE DATEDIFF(s.next_review, CURDATE()) END AS review_days
                                                     FROM suppliers s WHERE s.tenant_id = ? ORDER BY s.name', [$t]), 'categories' => Renewals::CATEGORIES]);
    }

    public function saveSupplier(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $id = (int)($a['id'] ?? 0);
        $name = $this->str($b, 'name', 150, true);
        $email = $this->str($b, 'contact_email', 190);
        if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new ApiException(422, 'validation_failed', 'Contact email is not valid.', ['contact_email' => 'invalid']);
        $site = $this->str($b, 'website', 255);
        if ($site !== null && !preg_match('#^https?://#i', $site)) throw new ApiException(422, 'validation_failed', 'Website must start with http:// or https://.', ['website' => 'invalid']);
        $cat = $this->str($b, 'category', 40); if ($cat !== null && !isset(Renewals::CATEGORIES[$cat])) throw new ApiException(422, 'validation_failed', 'Unknown vendor category.', ['category' => 'invalid']);
        $stat = (string)($b['status'] ?? 'active'); if (!in_array($stat, ['active', 'under_review', 'inactive'], true)) throw new ApiException(422, 'validation_failed', 'Unknown vendor status.', ['status' => 'invalid']);
        $risk = $this->str($b, 'risk', 10); if ($risk !== null && !in_array($risk, ['low', 'medium', 'high'], true)) throw new ApiException(422, 'validation_failed', 'Risk must be low, medium or high.', ['risk' => 'invalid']);
        $f = [$name, $this->str($b, 'contact_name', 150), $email, $this->str($b, 'phone', 60), $this->str($b, 'account_number', 100), $site, $this->str($b, 'notes', 500), $cat, $stat, $risk, $this->date($b, 'next_review')];
        if (Db::val('SELECT 1 FROM suppliers WHERE tenant_id = ? AND name = ? AND id <> ?', [$t, $name, $id])) throw new ApiException(409, 'duplicate', 'A supplier with this name already exists.', ['name' => 'duplicate']);
        if ($id) {
            $this->owned('suppliers', $id, $t);
            Db::run('UPDATE suppliers SET name=?, contact_name=?, contact_email=?, phone=?, account_number=?, website=?, notes=?, category=?, status=?, risk=?, next_review=? WHERE id=? AND tenant_id=?', [...$f, $id, $t]);
        } else {
            Db::run('INSERT INTO suppliers (name, contact_name, contact_email, phone, account_number, website, notes, category, status, risk, next_review, tenant_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)', [...$f, $t]);
            $id = (int)Db::insertId();
        }
        Audit::log($this->actor($req), $a ? 'supplier_updated' : 'supplier_created', $name, [], $t);
        return $this->json($res, ['status' => 'ok', 'id' => $id], $a ? 200 : 201);
    }

    public function deleteSupplier(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $s = $this->owned('suppliers', (int)$a['id'], $t);
        Db::run('UPDATE assets SET supplier_id = NULL WHERE supplier_id = ? AND tenant_id = ?', [$s['id'], $t]);   // contracts keep going: their supplier falls back to none
        Db::run('DELETE FROM suppliers WHERE id = ? AND tenant_id = ?', [$s['id'], $t]);
        Audit::log($this->actor($req), 'supplier_deleted', $s['name'], [], $t);
        return $this->json($res, ['status' => 'ok']);
    }

    // ---------------- contracts ----------------
    public function contracts(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $money = $this->money($req); $asset = (int)$this->q($req, 'asset_id', 0);
        $sql = 'SELECT c.*, s.name AS supplier_name, (SELECT COUNT(*) FROM contract_assets x WHERE x.contract_id = c.id) AS asset_count,
                       CASE WHEN c.end_date IS NULL THEN NULL ELSE DATEDIFF(c.end_date, CURDATE()) END AS days_left
                FROM contracts c LEFT JOIN suppliers s ON s.id = c.supplier_id WHERE c.tenant_id = ?';
        $args = [$t];
        if ($asset) { $sql .= ' AND c.id IN (SELECT contract_id FROM contract_assets WHERE asset_id = ?)'; $args[] = $asset; }
        $rows = Db::all($sql . ' ORDER BY (c.end_date IS NULL), c.end_date', $args);
        foreach ($rows as &$r) { if (!$money) unset($r['cost']); }
        unset($r);
        $ids = array_column($rows, 'id');
        $links = $ids ? Db::all('SELECT x.contract_id, x.asset_id, a.hostname FROM contract_assets x JOIN assets a ON a.id = x.asset_id WHERE x.contract_id IN (' . implode(',', array_map('intval', $ids)) . ')') : [];
        foreach ($rows as &$r) $r['assets'] = array_values(array_map(static fn ($l) => ['id' => (int)$l['asset_id'], 'hostname' => $l['hostname']], array_filter($links, static fn ($l) => (int)$l['contract_id'] === (int)$r['id'])));
        unset($r);
        return $this->json($res, ['data' => $rows, 'types' => self::TYPES, 'money' => $money, 'currency' => (string)Db::val('SELECT currency FROM tenants WHERE id = ?', [$t])]);
    }

    public function saveContract(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $id = (int)($a['id'] ?? 0);
        $type = (string)($b['contract_type'] ?? 'support');
        if (!isset(self::TYPES[$type])) throw new ApiException(422, 'validation_failed', 'Unknown contract type.', ['contract_type' => 'invalid']);
        $sup = isset($b['supplier_id']) && $b['supplier_id'] !== '' ? (int)$b['supplier_id'] : null;
        if ($sup !== null) $this->owned('suppliers', $sup, $t);
        $start = $this->date($b, 'start_date'); $end = $this->date($b, 'end_date');
        if ($start && $end && $end < $start) throw new ApiException(422, 'validation_failed', 'End date is before the start date.', ['end_date' => 'invalid']);
        $notice = $b['renewal_notice_days'] ?? null;
        if ($notice !== null && $notice !== '' && (!is_numeric($notice) || (int)$notice < 0 || (int)$notice > 3650)) throw new ApiException(422, 'validation_failed', 'Renewal notice must be a number of days.', ['renewal_notice_days' => 'invalid']);
        $f = ['contract_type' => $type, 'supplier_id' => $sup, 'contract_number' => $this->str($b, 'contract_number', 100), 'title' => $this->str($b, 'title', 150, true), 'start_date' => $start, 'end_date' => $end,
              'renewal_notice_days' => $notice === null || $notice === '' ? null : (int)$notice, 'document_url' => $this->url($b, 'document_url'), 'notes' => $this->str($b, 'notes', 500),
              'auto_renew' => !empty($b['auto_renew']) ? 1 : 0, 'renewal_owner' => $this->str($b, 'renewal_owner', 100)];
        $la = $this->str($b, 'lease_end_action', 10); if ($la !== null && !in_array($la, ['return', 'buy', 'extend'], true)) throw new ApiException(422, 'validation_failed', 'Lease end action must be return, buy or extend.', ['lease_end_action' => 'invalid']);
        $f['lease_end_action'] = $type === 'lease' ? $la : null;
        if (isset($b['renewal_status'])) { if (!isset(Renewals::STATUS[(string)$b['renewal_status']])) throw new ApiException(422, 'validation_failed', 'Unknown renewal status.', ['renewal_status' => 'invalid']); $f['renewal_status'] = (string)$b['renewal_status']; }
        if ($this->money($req) && array_key_exists('cost', $b)) $f['cost'] = $this->amount($b, 'cost');
        if ($this->money($req) && array_key_exists('buyout_cost', $b)) $f['buyout_cost'] = $this->amount($b, 'buyout_cost');
        if ($id) {
            $this->owned('contracts', $id, $t);
            Db::run('UPDATE contracts SET ' . implode(', ', array_map(static fn ($k) => "`$k` = ?", array_keys($f))) . ' WHERE id = ? AND tenant_id = ?', [...array_values($f), $id, $t]);
        } else {
            $f['tenant_id'] = $t;
            Db::run('INSERT INTO contracts (' . implode(', ', array_map(static fn ($k) => "`$k`", array_keys($f))) . ') VALUES (' . implode(',', array_fill(0, count($f), '?')) . ')', array_values($f));
            $id = (int)Db::insertId();
        }
        Audit::log($this->actor($req), $a ? 'contract_updated' : 'contract_created', (string)$f['title'], [], $t);
        return $this->json($res, ['status' => 'ok', 'id' => $id], $a ? 200 : 201);
    }

    public function deleteContract(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $c = $this->owned('contracts', (int)$a['id'], $t);
        Db::run('DELETE FROM contracts WHERE id = ? AND tenant_id = ?', [$c['id'], $t]);
        Audit::log($this->actor($req), 'contract_deleted', $c['title'], [], $t);
        return $this->json($res, ['status' => 'ok']);
    }

    /** POST contracts/{id}/assets {asset_ids:[...]}: replaces the set of assets the contract covers. */
    public function linkAssets(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $c = $this->owned('contracts', (int)$a['id'], $t);
        $ids = array_values(array_unique(array_map('intval', is_array($b['asset_ids'] ?? null) ? $b['asset_ids'] : [])));
        if (count($ids) > 2000) throw new ApiException(422, 'validation_failed', 'Too many assets at once (2000 at most).');
        $ok = $ids ? array_map('intval', array_column(Db::all('SELECT id FROM assets WHERE tenant_id = ? AND id IN (' . implode(',', $ids) . ')', [$t]), 'id')) : [];
        if (count($ok) !== count($ids)) throw new ApiException(422, 'validation_failed', 'Some assets do not exist.', ['asset_ids' => 'invalid']);
        $pdo = Db::pdo(); $pdo->beginTransaction();
        try {
            Db::run('DELETE FROM contract_assets WHERE contract_id = ?', [$c['id']]);
            foreach ($ids as $i) Db::run('INSERT INTO contract_assets (contract_id, asset_id) VALUES (?,?)', [$c['id'], $i]);
            $pdo->commit();
        } catch (\Throwable $e) { $pdo->rollBack(); throw $e; }
        Audit::log($this->actor($req), 'contract_assets_set', $c['title'], ['assets' => count($ids)], $t);
        return $this->json($res, ['status' => 'ok', 'assets' => count($ids)]);
    }

    // ---------------- financial ----------------
    /**
     * Straight-line depreciation by whole months from the in-service date (purchase date when that is empty) over the useful life.
     * Book value is always calculated here, never stored, so it cannot drift from the inputs.
     * @return array{book_value:?string,accumulated:?string,months_used:?int,fully_depreciated:bool}
     */
    public static function depreciation(array $a, ?\DateTimeInterface $now = null): array
    {
        $none = ['book_value' => null, 'accumulated' => null, 'months_used' => null, 'fully_depreciated' => false];
        if ($a['cost'] === null || $a['cost'] === '') return $none;
        $cost = (float)$a['cost']; $salvage = min($cost, (float)($a['salvage_value'] ?? 0));
        $from = $a['in_service_date'] ?? $a['purchase_date'] ?? null; $life = (int)($a['useful_life_months'] ?? 0);
        if (($a['depreciation_method'] ?? 'straight_line') === 'none' || !$from || $life <= 0) return ['book_value' => number_format($cost, 2, '.', ''), 'accumulated' => '0.00', 'months_used' => null, 'fully_depreciated' => false];
        $d = new \DateTime((string)$from); $n = $now ?? new \DateTime('today');
        $mo = max(0, ($n->format('Y') - $d->format('Y')) * 12 + ($n->format('n') - $d->format('n')) - ((int)$n->format('j') < (int)$d->format('j') ? 1 : 0));
        $used = min($life, $mo); $acc = ($cost - $salvage) * $used / $life;
        return ['book_value' => number_format($cost - $acc, 2, '.', ''), 'accumulated' => number_format($acc, 2, '.', ''), 'months_used' => $used, 'fully_depreciated' => $used >= $life];
    }

    public function financial(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $r = $this->owned('assets', (int)$a['id'], $t);
        return $this->json($res, ['data' => [
            'supplier_id' => $r['supplier_id'], 'cost' => $r['cost'], 'po_number' => $r['po_number'], 'invoice_number' => $r['invoice_number'], 'salvage_value' => $r['salvage_value'],
            'depreciation_method' => $r['depreciation_method'], 'gl_code' => $r['gl_code'], 'currency' => (string)Db::val('SELECT currency FROM tenants WHERE id = ?', [$t]),
            'depreciation' => self::depreciation($r)]]);
    }

    public function saveFinancial(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $r = $this->owned('assets', (int)$a['id'], $t);
        $new = [];
        if (array_key_exists('supplier_id', $b)) {
            $s = $b['supplier_id'] === null || $b['supplier_id'] === '' ? null : (int)$b['supplier_id'];
            if ($s !== null) $this->owned('suppliers', $s, $t);
            $new['supplier_id'] = $s;
        }
        foreach (['cost', 'salvage_value'] as $k) if (array_key_exists($k, $b)) $new[$k] = $this->amount($b, $k);
        foreach (['po_number' => 100, 'invoice_number' => 100, 'gl_code' => 60] as $k => $max) if (array_key_exists($k, $b)) $new[$k] = $this->str($b, $k, $max);
        if (array_key_exists('depreciation_method', $b)) {
            if (!in_array($b['depreciation_method'], ['straight_line', 'none'], true)) throw new ApiException(422, 'validation_failed', 'Depreciation method must be straight_line or none.', ['depreciation_method' => 'invalid']);
            $new['depreciation_method'] = $b['depreciation_method'];
        }
        $cost = array_key_exists('cost', $new) ? $new['cost'] : $r['cost']; $salv = array_key_exists('salvage_value', $new) ? $new['salvage_value'] : $r['salvage_value'];
        if ($cost !== null && $salv !== null && (float)$salv > (float)$cost) throw new ApiException(422, 'validation_failed', 'Salvage value cannot be more than the cost.', ['salvage_value' => 'invalid']);
        if ($new) Db::run('UPDATE assets SET ' . implode(', ', array_map(static fn ($k) => "`$k` = ?", array_keys($new))) . ', updated_at = UTC_TIMESTAMP() WHERE id = ?', [...array_values($new), $r['id']]);
        Audit::log($this->actor($req), 'asset_financial_updated', $r['hostname'], ['fields' => array_keys($new)], $t);   // field names only, never the amounts
        return $this->json($res, ['status' => 'ok']);
    }
}
