<?php
declare(strict_types=1);

namespace Saip;

/** IP address management (Release C2): subnet maths, addresses in use from scans and network discovery, conflicts and free addresses. */
final class Ipam
{
    /** @return array{0:int,1:int,2:int}|null [network, broadcast, prefix length] of an IPv4 network of /16 to /30 written with its network address, else null */
    public static function parse(string $cidr): ?array
    {
        if (!preg_match('~^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})/(\d{1,2})$~', trim($cidr), $m)) return null;
        $o = array_map('intval', array_slice($m, 1, 4)); $bits = (int)$m[5];
        foreach ($o as $x) if ($x > 255) return null;
        if ($bits < 16 || $bits > 30) return null;
        $base = ($o[0] << 24) | ($o[1] << 16) | ($o[2] << 8) | $o[3]; $mask = (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;
        return ($base & $mask) === $base ? [$base, $base | (~$mask & 0xFFFFFFFF), $bits] : null;
    }

    public static function toInt(?string $ip): ?int
    {
        if ($ip === null || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return null;
        return ip2long($ip) & 0xFFFFFFFF;
    }

    public static function toIp(int $n): string { return long2ip($n); }

    /** Addresses reported as in use: ip (int) => list of {source, asset_id, hostname, mac, seen}. Adapters come from the latest scan of each asset, hosts from network discovery. */
    public static function observed(int $t): array
    {
        $out = [];
        foreach (Db::all("SELECT i.asset_id, a.hostname, i.detail FROM asset_inventory_items i JOIN assets a ON a.id = i.asset_id WHERE a.tenant_id = ? AND i.kind = 'network' AND a.state <> 'ignored'", [$t]) as $r) {
            $d = json_decode((string)$r['detail'], true); if (!is_array($d) || empty($d[1])) continue;
            if (preg_match_all('/\b(\d{1,3}(?:\.\d{1,3}){3})\b/', (string)$d[1], $m)) foreach ($m[1] as $ip) if (($n = self::toInt($ip)) !== null) $out[$n][] = ['source' => 'scan', 'asset_id' => (int)$r['asset_id'], 'hostname' => $r['hostname'], 'mac' => $d[0] ?? null, 'seen' => null];
        }
        foreach (Db::all('SELECT h.ip, h.mac, h.hostname, h.asset_id, h.last_seen, a.hostname AS asset_host FROM network_hosts h LEFT JOIN assets a ON a.id = h.asset_id WHERE h.tenant_id = ?', [$t]) as $r) {
            if (($n = self::toInt($r['ip'])) !== null) $out[$n][] = ['source' => 'discovery', 'asset_id' => $r['asset_id'] === null ? null : (int)$r['asset_id'], 'hostname' => $r['asset_host'] ?? $r['hostname'], 'mac' => $r['mac'], 'seen' => $r['last_seen']];
        }
        return $out;
    }

    /** An address is in conflict when it is claimed by two or more different devices (different assets, or different adapters' MACs when no asset is known). */
    public static function conflicting(array $entries): bool
    {
        $keys = [];
        foreach ($entries as $e) $keys[$e['asset_id'] !== null ? 'a' . $e['asset_id'] : 'm' . strtolower((string)($e['mac'] ?? $e['hostname'] ?? ''))] = true;
        return count($keys) > 1;
    }

    /** @return list<array<string,mixed>> */
    public static function subnets(int $t): array
    {
        $rows = Db::all('SELECT s.*, st.name AS site_name FROM subnets s LEFT JOIN sites st ON st.id = s.site_id WHERE s.tenant_id = ? ORDER BY INET_ATON(SUBSTRING_INDEX(s.cidr, \'/\', 1))', [$t]);
        if (!$rows) return [];
        $obs = self::observed($t); $res = []; foreach (Db::all('SELECT ip FROM ip_reservations WHERE tenant_id = ?', [$t]) as $r) $res[self::toInt($r['ip'])] = true;
        foreach ($rows as &$s) {
            [$a, $b, $bits] = self::parse($s['cidr']); $usable = max(0, $b - $a - 1); $used = 0; $conf = 0; $resv = 0;
            foreach ($obs as $n => $e) if ($n > $a && $n < $b) { $used++; if (self::conflicting($e)) $conf++; }
            foreach ($res as $n => $_) if ($n > $a && $n < $b && !isset($obs[$n])) $resv++;
            $s['id'] = (int)$s['id']; $s['usable'] = $usable; $s['used'] = $used; $s['reserved'] = $resv; $s['conflicts'] = $conf;
            $s['percent'] = $usable ? (int)round(($used + $resv) * 100 / $usable) : 0;
        }
        unset($s);
        return $rows;
    }

    /** Observed addresses that fall in no subnet, with the /24 each belongs to. @return list<array<string,mixed>> */
    public static function orphans(int $t, int $cap = 500): array
    {
        $ranges = []; foreach (Db::all('SELECT cidr FROM subnets WHERE tenant_id = ?', [$t]) as $r) if ($p = self::parse($r['cidr'])) $ranges[] = $p;
        $out = [];
        foreach (self::observed($t) as $n => $e) {
            foreach ($ranges as [$a, $b]) if ($n >= $a && $n <= $b) continue 2;
            if (str_starts_with(self::toIp($n), '169.254.') || $n === 0) continue;   // link-local self-assigned addresses say nothing about a network
            $out[] = ['ip' => self::toIp($n), 'suggest' => self::toIp($n & 0xFFFFFF00) . '/24', 'hostname' => $e[0]['hostname'], 'asset_id' => $e[0]['asset_id'], 'source' => $e[0]['source']];
            if (count($out) >= $cap) break;
        }
        usort($out, static fn ($x, $y) => self::toInt($x['ip']) <=> self::toInt($y['ip']));
        return $out;
    }

    /** Addresses of one subnet that are in use or reserved, and the free ranges. Network, broadcast and gateway are never offered as free. @return array{addresses:list<array>,free:list<array>,free_count:int} */
    public static function detail(int $t, array $s, int $freeCap = 200): array
    {
        [$a, $b] = self::parse($s['cidr']); $obs = self::observed($t); $rows = [];
        $res = []; foreach (Db::all('SELECT id, ip, label, asset_id FROM ip_reservations WHERE tenant_id = ? AND subnet_id = ?', [$t, $s['id']]) as $r) $res[self::toInt($r['ip'])] = $r;
        $gw = self::toInt($s['gateway'] ?? null); $ds = self::toInt($s['dhcp_start'] ?? null); $de = self::toInt($s['dhcp_end'] ?? null);
        $taken = [];
        foreach ($obs as $n => $e) if ($n >= $a && $n <= $b) { $taken[$n] = true; $rows[$n] = ['ip' => self::toIp($n), 'state' => self::conflicting($e) ? 'conflict' : 'in_use', 'entries' => $e, 'reservation' => $res[$n] ?? null]; }
        foreach ($res as $n => $r) { $taken[$n] = true; if (!isset($rows[$n])) $rows[$n] = ['ip' => self::toIp($n), 'state' => 'reserved', 'entries' => [], 'reservation' => $r]; }
        foreach ($rows as $n => &$r) $r['dhcp'] = $ds !== null && $de !== null && $n >= $ds && $n <= $de;
        unset($r); ksort($rows);
        $free = []; $count = 0; $start = null; $pool = false;   // a free range ends at a used address, the gateway, or where the DHCP pool starts or ends
        $close = function (int $from, int $to) use (&$free, &$count, $freeCap, &$pool): void { $count += $to - $from + 1; if (count($free) < $freeCap) $free[] = ['from' => self::toIp($from), 'to' => self::toIp($to), 'count' => $to - $from + 1, 'dhcp' => $pool]; };
        for ($n = $a + 1; $n < $b; $n++) {   // never the network or broadcast address
            $busy = isset($taken[$n]) || $n === $gw; $in = $ds !== null && $de !== null && $n >= $ds && $n <= $de;
            if ($start !== null && ($busy || $in !== $pool)) { $close($start, $n - 1); $start = null; }
            if (!$busy && $start === null) { $start = $n; $pool = $in; }
        }
        if ($start !== null) $close($start, $b - 1);
        return ['addresses' => array_values($rows), 'free' => $free, 'free_count' => $count];
    }
}
