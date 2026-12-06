<?php
declare(strict_types=1);

namespace Saip;

/** Turns what a vCenter reported into assets and "host parent_of virtual machine" links. Never deletes an asset: machines that disappear are only marked not seen and their links dropped. */
final class VcenterImport
{
    public const NOTE = 'VMware';

    /** @return array{ok:bool,hosts:int,vms:int,created:int,linked:int,removed:int,error?:string} */
    public static function run(int $tenant, array $target): array
    {
        $tid = (int)$target['id'];
        try { $data = Vcenter::fetch($target); }
        catch (\Throwable $e) {
            $msg = mb_substr(str_replace((string)$target['username'], '***', $e->getMessage()), 0, 290);
            Db::run("UPDATE vcenter_targets SET last_run_at = UTC_TIMESTAMP(), last_status = 'failed', last_error = ? WHERE id = ?", [$msg, $tid]);
            return ['ok' => false, 'hosts' => 0, 'vms' => 0, 'created' => 0, 'linked' => 0, 'removed' => 0, 'error' => $msg];
        }
        $out = ['ok' => true, 'hosts' => count($data['hosts']), 'vms' => count($data['vms']), 'created' => 0, 'linked' => 0, 'removed' => 0];
        $now = gmdate('Y-m-d H:i:s'); $owners = Dependencies::ipOwners($tenant); $assetOf = []; $touched = [];
        foreach (['host' => $data['hosts'], 'vm' => $data['vms']] as $kind => $list) {
            foreach ($list as $o) {
                $moid = mb_substr((string)$o['moid'], 0, 40); $name = mb_substr(trim((string)$o['name']), 0, 150); if ($moid === '' || $name === '') continue;
                $macs = array_values(array_unique(array_filter(array_map(static fn ($m) => strtolower(preg_replace('/[^0-9a-fA-F]/', '', (string)$m) ?? ''), (array)($o['macs'] ?? [])), static fn ($h) => strlen($h) === 12 && $h !== '000000000000')));
                $ip = isset($o['ip']) && filter_var($o['ip'], FILTER_VALIDATE_IP) ? (string)$o['ip'] : null;
                $assetId = (int)Db::val('SELECT asset_id FROM vcenter_objects WHERE target_id = ? AND kind = ? AND moid = ? AND asset_id IS NOT NULL', [$tid, $kind, $moid]);
                if ($assetId && !Db::val('SELECT 1 FROM assets WHERE id = ? AND tenant_id = ?', [$assetId, $tenant])) $assetId = 0;
                if (!$assetId && $macs) $assetId = self::byMac($tenant, $macs);
                if (!$assetId && $ip !== null && isset($owners[$ip])) $assetId = (int)$owners[$ip];
                $host = Validator::computerName(explode('.', $name)[0]);
                if (!$assetId && $host !== null) { $c = Db::all("SELECT id FROM assets WHERE tenant_id = ? AND state <> 'ignored' AND hostname = ? LIMIT 2", [$tenant, $host]); if (count($c) === 1) $assetId = (int)$c[0]['id']; }
                $type = $kind === 'host' ? 'server' : 'virtual_machine';
                if (!$assetId) {
                    $h = $host ?? Validator::computerName('VM-' . preg_replace('/[^A-Za-z0-9]/', '', $moid)) ?? 'VM-UNKNOWN';
                    Db::run("INSERT INTO assets (tenant_id, hostname, state, source, manufacturer, os_name, type_key, asset_type, type_source, type_rule) VALUES (?,?, 'discovered', 'network', ?, ?, ?, ?, 'guess', 'VMware vCenter')",
                        [$tenant, $h, $kind === 'vm' ? 'VMware' : null, !empty($o['os']) ? mb_substr((string)$o['os'], 0, 100) : null, $type, AssetTypes::label($type)]);
                    $assetId = (int)Db::insertId(); $out['created']++;
                    if ($macs) Db::run("INSERT INTO asset_inventory_items (asset_id, kind, name, detail) VALUES (?, 'network', 'vcenter', ?)", [$assetId, json_encode([implode(':', str_split($macs[0], 2)), $ip, ''])]);
                } else {
                    Db::run("UPDATE assets SET manufacturer = COALESCE(NULLIF(manufacturer,''), ?), os_name = COALESCE(NULLIF(os_name,''), ?) WHERE id = ? AND tenant_id = ?", [$kind === 'vm' ? 'VMware' : null, isset($o['os']) && $o['os'] ? mb_substr((string)$o['os'], 0, 100) : null, $assetId, $tenant]);
                }
                $touched[$assetId] = true; $assetOf[$kind][$moid] = $assetId;
                Db::run('INSERT INTO vcenter_objects (tenant_id, target_id, kind, moid, name, power_state, cpu_count, memory_mb, guest_os, ip, macs, host_moid, asset_id, first_seen, last_seen) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                         ON DUPLICATE KEY UPDATE name = VALUES(name), power_state = VALUES(power_state), cpu_count = VALUES(cpu_count), memory_mb = VALUES(memory_mb), guest_os = VALUES(guest_os), ip = VALUES(ip), macs = VALUES(macs), host_moid = VALUES(host_moid), asset_id = VALUES(asset_id), last_seen = VALUES(last_seen)',
                    [$tenant, $tid, $kind, $moid, $name, isset($o['power_state']) ? mb_substr((string)$o['power_state'], 0, 20) : null, $o['cpu'] ?? null, $o['memory_mb'] ?? null, isset($o['os']) ? mb_substr((string)$o['os'], 0, 100) : null, $ip, $macs ? implode(',', $macs) : null, $o['host_moid'] ?? null, $assetId, $now, $now]);
            }
        }
        // host -> VM links; links this target made earlier that are no longer true are dropped
        $keep = []; $hostAssets = array_values(array_unique(array_map('intval', $assetOf['host'] ?? [])));
        foreach ($data['vms'] as $v) {
            $h = $assetOf['host'][$v['host_moid'] ?? ''] ?? null; $m = $assetOf['vm'][$v['moid']] ?? null;
            if (!$h || !$m || $h === $m) continue;
            $keep[$h . ':' . $m] = true;
            if (Db::run("INSERT IGNORE INTO asset_relationships (tenant_id, from_asset_id, to_asset_id, rel_type, source, notes, created_by) VALUES (?,?,?, 'parent_of', 'observed', ?, 'scan')", [$tenant, $h, $m, self::NOTE])) $out['linked']++;
        }
        if ($hostAssets) {
            $in = implode(',', $hostAssets);
            foreach (Db::all("SELECT id, from_asset_id, to_asset_id FROM asset_relationships WHERE tenant_id = ? AND rel_type = 'parent_of' AND source = 'observed' AND notes = ? AND from_asset_id IN ($in)", [$tenant, self::NOTE]) as $r) {
                if (isset($keep[$r['from_asset_id'] . ':' . $r['to_asset_id']])) continue;
                $out['removed'] += (int)Db::run('DELETE FROM asset_relationships WHERE id = ?', [$r['id']]);
            }
        }
        try { TypeRules::apply($tenant, array_keys($touched)); } catch (\Throwable $e) { error_log('type rules: ' . $e->getMessage()); }
        Db::run("UPDATE vcenter_targets SET last_run_at = ?, last_status = 'ok', last_error = NULL, last_hosts = ?, last_vms = ? WHERE id = ?", [$now, $out['hosts'], $out['vms'], $tid]);
        return $out;
    }

    /** The one asset owning any of these MACs, or 0 when none or several do. */
    private static function byMac(int $tenant, array $macs): int
    {
        $in = implode(',', array_map(static fn ($m) => "'" . $m . "'", $macs));      // hex only
        $found = [];
        foreach (Db::all("SELECT id FROM assets WHERE tenant_id = ? AND state <> 'ignored' AND REPLACE(REPLACE(LOWER(mac_address),':',''),'-','') IN ($in)", [$tenant]) as $r) $found[(int)$r['id']] = true;
        foreach (Db::all("SELECT a.id FROM asset_inventory_items i JOIN assets a ON a.id = i.asset_id WHERE a.tenant_id = ? AND a.state <> 'ignored' AND i.kind = 'network' AND REPLACE(REPLACE(LOWER(JSON_UNQUOTE(JSON_EXTRACT(i.detail, '\$[0]'))),':',''),'-','') IN ($in)", [$tenant]) as $r) $found[(int)$r['id']] = true;
        return count($found) === 1 ? (int)array_key_first($found) : 0;
    }
}
