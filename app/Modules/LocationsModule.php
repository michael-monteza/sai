<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, AssetTypes, Audit, Db, Locations};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Slim\Routing\RouteCollectorProxy as Group;

/** Sites, rooms and racks, and where assets sit. Everything is scoped to the signed-in company. Deleting something that still holds something is refused. */
final class LocationsModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->get('/locations', [self::class, 'tree'])->add(new Need('assets.read'));
        $g->post('/locations/sites', [self::class, 'saveSite'])->add(new Need('assets.write'));
        $g->post('/locations/sites/{id:\d+}', [self::class, 'saveSite'])->add(new Need('assets.write'));
        $g->post('/locations/sites/{id:\d+}/delete', [self::class, 'deleteSite'])->add(new Need('assets.write'));
        $g->post('/locations/rooms', [self::class, 'saveRoom'])->add(new Need('assets.write'));
        $g->post('/locations/rooms/{id:\d+}', [self::class, 'saveRoom'])->add(new Need('assets.write'));
        $g->post('/locations/rooms/{id:\d+}/delete', [self::class, 'deleteRoom'])->add(new Need('assets.write'));
        $g->post('/locations/racks', [self::class, 'saveRack'])->add(new Need('assets.write'));
        $g->post('/locations/racks/{id:\d+}', [self::class, 'saveRack'])->add(new Need('assets.write'));
        $g->post('/locations/racks/{id:\d+}/delete', [self::class, 'deleteRack'])->add(new Need('assets.write'));
        $g->get('/locations/racks/{id:\d+}', [self::class, 'rack'])->add(new Need('assets.read'));
        $g->post('/locations/racks/{id:\d+}/place', [self::class, 'place'])->add(new Need('assets.write'));
        $g->post('/locations/racks/{id:\d+}/remove', [self::class, 'remove'])->add(new Need('assets.write'));
        $g->post('/locations/rooms/{id:\d+}/assign', [self::class, 'assign'])->add(new Need('assets.write'));
        $g->post('/locations/import-text', [self::class, 'importText'])->add(new Need('assets.write'));
    }

    private function owned(string $table, int $id, int $t): array
    {
        return Db::one("SELECT * FROM `$table` WHERE id = ? AND tenant_id = ?", [$id, $t]) ?? throw new ApiException(404, 'not_found', 'Not found.');
    }

    private function dup(string $sql, array $args): void
    {
        if (Db::val($sql, $args)) throw new ApiException(409, 'duplicate', 'This name is already used here.', ['name' => 'duplicate']);
    }

    public function tree(Request $req, Response $res): Response
    {
        $t = $this->tid($req);
        return $this->json($res, ['data' => Locations::tree($t), 'unplaced' => (int)Db::val("SELECT COUNT(*) FROM assets WHERE tenant_id = ? AND state = 'managed' AND room_id IS NULL AND lifecycle_status NOT IN ('disposed','retired')", [$t])]);
    }

    public function saveSite(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $id = (int)($a['id'] ?? 0); $name = (string)$this->str($b, 'name', 100, true);
        $this->dup('SELECT 1 FROM sites WHERE tenant_id = ? AND name = ? AND id <> ?', [$t, $name, $id]);
        if ($id) { $this->owned('sites', $id, $t); $c = \Saip\NetMap::validCoords($b['latitude'] ?? null, $b['longitude'] ?? null); Db::run('UPDATE sites SET name = ?, address = ?, notes = ?, latitude = ?, longitude = ? WHERE id = ? AND tenant_id = ?', [$name, $this->str($b, 'address', 250), $this->str($b, 'notes', 300), $c[0] ?? null, $c[1] ?? null, $id, $t]); }
        else { $c = \Saip\NetMap::validCoords($b['latitude'] ?? null, $b['longitude'] ?? null); Db::run('INSERT INTO sites (tenant_id, name, address, notes, latitude, longitude) VALUES (?,?,?,?,?,?)', [$t, $name, $this->str($b, 'address', 250), $this->str($b, 'notes', 300), $c[0] ?? null, $c[1] ?? null]); $id = (int)Db::insertId(); }
        Audit::log($this->actor($req), $a ? 'site_updated' : 'site_created', $name, [], $t);
        return $this->json($res, ['id' => $id], $a ? 200 : 201);
    }

    public function deleteSite(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $s = $this->owned('sites', (int)$a['id'], $t);
        if (Db::val('SELECT 1 FROM rooms WHERE site_id = ?', [$s['id']])) throw new ApiException(409, 'conflict', 'This site still has rooms. Delete or move them first.');
        Db::run('DELETE FROM sites WHERE id = ? AND tenant_id = ?', [$s['id'], $t]);
        Audit::log($this->actor($req), 'site_deleted', $s['name'], [], $t);
        return $this->json($res, ['status' => 'ok']);
    }

    public function saveRoom(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $id = (int)($a['id'] ?? 0); $name = (string)$this->str($b, 'name', 100, true);
        $cur = $id ? $this->owned('rooms', $id, $t) : null;
        $site = $this->owned('sites', (int)($b['site_id'] ?? ($cur['site_id'] ?? 0)), $t);
        $this->dup('SELECT 1 FROM rooms WHERE site_id = ? AND name = ? AND id <> ?', [$site['id'], $name, $id]);
        if ($cur) Db::run('UPDATE rooms SET name = ?, floor = ?, site_id = ? WHERE id = ? AND tenant_id = ?', [$name, $this->str($b, 'floor', 40), $site['id'], $id, $t]);
        else { Db::run('INSERT INTO rooms (tenant_id, site_id, name, floor) VALUES (?,?,?,?)', [$t, $site['id'], $name, $this->str($b, 'floor', 40)]); $id = (int)Db::insertId(); }
        Audit::log($this->actor($req), $a ? 'room_updated' : 'room_created', $site['name'] . ' / ' . $name, [], $t);
        return $this->json($res, ['id' => $id], $a ? 200 : 201);
    }

    public function deleteRoom(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $r = $this->owned('rooms', (int)$a['id'], $t);
        if (Db::val('SELECT 1 FROM racks WHERE room_id = ?', [$r['id']])) throw new ApiException(409, 'conflict', 'This room still has racks. Delete or move them first.');
        Db::run('UPDATE assets SET room_id = NULL WHERE room_id = ? AND tenant_id = ?', [$r['id'], $t]);   // assets stay in the register, just not placed
        Db::run('DELETE FROM rooms WHERE id = ? AND tenant_id = ?', [$r['id'], $t]);
        Audit::log($this->actor($req), 'room_deleted', $r['name'], [], $t);
        return $this->json($res, ['status' => 'ok']);
    }

    public function saveRack(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $id = (int)($a['id'] ?? 0); $name = (string)$this->str($b, 'name', 100, true);
        $units = (int)($b['units'] ?? 42); if ($units < 1 || $units > 60) throw new ApiException(422, 'validation_failed', 'A rack has 1 to 60 units.', ['units' => 'invalid']);
        $cur = $id ? $this->owned('racks', $id, $t) : null;
        $room = $this->owned('rooms', (int)($b['room_id'] ?? ($cur['room_id'] ?? 0)), $t);
        $this->dup('SELECT 1 FROM racks WHERE room_id = ? AND name = ? AND id <> ?', [$room['id'], $name, $id]);
        if ($cur) {
            $top = (int)Db::val('SELECT COALESCE(MAX(rack_u + rack_h - 1), 0) FROM assets WHERE rack_id = ?', [$id]);
            if ($units < $top) throw new ApiException(409, 'conflict', "Devices are mounted up to unit $top; the rack cannot be smaller than that.", ['units' => 'invalid']);
            Db::run('UPDATE racks SET name = ?, units = ?, room_id = ? WHERE id = ? AND tenant_id = ?', [$name, $units, $room['id'], $id, $t]);
            Db::run('UPDATE assets SET room_id = ? WHERE rack_id = ? AND tenant_id = ?', [$room['id'], $id, $t]);   // a rack moved to another room takes its devices along
        } else { Db::run('INSERT INTO racks (tenant_id, room_id, name, units) VALUES (?,?,?,?)', [$t, $room['id'], $name, $units]); $id = (int)Db::insertId(); }
        Audit::log($this->actor($req), $a ? 'rack_updated' : 'rack_created', $name, ['units' => $units], $t);
        return $this->json($res, ['id' => $id], $a ? 200 : 201);
    }

    public function deleteRack(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $k = $this->owned('racks', (int)$a['id'], $t);
        Db::run('UPDATE assets SET rack_id = NULL, rack_u = NULL, rack_h = NULL WHERE rack_id = ? AND tenant_id = ?', [$k['id'], $t]);   // the devices stay in their room
        Db::run('DELETE FROM racks WHERE id = ? AND tenant_id = ?', [$k['id'], $t]);
        Audit::log($this->actor($req), 'rack_deleted', $k['name'], [], $t);
        return $this->json($res, ['status' => 'ok']);
    }

    public function rack(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $k = $this->owned('racks', (int)$a['id'], $t);
        $k['room'] = Db::one('SELECT r.name AS room, s.name AS site FROM rooms r JOIN sites s ON s.id = r.site_id WHERE r.id = ?', [$k['room_id']]);
        $slots = Locations::contents((int)$k['id']);
        foreach ($slots as &$s) { $s['type_label'] = (string)$s['asset_type']; }
        unset($s);
        return $this->json($res, ['rack' => $k, 'slots' => $slots, 'used' => array_sum(array_column($slots, 'h'))]);
    }

    /** POST racks/{id}/place {asset_id, u, h}: u is the lowest unit the device occupies. */
    public function place(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $k = $this->owned('racks', (int)$a['id'], $t);
        Locations::place($t, $k, (int)($b['asset_id'] ?? 0), (int)($b['u'] ?? 0), (int)($b['h'] ?? 1));
        Audit::log($this->actor($req), 'rack_device_placed', $k['name'], ['asset_id' => (int)$b['asset_id'], 'u' => (int)$b['u'], 'h' => (int)($b['h'] ?? 1)], $t);
        return $this->json($res, ['status' => 'ok'], 201);
    }

    public function remove(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $k = $this->owned('racks', (int)$a['id'], $t);
        $n = Db::run('UPDATE assets SET rack_id = NULL, rack_u = NULL, rack_h = NULL WHERE id = ? AND tenant_id = ? AND rack_id = ?', [(int)($b['asset_id'] ?? 0), $t, $k['id']]);
        if (!$n) throw new ApiException(404, 'not_found', 'That device is not in this rack.');
        Audit::log($this->actor($req), 'rack_device_removed', $k['name'], ['asset_id' => (int)$b['asset_id']], $t);
        return $this->json($res, ['status' => 'ok']);
    }

    /** POST rooms/{id}/assign {asset_ids:[...]}: puts assets in a room (taking them out of any rack). An empty list does nothing. */
    public function assign(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $r = $this->owned('rooms', (int)$a['id'], $t);
        $ids = array_values(array_unique(array_map('intval', is_array($b['asset_ids'] ?? null) ? $b['asset_ids'] : [])));
        if (!$ids || count($ids) > 1000) throw new ApiException(422, 'validation_failed', 'Choose between 1 and 1000 assets.', ['asset_ids' => 'invalid']);
        $in = implode(',', $ids);
        $n = Db::run("UPDATE assets SET rack_id = IF(room_id <=> ?, rack_id, NULL), rack_u = IF(room_id <=> ?, rack_u, NULL), rack_h = IF(room_id <=> ?, rack_h, NULL), room_id = ?, updated_at = UTC_TIMESTAMP() WHERE tenant_id = ? AND state <> 'ignored' AND id IN ($in)", [$r['id'], $r['id'], $r['id'], $r['id'], $t]);   // rack columns first: MySQL reads room_id as already updated once it is assigned
        Audit::log($this->actor($req), 'room_assets_assigned', $r['name'], ['assets' => $n], $t);
        return $this->json($res, ['status' => 'ok', 'assigned' => $n]);
    }

    public function importText(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $n = Locations::fromText($t);
        Audit::log($this->actor($req), 'locations_created_from_text', null, $n, $t);
        return $this->json($res, $n);
    }
}
