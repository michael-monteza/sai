<?php
declare(strict_types=1);

namespace Saip;

/** Data for the Asset Map (sites with a position) and the Network Map (subnets, devices and the links between them). Read-only; it draws what other pages already store. */
final class NetMap
{
    public const MAX_NODES = 300;

    /** Sites with what is in them and how many alerts are open for those assets. The first list has a position, the second does not. @return array{placed:list<array>,unplaced:list<array>,tile_url:string} */
    public static function sites(int $t): array
    {
        $rows = Db::all('SELECT s.id, s.name, s.address, s.latitude, s.longitude,
                (SELECT COUNT(*) FROM rooms r WHERE r.site_id = s.id) AS rooms,
                (SELECT COUNT(*) FROM racks k JOIN rooms r ON r.id = k.room_id WHERE r.site_id = s.id) AS racks,
                (SELECT COUNT(*) FROM assets a JOIN rooms r ON r.id = a.room_id WHERE r.site_id = s.id AND a.state <> \'ignored\') AS assets,
                (SELECT COUNT(*) FROM subnets n WHERE n.site_id = s.id) AS subnets
            FROM sites s WHERE s.tenant_id = ? ORDER BY s.name', [$t]);
        $alerts = [];
        foreach (Db::all("SELECT a.subject_key, a.severity, r.site_id FROM monitor_alerts a JOIN assets x ON x.id = SUBSTRING_INDEX(SUBSTRING_INDEX(a.subject_key, ':', 2), ':', -1) JOIN rooms r ON r.id = x.room_id WHERE a.tenant_id = ? AND a.status <> 'resolved' AND (a.subject_key LIKE 'asset:%' OR a.subject_key LIKE 'disk:%')", [$t]) as $x) {
            $s = (int)$x['site_id']; $alerts[$s]['open'] = ($alerts[$s]['open'] ?? 0) + 1; if ($x['severity'] === 'critical') $alerts[$s]['critical'] = ($alerts[$s]['critical'] ?? 0) + 1;
        }
        $placed = $unplaced = [];
        foreach ($rows as $r) {
            $r['id'] = (int)$r['id']; foreach (['rooms', 'racks', 'assets', 'subnets'] as $k) $r[$k] = (int)$r[$k];
            $r['alerts'] = $alerts[$r['id']]['open'] ?? 0; $r['critical'] = $alerts[$r['id']]['critical'] ?? 0;
            if ($r['latitude'] !== null && $r['longitude'] !== null) { $r['latitude'] = (float)$r['latitude']; $r['longitude'] = (float)$r['longitude']; $placed[] = $r; } else $unplaced[] = $r;
        }
        return ['placed' => $placed, 'unplaced' => $unplaced, 'tile_url' => (string)(Config::get('map.tile_url') ?: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png')];
    }

    /** Subnets with the devices seen in them, and the links between devices (observed or manual dependencies). Bounded to MAX_NODES devices. */
    public static function topology(int $t, ?int $subnetId = null, ?int $siteId = null): array
    {
        $subs = array_values(array_filter(Ipam::subnets($t), static fn ($s) => ($subnetId === null || $s['id'] === $subnetId) && ($siteId === null || (int)$s['site_id'] === $siteId)));
        $obs = Ipam::observed($t); $members = []; $ips = [];
        foreach ($subs as $s) {
            [$a, $b] = Ipam::parse($s['cidr']);
            foreach ($obs as $n => $entries) if ($n > $a && $n < $b) foreach ($entries as $e) if (!empty($e['asset_id'])) { $members[(int)$e['asset_id']][$s['id']] = true; $ips[(int)$e['asset_id']][Ipam::toIp($n)] = true; }
        }
        $ids = array_keys($members); $truncated = count($ids) > self::MAX_NODES; $ids = array_slice($ids, 0, self::MAX_NODES);
        $edges = [];
        if ($subnetId === null && $siteId === null || $ids) {
            $in = $ids ? implode(',', array_map('intval', $ids)) : '0';
            foreach (Db::all("SELECT from_asset_id f, to_asset_id t, port, protocol, source FROM dependency_edges WHERE tenant_id = ? AND from_asset_id IN ($in) AND to_asset_id IN ($in) AND DATEDIFF(UTC_TIMESTAMP(), last_seen) <= " . Dependencies::STALE_DAYS . ' ORDER BY seen_count DESC LIMIT 600', [$t]) as $e)
                $edges[] = ['from' => (int)$e['f'], 'to' => (int)$e['t'], 'port' => (int)$e['port'], 'protocol' => $e['protocol'], 'kind' => 'observed'];
            foreach (Db::all("SELECT from_asset_id f, to_asset_id t FROM asset_relationships WHERE tenant_id = ? AND rel_type = 'depends_on' AND from_asset_id IN ($in) AND to_asset_id IN ($in)", [$t]) as $e)
                $edges[] = ['from' => (int)$e['f'], 'to' => (int)$e['t'], 'port' => null, 'protocol' => null, 'kind' => 'manual'];
            foreach (Db::all("SELECT from_asset_id f, to_asset_id t FROM asset_relationships WHERE tenant_id = ? AND rel_type = 'parent_of' AND from_asset_id IN ($in) AND to_asset_id IN ($in)", [$t]) as $e)
                $edges[] = ['from' => (int)$e['f'], 'to' => (int)$e['t'], 'port' => null, 'protocol' => null, 'kind' => 'hosts'];
        }
        $nodes = [];
        if ($ids) {
            $alerts = [];
            foreach (Db::all("SELECT subject_key FROM monitor_alerts WHERE tenant_id = ? AND status <> 'resolved' AND (subject_key LIKE 'asset:%' OR subject_key LIKE 'disk:%')", [$t]) as $x) { $p = explode(':', $x['subject_key']); $alerts[(int)$p[1]] = ($alerts[(int)$p[1]] ?? 0) + 1; }
            foreach (Db::all('SELECT id, hostname, type_key, state, lifecycle_status FROM assets WHERE tenant_id = ? AND id IN (' . implode(',', array_map('intval', $ids)) . ')', [$t]) as $a) {
                $id = (int)$a['id'];
                $nodes[] = ['id' => $id, 'hostname' => $a['hostname'], 'type_key' => $a['type_key'], 'type' => $a['type_key'] ? AssetTypes::label($a['type_key']) : 'Unclassified', 'icon' => ($a['type_key'] ? (AssetTypes::info($a['type_key'])['icon'] ?? null) : null) ?? 'fa-circle-question', 'state' => $a['state'], 'ips' => array_keys($ips[$id] ?? []), 'subnets' => array_map('intval', array_keys($members[$id] ?? [])), 'alerts' => $alerts[$id] ?? 0];
            }
        }
        $subs = array_map(static fn ($s) => ['id' => $s['id'], 'name' => $s['name'], 'cidr' => $s['cidr'], 'site_id' => $s['site_id'] === null ? null : (int)$s['site_id'], 'site_name' => $s['site_name'], 'vlan' => $s['vlan'], 'used' => $s['used'], 'percent' => $s['percent'], 'conflicts' => $s['conflicts']], $subs);
        return ['subnets' => $subs, 'nodes' => $nodes, 'edges' => $edges, 'truncated' => $truncated];
    }

    public static function validCoords(mixed $lat, mixed $lng): ?array
    {
        if (($lat === null || $lat === '') && ($lng === null || $lng === '')) return null;
        if (!is_numeric($lat) || !is_numeric($lng) || (float)$lat < -90 || (float)$lat > 90 || (float)$lng < -180 || (float)$lng > 180) throw new ApiException(422, 'invalid', 'Latitude must be -90 to 90 and longitude -180 to 180, both given.');
        return [round((float)$lat, 6), round((float)$lng, 6)];
    }
}
