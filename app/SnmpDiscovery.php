<?php
declare(strict_types=1);

namespace Saip;

use Saip\Security\Secrets;

/** SNMP discovery: poll an approved private range and turn the answers into devices. Nothing is merged and nothing is changed on the devices. */
final class SnmpDiscovery
{
    /** Addresses of a target's range, without the network and broadcast addresses. @return list<string> */
    public static function addresses(string $cidr): array
    {
        $r = NetworkDiscovery::parseCidr($cidr); if (!$r) return [];
        $ips = []; for ($n = $r[0] + 1; $n < $r[1]; $n++) $ips[] = long2ip($n);
        return $ips;
    }

    public static function community(array $target): string { return (string)Secrets::decrypt($target['community_enc']); }

    /** Poll one target. @return array<string,array<string,mixed>> */
    public static function poll(array $target, ?array $ips = null): array
    {
        $c = self::community($target); if ($c === '') throw new \RuntimeException('The community string cannot be read (config/app.key changed?).');
        return Snmp::sweep($ips ?? self::addresses($target['cidr']), $c, (int)$target['port']);
    }

    private static function clean(mixed $v, int $max): ?string
    {
        if (!is_string($v)) return null;
        $v = trim((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', mb_convert_encoding($v, 'UTF-8', 'UTF-8')));
        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    /** Store the answers of one poll. @return array{found:int,matched:int,created:int,outside_scope:int} */
    public static function ingest(int $tenant, array $target, array $answers): array
    {
        $out = ['found' => 0, 'matched' => 0, 'created' => 0, 'outside_scope' => 0]; $now = gmdate('Y-m-d H:i:s'); $touched = [];
        $owners = Dependencies::ipOwners($tenant);
        foreach (array_slice($answers, 0, 4096, true) as $ip => $a) {
            if (!NetworkDiscovery::inScope((string)$ip, (string)$target['cidr'])) { $out['outside_scope']++; continue; }
            $out['found']++;
            $name = self::clean($a['name'] ?? null, 100); $descr = self::clean($a['descr'] ?? null, 400); $serial = self::clean($a['serial'] ?? null, 80);
            $model = self::clean($a['model'] ?? null, 100); $mfg = self::clean($a['mfg'] ?? null, 100); $loc = self::clean($a['location'] ?? null, 100);
            $oid = self::clean($a['object_id'] ?? null, 120); $ent = $oid && preg_match('/^1\.3\.6\.1\.4\.1\.(\d+)/', $oid, $m) ? (int)$m[1] : null;
            $vendor = $mfg ?? ($ent !== null ? (Snmp::VENDORS[$ent] ?? null) : null);
            $days = isset($a['uptime']) && is_numeric($a['uptime']) ? intdiv((int)$a['uptime'], 8640000) : null;     // timeticks are 1/100 s
            $row = Db::one('SELECT asset_id FROM snmp_devices WHERE tenant_id = ? AND ip = ?', [$tenant, $ip]);
            $assetId = $row['asset_id'] ?? null;
            if (!$assetId && isset($owners[$ip])) $assetId = $owners[$ip];
            if (!$assetId) { $h = Db::val('SELECT asset_id FROM network_hosts WHERE tenant_id = ? AND ip = ? AND asset_id IS NOT NULL', [$tenant, $ip]); if ($h) $assetId = (int)$h; }
            if (!$assetId && $serial !== null) {
                $c = Db::all("SELECT id FROM assets WHERE tenant_id = ? AND state <> 'ignored' AND serial_number = ? LIMIT 2", [$tenant, $serial]);
                if (count($c) === 1) $assetId = (int)$c[0]['id'];
            }
            if ($assetId) {
                $out['matched']++;
                Db::run("UPDATE assets SET manufacturer = COALESCE(NULLIF(manufacturer,''), ?), model = COALESCE(NULLIF(model,''), ?), serial_number = COALESCE(NULLIF(serial_number,''), ?) WHERE id = ? AND tenant_id = ?", [$vendor, $model ?? $descr ? mb_substr($model ?? $descr, 0, 100) : null, $serial, $assetId, $tenant]);
            } else {
                $host = Validator::computerName($name !== null ? explode('.', $name)[0] : null) ?? 'IP-' . str_replace('.', '-', $ip);
                Db::run("INSERT INTO assets (tenant_id, hostname, state, source, manufacturer, model, serial_number) VALUES (?,?, 'discovered', 'network', ?, ?, ?)", [$tenant, $host, $vendor, $model ?? ($descr !== null ? mb_substr($descr, 0, 100) : null), $serial]);
                $assetId = (int)Db::insertId(); $out['created']++;
                Db::run("INSERT INTO asset_inventory_items (asset_id, kind, name, detail) VALUES (?, 'network', 'snmp', ?)", [$assetId, json_encode([null, $ip, ''])]);
            }
            $touched[(int)$assetId] = true;
            Db::run('INSERT INTO snmp_devices (tenant_id, target_id, ip, asset_id, sys_name, sys_descr, sys_object_id, vendor, sys_location, uptime_days, serial, model, if_count, first_seen, last_seen) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                     ON DUPLICATE KEY UPDATE target_id = VALUES(target_id), asset_id = COALESCE(asset_id, VALUES(asset_id)), sys_name = VALUES(sys_name), sys_descr = VALUES(sys_descr), sys_object_id = VALUES(sys_object_id), vendor = VALUES(vendor), sys_location = VALUES(sys_location), uptime_days = VALUES(uptime_days), serial = VALUES(serial), model = VALUES(model), if_count = VALUES(if_count), last_seen = VALUES(last_seen)',
                [$tenant, $target['id'], $ip, $assetId, $name, $descr, $oid, $vendor, $loc, $days, $serial, $model, isset($a['if_count']) && is_numeric($a['if_count']) ? min(65535, (int)$a['if_count']) : null, $now, $now]);
        }
        try { TypeRules::apply($tenant, array_keys($touched)); } catch (\Throwable $e) { error_log('type rules: ' . $e->getMessage()); }
        Db::run('UPDATE snmp_targets SET last_run_at = UTC_TIMESTAMP(), last_found = ? WHERE id = ?', [$out['found'], $target['id']]);
        return $out;
    }
}
