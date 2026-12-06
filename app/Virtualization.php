<?php
declare(strict_types=1);

namespace Saip;

/** Hyper-V virtual machines reported by a host's roles scan (role kind "vm", detail "State|vCPU|MemoryMB|mac,mac") are linked to the asset that owns one of their MAC addresses. */
final class Virtualization
{
    public const NOTE = 'Hyper-V';

    /** @return array{state:string,vcpu:?int,memory_mb:?int,macs:list<string>} */
    public static function parse(?string $detail): array
    {
        $p = explode('|', (string)$detail) + [null, null, null, null];
        $macs = []; foreach (explode(',', (string)$p[3]) as $m) { $h = strtolower(preg_replace('/[^0-9a-fA-F]/', '', $m) ?? ''); if (strlen($h) === 12 && $h !== '000000000000') $macs[$h] = true; }
        return ['state' => mb_substr((string)$p[0], 0, 20), 'vcpu' => is_numeric($p[1]) ? (int)$p[1] : null, 'memory_mb' => is_numeric($p[2]) ? (int)$p[2] : null, 'macs' => array_keys($macs)];
    }

    /** Makes the host a parent of each VM that matches exactly one other asset, and drops its earlier links to VMs that are no longer reported. @return array{linked:int,unmatched:int,removed:int} */
    public static function link(int $tenant, int $hostId): array
    {
        $out = ['linked' => 0, 'unmatched' => 0, 'removed' => 0]; $keep = [];
        foreach (Db::all("SELECT name, detail FROM asset_roles WHERE asset_id = ? AND kind = 'vm'", [$hostId]) as $vm) {
            $macs = self::parse($vm['detail'])['macs']; $found = [];
            if ($macs) {
                $in = implode(',', array_map(static fn ($m) => "'" . $m . "'", $macs));      // hex only, built from parse()
                foreach (Db::all("SELECT id FROM assets WHERE tenant_id = ? AND id <> ? AND state <> 'ignored' AND REPLACE(REPLACE(LOWER(mac_address),':',''),'-','') IN ($in)", [$tenant, $hostId]) as $r) $found[(int)$r['id']] = true;
                foreach (Db::all("SELECT a.id FROM asset_inventory_items i JOIN assets a ON a.id = i.asset_id WHERE a.tenant_id = ? AND a.id <> ? AND a.state <> 'ignored' AND i.kind = 'network' AND REPLACE(REPLACE(LOWER(JSON_UNQUOTE(JSON_EXTRACT(i.detail, '\$[0]'))),':',''),'-','') IN ($in)", [$tenant, $hostId]) as $r) $found[(int)$r['id']] = true;
            }
            if (count($found) !== 1) { $out['unmatched']++; continue; }
            $vmId = (int)array_key_first($found); $keep[] = $vmId;
            if (Db::run("INSERT IGNORE INTO asset_relationships (tenant_id, from_asset_id, to_asset_id, rel_type, source, notes, created_by) VALUES (?,?,?, 'parent_of', 'observed', ?, 'scan')", [$tenant, $hostId, $vmId, self::NOTE])) $out['linked']++;
        }
        $not = $keep ? ' AND to_asset_id NOT IN (' . implode(',', $keep) . ')' : '';
        $out["removed"] = (int)Db::run("DELETE FROM asset_relationships WHERE tenant_id = ? AND from_asset_id = ? AND rel_type = 'parent_of' AND source = 'observed' AND notes = ?$not", [$tenant, $hostId, self::NOTE]);
        return $out;
    }
}
