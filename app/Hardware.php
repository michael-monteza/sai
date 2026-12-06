<?php
declare(strict_types=1);

namespace Saip;

/** Hardware lifecycle, second half (Phase 5): stock levels, physical audits and disposal evidence. */
final class Hardware
{
    public const METHODS = ['recycle' => 'Recycled', 'sell' => 'Sold', 'donate' => 'Donated', 'destroy' => 'Destroyed', 'return_to_vendor' => 'Returned to vendor'];
    public const RESULTS = ['pending' => 'Not checked', 'found' => 'Found', 'missing' => 'Missing', 'moved' => 'Found elsewhere'];

    /**
     * In-stock managed assets per type against the minimum set for the company. Types with neither stock nor a minimum are left out.
     * @return list<array{type_key:?string,label:string,in_stock:int,min_qty:?int,short:int}>
     */
    public static function stock(int $tenant): array
    {
        $have = []; foreach (Db::all("SELECT type_key, COUNT(*) c FROM assets WHERE tenant_id = ? AND state = 'managed' AND lifecycle_status = 'in_stock' GROUP BY type_key", [$tenant]) as $r) $have[(string)$r['type_key']] = (int)$r['c'];
        $min = []; foreach (Db::all('SELECT type_key, min_qty FROM stock_levels WHERE tenant_id = ?', [$tenant]) as $r) $min[$r['type_key']] = (int)$r['min_qty'];
        $out = [];
        foreach (array_unique(array_merge(array_keys($have), array_keys($min))) as $k) {
            $k = (string)$k; $n = $have[$k] ?? 0; $m = $min[$k] ?? null;
            $out[] = ['type_key' => $k === '' ? null : $k, 'label' => $k === '' ? 'Unclassified' : AssetTypes::label($k), 'in_stock' => $n, 'min_qty' => $m, 'short' => $m !== null && $n < $m ? $m - $n : 0];
        }
        usort($out, static fn ($a, $b) => [$b['short'] > 0, $a['label']] <=> [$a['short'] > 0, $b['label']]);
        return $out;
    }

    public static function stockShort(int $tenant): int
    {
        return count(array_filter(self::stock($tenant), static fn ($r) => $r['short'] > 0));
    }

    /** Disposed assets with no disposal record: the evidence an auditor asks for first. */
    public static function undocumentedDisposals(int $tenant): int
    {
        return (int)Db::val("SELECT COUNT(*) FROM assets a WHERE a.tenant_id = ? AND a.lifecycle_status = 'disposed' AND NOT EXISTS (SELECT 1 FROM asset_disposals d WHERE d.asset_id = a.id)", [$tenant]);
    }

    /** Starts an audit: a snapshot of the managed assets in scope that are not yet disposed or retired. @return array{id:int,items:int} */
    public static function startAudit(int $tenant, string $name, ?string $location, ?string $department, string $actor): array
    {
        $where = "tenant_id = ? AND state = 'managed' AND lifecycle_status NOT IN ('disposed','retired')"; $args = [$tenant];
        if ($location !== null) { $where .= ' AND location = ?'; $args[] = $location; }
        if ($department !== null) { $where .= ' AND department = ?'; $args[] = $department; }
        $rows = Db::all("SELECT id, asset_tag, hostname, serial_number, location FROM assets WHERE $where ORDER BY hostname LIMIT 5001", $args);
        if (count($rows) > 5000) throw new ApiException(422, 'validation_failed', 'More than 5000 assets in scope: narrow it by location or department.');
        if (!$rows) throw new ApiException(422, 'validation_failed', 'No managed assets match this scope.');
        $pdo = Db::pdo(); $pdo->beginTransaction();
        try {
            Db::run('INSERT INTO asset_audits (tenant_id, name, scope_location, scope_department, created_by) VALUES (?,?,?,?,?)', [$tenant, $name, $location, $department, $actor]);
            $id = (int)Db::insertId();
            $ins = $pdo->prepare('INSERT INTO asset_audit_items (audit_id, tenant_id, asset_id, asset_tag, hostname, serial_number, expected_location) VALUES (?,?,?,?,?,?,?)');
            foreach ($rows as $r) $ins->execute([$id, $tenant, $r['id'], $r['asset_tag'], $r['hostname'], $r['serial_number'], $r['location']]);
            $pdo->commit();
        } catch (\Throwable $e) { $pdo->rollBack(); throw $e; }
        return ['id' => $id, 'items' => count($rows)];
    }

    /** @return array{pending:int,found:int,missing:int,moved:int,total:int} */
    public static function auditCounts(int $audit): array
    {
        $c = ['pending' => 0, 'found' => 0, 'missing' => 0, 'moved' => 0];
        foreach (Db::all('SELECT result, COUNT(*) n FROM asset_audit_items WHERE audit_id = ? GROUP BY result', [$audit]) as $r) $c[$r['result']] = (int)$r['n'];
        return $c + ['total' => array_sum($c)];
    }
}
