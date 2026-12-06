<?php
declare(strict_types=1);

namespace Saip;

/**
 * The asset register: one row per device. An agent (collector) is attached to an asset; AI activity is only observed on assets that have one.
 * New agents always arrive as Discovered; an administrator adopts them (Phase 2). Nothing here ever merges two assets on its own.
 */
final class Assets
{
    /** Makes sure the collector has an asset: reuses an unattached agent asset with the same host name, otherwise creates a Discovered one. Idempotent. */
    public static function ensureForCollector(int $collectorId): void
    {
        $c = Db::one('SELECT id, tenant_id, computer_name, mac_address, serial_number, machine_guid FROM collectors WHERE id = ?', [$collectorId]);
        if (!$c) return;
        if (Db::val('SELECT 1 FROM assets WHERE collector_id = ?', [$collectorId])) {
            self::fillIdentity($c);
            return;
        }
        $free = Db::val("SELECT id FROM assets WHERE tenant_id = ? AND hostname = ? AND collector_id IS NULL AND source = 'agent' AND state <> 'ignored' ORDER BY id LIMIT 1",
            [$c['tenant_id'], $c['computer_name']]);
        if ($free) {
            Db::run('UPDATE assets SET collector_id = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?', [$collectorId, $free]);
        } else {
            Db::run("INSERT INTO assets (tenant_id, hostname, mac_address, serial_number, machine_guid, state, source, collector_id) VALUES (?,?,?,?,?, 'discovered', 'agent', ?)",
                [$c['tenant_id'], $c['computer_name'], $c['mac_address'], $c['serial_number'], $c['machine_guid'], $collectorId]);
        }
        self::fillIdentity($c);
    }

    /** Creates the missing assets for every collector of a company (covers agents registered before the register existed). */
    /** Gives a Managed asset its asset tag (PREFIX-000123) when it has none. The counter lives on the company row, so numbers are never reused. */
    public static function ensureTag(int $tenant, int $id): void
    {
        if (Db::val('SELECT asset_tag FROM assets WHERE id = ? AND tenant_id = ?', [$id, $tenant]) !== null) return;
        for ($try = 0; $try < 5; $try++) {
            Db::run('UPDATE tenants SET asset_tag_next = LAST_INSERT_ID(asset_tag_next) + 1 WHERE id = ?', [$tenant]);
            $n = (int)Db::val('SELECT LAST_INSERT_ID()');
            $prefix = (string)Db::val('SELECT asset_tag_prefix FROM tenants WHERE id = ?', [$tenant]);
            try {
                Db::run('UPDATE assets SET asset_tag = ? WHERE id = ? AND tenant_id = ? AND asset_tag IS NULL', [sprintf('%s-%06d', $prefix, $n), $id, $tenant]);
                return;
            } catch (\PDOException $e) {
                if ($e->getCode() !== '23000') throw $e;   // a hand-typed tag already uses this number: take the next one
            }
        }
    }

    /** Tags every Managed asset that has none yet (adopted, imported or linked since the last look). */
    public static function tagManaged(int $tenant): void
    {
        foreach (Db::all("SELECT id FROM assets WHERE tenant_id = ? AND state = 'managed' AND asset_tag IS NULL ORDER BY id", [$tenant]) as $r) self::ensureTag($tenant, (int)$r['id']);
    }

    public static function syncTenant(int $tenant): void
    {
        self::tagManaged($tenant);
        foreach (Db::all('SELECT c.id FROM collectors c WHERE c.tenant_id = ? AND NOT EXISTS (SELECT 1 FROM assets a WHERE a.collector_id = c.id)', [$tenant]) as $r) {
            self::ensureForCollector((int)$r['id']);
        }
    }

    /**
     * Proposed links for Discovered agent assets: another asset with no agent that looks like the same device.
     * Order of trust: serial number, machine GUID, MAC address, host name (weakest). A proposal is only a suggestion; nothing is merged here.
     * @return array<int, array{id:int, hostname:string, by:string, count:int, department:?string, serial_number:?string, source:string}> keyed by the agent asset id
     */
    public static function proposals(int $tenant): array
    {
        $agents = Db::all("SELECT id, hostname, serial_number, machine_guid, mac_address FROM assets WHERE tenant_id = ? AND collector_id IS NOT NULL AND state = 'discovered'", [$tenant]);
        if (!$agents) return [];
        $pool = Db::all("SELECT id, hostname, serial_number, machine_guid, mac_address, department, source FROM assets WHERE tenant_id = ? AND collector_id IS NULL AND state <> 'ignored'", [$tenant]);
        if (!$pool) return [];
        $norm = static fn (?string $v): string => $v === null ? '' : strtoupper(trim($v));
        $out = [];
        foreach ($agents as $a) {
            foreach (['serial_number' => 'serial', 'machine_guid' => 'guid', 'mac_address' => 'mac', 'hostname' => 'hostname'] as $col => $by) {
                $mine = $norm($a[$col]);
                if ($mine === '') continue;
                $hits = array_values(array_filter($pool, static fn ($p) => $norm($p[$col]) === $mine));
                if ($hits) {
                    $p = $hits[0];
                    $out[(int)$a['id']] = ['id' => (int)$p['id'], 'hostname' => $p['hostname'], 'by' => $by, 'count' => count($hits),
                        'department' => $p['department'], 'serial_number' => $p['serial_number'], 'source' => $p['source']];
                    break;
                }
            }
        }
        return $out;
    }

    /** Copies serial, GUID and MAC from the agent onto its asset, only where the asset has no value yet (an administrator's edits are never overwritten). */
    private static function fillIdentity(array $c): void
    {
        Db::run('UPDATE assets SET serial_number = COALESCE(serial_number, ?), machine_guid = COALESCE(machine_guid, ?), mac_address = COALESCE(mac_address, ?)
                 WHERE collector_id = ? AND (serial_number IS NULL OR machine_guid IS NULL OR mac_address IS NULL)',
            [$c['serial_number'], $c['machine_guid'], $c['mac_address'], $c['id']]);
    }

    /**
     * How much of the register is actually observed. Only a Managed asset whose agent is authorized counts as scanned; an agent that has not reported
     * for 7 days is counted as silent. Ignored assets are left out of every figure.
     */
    public static function coverage(int $tenant): array
    {
        $r = Db::one("SELECT COALESCE(SUM(a.state = 'managed'),0) managed,
                COALESCE(SUM(a.state = 'managed' AND c.status = 'authorized'),0) scanned,
                COALESCE(SUM(a.state = 'managed' AND c.status = 'authorized' AND (c.last_seen IS NULL OR c.last_seen < UTC_TIMESTAMP() - INTERVAL 7 DAY)),0) silent,
                COALESCE(SUM(a.state = 'managed' AND c.status = 'pending'),0) pending_agent,
                COALESCE(SUM(a.state = 'managed' AND a.collector_id IS NULL),0) no_agent,
                COALESCE(SUM(a.state = 'discovered'),0) discovered
             FROM assets a LEFT JOIN collectors c ON c.id = a.collector_id WHERE a.tenant_id = ? AND a.lifecycle_status NOT IN ('disposed','retired')", [$tenant]) ?: [];
        $m = (int)($r['managed'] ?? 0); $s = (int)($r['scanned'] ?? 0);
        return ['managed' => $m, 'scanned' => $s, 'silent' => (int)($r['silent'] ?? 0), 'pending_agent' => (int)($r['pending_agent'] ?? 0),
                'no_agent' => (int)($r['no_agent'] ?? 0), 'discovered' => (int)($r['discovered'] ?? 0), 'pct' => $m ? (int)round($s / $m * 100) : null];
    }
}
