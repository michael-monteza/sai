<?php
declare(strict_types=1);

namespace Saip;

/** Hardware purchasing (Phase 4): numbering and receiving. Requests and orders themselves are handled by PurchasingModule. */
final class Purchasing
{
    public const REQ_STATUS = ['submitted' => 'Submitted', 'approved' => 'Approved', 'rejected' => 'Rejected', 'ordered' => 'Ordered', 'fulfilled' => 'Fulfilled', 'cancelled' => 'Cancelled'];
    public const PO_STATUS = ['draft' => 'Draft', 'ordered' => 'Ordered', 'partial' => 'Partly received', 'received' => 'Received', 'cancelled' => 'Cancelled'];

    /** Next number of a kind for the company (REQ-00001, PO-00001); the counter row is never reused, so numbers are not either. */
    public static function number(int $tenant, string $kind): string
    {
        Db::run('INSERT IGNORE INTO purchasing_counters (tenant_id, kind) VALUES (?,?)', [$tenant, $kind]);
        Db::run('UPDATE purchasing_counters SET next_no = LAST_INSERT_ID(next_no) + 1 WHERE tenant_id = ? AND kind = ?', [$tenant, $kind]);
        return sprintf('%s-%05d', $kind === 'req' ? 'REQ' : 'PO', (int)Db::val('SELECT LAST_INSERT_ID()'));
    }

    /**
     * Receives $qty units of a line: one in-stock managed asset per unit (tagged, serial number when given), the line and order status
     * move on, and a linked request becomes fulfilled when everything has arrived. The caller has checked the quantity and the serial numbers.
     * @param list<string> $serials
     * @return list<int> new asset ids
     */
    public static function receive(int $tenant, array $po, array $line, int $qty, array $serials, string $on, string $actor, ?string $note): array
    {
        $sup = $po['supplier_id'] ? (string)Db::val('SELECT name FROM suppliers WHERE id = ? AND tenant_id = ?', [$po['supplier_id'], $tenant]) : null;
        [$tk, $label] = AssetTypes::normalise(null, $line['type_key']);
        $ids = []; $pdo = Db::pdo(); $pdo->beginTransaction();
        try {
            for ($i = 0; $i < $qty; $i++) {
                Db::run("INSERT INTO assets (tenant_id, hostname, serial_number, asset_type, type_key, manufacturer, model, vendor, purchase_date, po_number, cost, supplier_id, po_line_id, state, source, lifecycle_status, state_changed_at, state_changed_by)
                         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?, 'managed', 'purchase', 'in_stock', UTC_TIMESTAMP(), ?)",
                    [$tenant, 'RCV-' . bin2hex(random_bytes(6)), $serials[$i] ?? null, $label ?? 'Other', $tk, $line['manufacturer'], $line['model'], $sup, $on, $po['po_number'], $line['unit_cost'], $po['supplier_id'], $line['id'], $actor]);
                $id = (int)Db::insertId();
                Assets::ensureTag($tenant, $id);
                Db::run('UPDATE assets SET hostname = asset_tag WHERE id = ? AND tenant_id = ?', [$id, $tenant]);   // the tag is the name until a scan or a person renames the device
                $ids[] = $id;
            }
            Db::run('UPDATE purchase_order_lines SET received_qty = received_qty + ? WHERE id = ?', [$qty, $line['id']]);
            Db::run('INSERT INTO po_receipts (tenant_id, po_id, line_id, qty, received_on, received_by, note) VALUES (?,?,?,?,?,?,?)', [$tenant, $po['id'], $line['id'], $qty, $on, $actor, $note]);
            $open = (int)Db::val('SELECT COUNT(*) FROM purchase_order_lines WHERE po_id = ? AND received_qty < quantity', [$po['id']]);
            Db::run('UPDATE purchase_orders SET status = ? WHERE id = ?', [$open ? 'partial' : 'received', $po['id']]);
            if (!$open) Db::run("UPDATE asset_requests SET status = 'fulfilled' WHERE po_id = ? AND tenant_id = ? AND status = 'ordered'", [$po['id'], $tenant]);
            $pdo->commit();
        } catch (\Throwable $e) { $pdo->rollBack(); throw $e; }
        return $ids;
    }
}
