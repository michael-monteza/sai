<?php
declare(strict_types=1);

namespace Saip;

/** Sites, rooms and racks (Release C1): the tree, rack contents and placing assets. Requests are handled by LocationsModule. */
final class Locations
{
    /** @return list<array<string,mixed>> sites with their rooms and racks, and counts */
    public static function tree(int $t): array
    {
        $sites = Db::all('SELECT id, name, address, notes, latitude, longitude FROM sites WHERE tenant_id = ? ORDER BY name', [$t]);
        $rooms = Db::all('SELECT r.id, r.site_id, r.name, r.floor, (SELECT COUNT(*) FROM assets a WHERE a.room_id = r.id) AS assets FROM rooms r WHERE r.tenant_id = ? ORDER BY r.name', [$t]);
        $racks = Db::all('SELECT k.id, k.room_id, k.name, k.units, (SELECT COALESCE(SUM(a.rack_h),0) FROM assets a WHERE a.rack_id = k.id) AS used, (SELECT COUNT(*) FROM assets a WHERE a.rack_id = k.id) AS assets FROM racks k WHERE k.tenant_id = ? ORDER BY k.name', [$t]);
        foreach ($racks as &$k) { $k['id'] = (int)$k['id']; $k['room_id'] = (int)$k['room_id']; $k['units'] = (int)$k['units']; $k['used'] = (int)$k['used']; $k['assets'] = (int)$k['assets']; }
        unset($k);
        foreach ($rooms as &$r) { $r['id'] = (int)$r['id']; $r['site_id'] = (int)$r['site_id']; $r['assets'] = (int)$r['assets']; $r['racks'] = array_values(array_filter($racks, static fn ($k) => $k['room_id'] === $r['id'])); }
        unset($r);
        foreach ($sites as &$s) { $s['id'] = (int)$s['id']; $s['rooms'] = array_values(array_filter($rooms, static fn ($r) => $r['site_id'] === $s['id'])); }
        return $sites;
    }

    /** What sits in a rack, top unit first. @return list<array<string,mixed>> */
    public static function contents(int $rack): array
    {
        $rows = Db::all('SELECT a.id AS asset_id, a.hostname, a.asset_tag, a.asset_type, a.rack_u AS u, a.rack_h AS h FROM assets a WHERE a.rack_id = ? ORDER BY a.rack_u DESC', [$rack]);
        foreach ($rows as &$r) { $r['asset_id'] = (int)$r['asset_id']; $r['u'] = (int)$r['u']; $r['h'] = (int)$r['h']; }
        return $rows;
    }

    /** Places an asset in a rack at units u .. u+h-1. Moving an asset that is already in a rack is allowed; overlapping another asset is not. */
    public static function place(int $t, array $rack, int $assetId, int $u, int $h): void
    {
        $a = Db::one("SELECT id, hostname FROM assets WHERE id = ? AND tenant_id = ? AND state <> 'ignored'", [$assetId, $t]) ?? throw new ApiException(404, 'not_found', 'Unknown asset.');
        if ($h < 1 || $u < 1 || $h > 60 || $u + $h - 1 > (int)$rack['units']) throw new ApiException(422, 'validation_failed', "The device must fit inside the rack's {$rack['units']} units (first unit + height).", ['u' => 'invalid']);
        $hit = Db::one('SELECT hostname, rack_u, rack_h FROM assets WHERE rack_id = ? AND id <> ? AND rack_u <= ? AND rack_u + rack_h - 1 >= ? LIMIT 1', [$rack['id'], $assetId, $u + $h - 1, $u]);
        if ($hit) throw new ApiException(409, 'conflict', "Units {$hit['rack_u']}-" . ($hit['rack_u'] + $hit['rack_h'] - 1) . " are taken by {$hit['hostname']}.", ['u' => 'overlap']);
        Db::run('UPDATE assets SET rack_id = ?, rack_u = ?, rack_h = ?, room_id = ?, updated_at = UTC_TIMESTAMP() WHERE id = ? AND tenant_id = ?', [$rack['id'], $u, $h, $rack['room_id'], $assetId, $t]);
    }

    /** Turns the free-text site and room of assets into records and links the assets. Existing records are reused by name. @return array{sites:int,rooms:int,assets:int} */
    public static function fromText(int $t): array
    {
        $n = ['sites' => 0, 'rooms' => 0, 'assets' => 0];
        foreach (Db::all("SELECT DISTINCT TRIM(site) AS site, TRIM(COALESCE(room, '')) AS room FROM assets WHERE tenant_id = ? AND room_id IS NULL AND state <> 'ignored' AND site IS NOT NULL AND TRIM(site) <> ''", [$t]) as $r) {
            $sid = Db::val('SELECT id FROM sites WHERE tenant_id = ? AND name = ?', [$t, $r['site']]);
            if (!$sid) { Db::run('INSERT INTO sites (tenant_id, name) VALUES (?,?)', [$t, mb_substr($r['site'], 0, 100)]); $sid = Db::insertId(); $n['sites']++; }
            $room = $r['room'] === '' ? 'Unassigned' : $r['room'];
            $rid = Db::val('SELECT id FROM rooms WHERE site_id = ? AND name = ?', [$sid, $room]);
            if (!$rid) { Db::run('INSERT INTO rooms (tenant_id, site_id, name) VALUES (?,?,?)', [$t, $sid, mb_substr($room, 0, 100)]); $rid = Db::insertId(); $n['rooms']++; }
            $n['assets'] += Db::run("UPDATE assets SET room_id = ? WHERE tenant_id = ? AND room_id IS NULL AND state <> 'ignored' AND TRIM(site) = ? AND TRIM(COALESCE(room, '')) = ?", [$rid, $t, $r['site'], $r['room']]);
        }
        return $n;
    }
}
