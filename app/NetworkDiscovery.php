<?php
declare(strict_types=1);

namespace Saip;

/** Network discovery rules: which address ranges may be scanned, and what to do with what the discovery agent finds. */
final class NetworkDiscovery
{
    /** @return array{0:int,1:int}|null [first address, last address] of an approved private IPv4 range, or null when the range is not acceptable */
    public static function parseCidr(string $cidr): ?array
    {
        if (!preg_match('~^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})/(\d{1,2})$~', trim($cidr), $m)) return null;
        $o = array_map('intval', array_slice($m, 1, 4)); $bits = (int)$m[5];
        foreach ($o as $x) if ($x > 255) return null;
        if ($bits < 20 || $bits > 30) return null;                                  // at most 4096 addresses, at least 4
        $base = ($o[0] << 24) | ($o[1] << 16) | ($o[2] << 8) | $o[3];
        $mask = (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;
        if (($base & $mask) !== $base) return null;                                 // must be the network address, for example 10.1.2.0/24
        $last = $base | (~$mask & 0xFFFFFFFF);
        foreach ([[0x0A000000, 0x0AFFFFFF], [0xAC100000, 0xAC1FFFFF], [0xC0A80000, 0xC0A8FFFF], [0x64400000, 0x647FFFFF]] as [$a, $b]) {
            if ($base >= $a && $last <= $b) return [$base, $last];
        }
        return null;                                                                // public, loopback and link-local ranges are never scanned
    }

    public static function inScope(string $ip, string $cidr): bool
    {
        $r = self::parseCidr($cidr);
        $l = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? ip2long($ip) : false;
        return $r !== null && $l !== false && $l >= $r[0] && $l <= $r[1];
    }

    private static function mac(mixed $v): ?string
    {
        if (!is_string($v)) return null;
        $h = strtolower(preg_replace('/[^0-9a-fA-F]/', '', $v) ?? '');
        return strlen($h) === 12 && $h !== '000000000000' && $h !== 'ffffffffffff' ? implode(':', str_split($h, 2)) : null;
    }

    /**
     * Stores one batch from the agent. Hosts outside the approved range are rejected. A host is matched to a known device only by an address
     * owned by exactly one device, then by a unique MAC; otherwise it becomes a Discovered asset. Nothing is merged.
     * @return array{received:int,matched:int,created:int,outside_scope:int}
     */
    public static function ingest(int $tenant, array $scope, array $hosts): array
    {
        $now = gmdate('Y-m-d H:i:s'); $out = ['received' => 0, 'matched' => 0, 'created' => 0, 'outside_scope' => 0];
        $owners = Dependencies::ipOwners($tenant);
        $touched = [];
        foreach (array_slice($hosts, 0, 500) as $h) {
            if (!is_array($h)) continue;
            $out['received']++;
            $ip = is_string($h['ip'] ?? null) ? trim($h['ip']) : '';
            if (!self::inScope($ip, (string)$scope['cidr'])) { $out['outside_scope']++; continue; }
            $mac = self::mac($h['mac'] ?? null);
            $name = Validator::computerName(is_string($h['hostname'] ?? null) ? explode('.', $h['hostname'])[0] : null);
            $ports = [];
            foreach (array_slice(is_array($h['ports'] ?? null) ? $h['ports'] : [], 0, 40) as $p) {
                if (is_array($p) && is_numeric($p['port'] ?? null) && $p['port'] >= 1 && $p['port'] <= 65535) $ports[] = ['port' => (int)$p['port'], 'protocol' => 'TCP'];
            }
            $tls = [];
            foreach (array_slice(is_array($h['tls'] ?? null) ? $h['tls'] : [], 0, 6) as $c) {
                if (!is_array($c) || !is_numeric($c['port'] ?? null)) continue;
                $na = (string)($c['not_after'] ?? '');
                $tls[] = ['port' => (int)$c['port'], 'subject' => mb_substr((string)($c['subject'] ?? ''), 0, 300), 'issuer' => mb_substr((string)($c['issuer'] ?? ''), 0, 300), 'not_after' => preg_match('/^\d{4}-\d{2}-\d{2}/', $na) ? substr($na, 0, 10) : null];
            }
            $row = Db::one('SELECT id, asset_id FROM network_hosts WHERE tenant_id = ? AND ip = ?', [$tenant, $ip]);
            $assetId = $row['asset_id'] ?? null;
            if (!$assetId && isset($owners[$ip])) $assetId = $owners[$ip];
            if (!$assetId && $mac !== null) {
                $c = Db::all("SELECT id FROM assets WHERE tenant_id = ? AND state <> 'ignored' AND mac_address = ? LIMIT 2", [$tenant, $mac]);
                if (count($c) === 1) $assetId = (int)$c[0]['id'];
            }
            if ($assetId) {
                $out['matched']++;
            } else {
                $host = $name ?? 'IP-' . str_replace('.', '-', $ip);
                Db::run("INSERT INTO assets (tenant_id, hostname, mac_address, state, source) VALUES (?,?,?, 'discovered', 'network')", [$tenant, $host, $mac]);
                $assetId = (int)Db::insertId(); $out['created']++;
                Db::run("INSERT INTO asset_inventory_items (asset_id, kind, name, detail) VALUES (?, 'network', 'discovered', ?)", [$assetId, json_encode([$mac, $ip, ''])]);
            }
            $touched[(int)$assetId] = true;
            Db::run('INSERT INTO network_hosts (tenant_id, scope_id, ip, mac, hostname, asset_id, open_ports, tls, first_seen, last_seen) VALUES (?,?,?,?,?,?,?,?,?,?)
                     ON DUPLICATE KEY UPDATE scope_id = VALUES(scope_id), mac = COALESCE(VALUES(mac), mac), hostname = COALESCE(VALUES(hostname), hostname), asset_id = COALESCE(asset_id, VALUES(asset_id)), open_ports = VALUES(open_ports), tls = VALUES(tls), last_seen = VALUES(last_seen)',
                [$tenant, $scope['id'], $ip, $mac, $name, $assetId, json_encode($ports), json_encode($tls), $now, $now]);
        }
        try { TypeRules::apply($tenant, array_keys($touched)); } catch (\Throwable $e) { error_log('type rules: ' . $e->getMessage()); }
        Db::run('UPDATE network_scan_scopes SET last_run_at = UTC_TIMESTAMP(), last_hosts = (SELECT COUNT(*) FROM network_hosts WHERE tenant_id = ? AND scope_id = ?) WHERE id = ?', [$tenant, $scope['id'], $scope['id']]);
        return $out;
    }
}
