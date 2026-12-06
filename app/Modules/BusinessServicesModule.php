<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, Audit, BusinessServices as BS, Db, ServiceDiscovery};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Slim\Routing\RouteCollectorProxy as Group;

/** Business services > applications > components and the devices that run them: catalogue, bindings, map, impact check, CSV. */
final class BusinessServicesModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->get('/bservices', [self::class, 'list'])->add(new Need('services.read'));
        $g->get('/bservices/export', [self::class, 'export'])->add(new Need('services.read'));
        $g->get('/bservices/impact', [self::class, 'impact'])->add(new Need('services.read'));
        $g->post('/bservices', [self::class, 'create'])->add(new Need('services.write'));
        $g->get('/bservices/{id:\d+}', [self::class, 'show'])->add(new Need('services.read'));
        $g->post('/bservices/{id:\d+}', [self::class, 'update'])->add(new Need('services.write'));
        $g->post('/bservices/{id:\d+}/delete', [self::class, 'delete'])->add(new Need('services.delete'));
        $g->post('/bservices/{id:\d+}/bindings', [self::class, 'bind'])->add(new Need('services.write'));
        $g->post('/bservices/bindings/{id:\d+}/delete', [self::class, 'unbind'])->add(new Need('services.write'));
        $g->post('/bservices/map-suggestions', [self::class, 'mapSuggestions'])->add(new Need('services.write'));
        $g->get('/assets/{id:\d+}/bservices', [self::class, 'forAsset'])->add(new Need('services.read'));
    }

    private function find(int $t, int $id): array
    {
        return Db::one('SELECT * FROM business_services WHERE id = ? AND tenant_id = ?', [$id, $t]) ?? throw new ApiException(404, 'not_found', 'Unknown service.');
    }

    private function fields(Request $req, int $t, ?array $cur): array
    {
        $b = $this->body($req);
        $name = $this->str($b, 'name', 150, $cur === null);
        $kind = array_key_exists('kind', $b) ? (string)$b['kind'] : ($cur['kind'] ?? 'service');
        $crit = array_key_exists('criticality', $b) ? (string)$b['criticality'] : ($cur['criticality'] ?? 'medium');
        if (!isset(BS::KINDS[$kind])) throw new ApiException(422, 'validation_failed', 'Unknown kind.', ['kind' => 'invalid']);
        if (!isset(BS::CRITICALITY[$crit])) throw new ApiException(422, 'validation_failed', 'Unknown criticality.', ['criticality' => 'invalid']);
        $parent = array_key_exists('parent_id', $b) ? (($b['parent_id'] === null || $b['parent_id'] === '') ? null : (int)$b['parent_id']) : (($cur['parent_id'] ?? null) === null ? null : (int)$cur['parent_id']);
        if ($cur === null && $kind === 'service') $parent = null;
        BS::checkParent($t, $parent, $cur ? (int)$cur['id'] : null);
        return ['name' => $name ?? $cur['name'], 'kind' => $kind, 'criticality' => $crit, 'parent_id' => $parent,
            'owner' => array_key_exists('owner', $b) ? $this->str($b, 'owner', 150) : ($cur['owner'] ?? null), 'description' => array_key_exists('description', $b) ? $this->str($b, 'description', 500) : ($cur['description'] ?? null)];
    }

    public function list(Request $req, Response $res): Response
    {
        $t = $this->tid($req);
        $rows = Db::all('SELECT s.id, s.parent_id, s.name, s.kind, s.criticality, s.owner, s.description, p.name parent_name,
                                (SELECT COUNT(DISTINCT b.asset_id) FROM service_bindings b WHERE b.service_id = s.id) devices
                         FROM business_services s LEFT JOIN business_services p ON p.id = s.parent_id WHERE s.tenant_id = ? ORDER BY s.name', [$t]);
        foreach ($rows as &$r) {
            $d = BS::devices($t, (int)$r['id']);
            $r['devices_total'] = count(array_unique(array_column($d, 'asset_id')));
            $r['spof'] = count(array_unique(array_map('intval', array_column(array_filter($d, static fn ($x) => $x['spof']), 'asset_id'))));
        }
        unset($r);
        return $this->json($res, ['data' => $rows, 'kinds' => BS::KINDS, 'criticality' => BS::CRITICALITY, 'roles' => BS::ROLES]);
    }

    public function show(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $s = $this->find($t, (int)$a['id']);
        return $this->json($res, ['service' => $s] + BS::map($t, (int)$s['id']) + ['roles' => BS::ROLES]);
    }

    public function create(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $f = $this->fields($req, $t, null);
        if (Db::val('SELECT 1 FROM business_services WHERE tenant_id = ? AND name = ?', [$t, $f['name']])) throw new ApiException(409, 'duplicate', 'A service with this name already exists.', ['name' => 'duplicate']);
        Db::run('INSERT INTO business_services (tenant_id, parent_id, name, kind, criticality, owner, description, created_by) VALUES (?,?,?,?,?,?,?,?)', [$t, $f['parent_id'], $f['name'], $f['kind'], $f['criticality'], $f['owner'], $f['description'], $this->actor($req)]);
        $id = (int)Db::insertId(); Audit::log($this->actor($req), 'bservice_created', $f['name'], ['kind' => $f['kind']], $t);
        return $this->json($res, ['id' => $id], 201);
    }

    public function update(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $cur = $this->find($t, (int)$a['id']); $f = $this->fields($req, $t, $cur);
        if (Db::val('SELECT 1 FROM business_services WHERE tenant_id = ? AND name = ? AND id <> ?', [$t, $f['name'], $cur['id']])) throw new ApiException(409, 'duplicate', 'A service with this name already exists.', ['name' => 'duplicate']);
        Db::run('UPDATE business_services SET parent_id = ?, name = ?, kind = ?, criticality = ?, owner = ?, description = ? WHERE id = ? AND tenant_id = ?', [$f['parent_id'], $f['name'], $f['kind'], $f['criticality'], $f['owner'], $f['description'], $cur['id'], $t]);
        Audit::log($this->actor($req), 'bservice_updated', $f['name'], null, $t);
        return $this->json($res, ['ok' => true]);
    }

    public function delete(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $cur = $this->find($t, (int)$a['id']);
        $n = (int)Db::val('SELECT COUNT(*) FROM service_bindings WHERE service_id = ?', [$cur['id']]);
        Db::run('DELETE FROM business_services WHERE id = ? AND tenant_id = ?', [$cur['id'], $t]);   // bindings go with it; children move to the top level
        Audit::log($this->actor($req), 'bservice_deleted', $cur['name'], ['bindings' => $n], $t);
        return $this->json($res, ['deleted' => 1, 'bindings' => $n]);
    }

    /** POST bservices/{id}/bindings {asset_id, role, port?, process?} */
    public function bind(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $s = $this->find($t, (int)$a['id']); $b = $this->body($req);
        $asset = Db::one('SELECT id, hostname FROM assets WHERE id = ? AND tenant_id = ?', [(int)($b['asset_id'] ?? 0), $t]) ?? throw new ApiException(404, 'not_found', 'Unknown asset.');
        $role = (string)($b['role'] ?? 'application'); if (!isset(BS::ROLES[$role])) throw new ApiException(422, 'validation_failed', 'Unknown role.', ['role' => 'invalid']);
        $port = isset($b['port']) && $b['port'] !== '' ? (int)$b['port'] : null;
        if ($port !== null && ($port < 1 || $port > 65535)) throw new ApiException(422, 'validation_failed', 'Port must be 1-65535.', ['port' => 'invalid']);
        if (Db::val('SELECT 1 FROM service_bindings WHERE service_id = ? AND asset_id = ? AND role = ?', [$s['id'], $asset['id'], $role])) throw new ApiException(409, 'duplicate', 'This device already has that role in this service.');
        Db::run('INSERT INTO service_bindings (tenant_id, service_id, asset_id, role, port, process, created_by) VALUES (?,?,?,?,?,?,?)', [$t, $s['id'], $asset['id'], $role, $port, $this->str($b, 'process', 100), $this->actor($req)]);
        $bid = (int)Db::insertId();
        Audit::log($this->actor($req), 'bservice_bound', $s['name'] . ' <- ' . $asset['hostname'], ['role' => $role], $t);
        return $this->json($res, ['id' => $bid], 201);
    }

    public function unbind(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req);
        $r = Db::one('SELECT b.id, s.name, x.hostname FROM service_bindings b JOIN business_services s ON s.id = b.service_id JOIN assets x ON x.id = b.asset_id WHERE b.id = ? AND b.tenant_id = ?', [(int)$a['id'], $t]) ?? throw new ApiException(404, 'not_found', 'Unknown binding.');
        Db::run('DELETE FROM service_bindings WHERE id = ? AND tenant_id = ?', [$r['id'], $t]);
        Audit::log($this->actor($req), 'bservice_unbound', $r['name'] . ' x ' . $r['hostname'], null, $t);
        return $this->json($res, ['deleted' => 1]);
    }

    /** POST bservices/map-suggestions {ids, service_id}: accepts discovered services and binds each device to the business service in one step. */
    public function mapSuggestions(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $ids = $this->ids($b);
        $s = $this->find($t, (int)($b['service_id'] ?? 0));
        $rows = Db::all('SELECT id, asset_id, rule_key, evidence FROM service_suggestions WHERE tenant_id = ? AND id IN (' . $this->in($ids) . ')', array_merge([$t], $ids));
        if (!$rows) throw new ApiException(404, 'not_found', 'No matching suggestions.');
        $rules = ServiceDiscovery::rules(); $made = 0; $had = 0;
        foreach ($rows as $r) {
            $role = BS::roleForCategory($rules[$r['rule_key']][1] ?? '');
            $port = preg_match('/port (\d{1,5})(?: \(([^)]+)\))?/', (string)$r['evidence'], $m) ? [(int)$m[1], $m[2] ?? null] : [null, null];
            if ($port[0] !== null && ($port[0] < 1 || $port[0] > 65535)) $port = [null, null];
            if (Db::val('SELECT 1 FROM service_bindings WHERE service_id = ? AND asset_id = ? AND role = ?', [$s['id'], $r['asset_id'], $role])) { $had++; }
            else { Db::run("INSERT INTO service_bindings (tenant_id, service_id, asset_id, role, port, process, source, suggestion_id, created_by) VALUES (?,?,?,?,?,?, 'suggestion', ?, ?)", [$t, $s['id'], $r['asset_id'], $role, $port[0], $port[1] === null ? null : mb_substr($port[1], 0, 100), $r['id'], $this->actor($req)]); $made++; }
        }
        Db::run("UPDATE service_suggestions SET status = 'accepted', decided_by = ?, decided_at = UTC_TIMESTAMP() WHERE tenant_id = ? AND id IN (" . $this->in($ids) . ')', array_merge([$this->actor($req), $t], $ids));
        Audit::log($this->actor($req), 'bservice_mapped_suggestions', $s['name'], ['bound' => $made, 'already' => $had], $t);
        return $this->json($res, ['bound' => $made, 'already' => $had]);
    }

    /** GET bservices/impact?asset_id= */
    public function impact(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $id = (int)$this->q($req, 'asset_id', 0);
        if (!Db::val('SELECT 1 FROM assets WHERE id = ? AND tenant_id = ?', [$id, $t])) throw new ApiException(404, 'not_found', 'Unknown asset.');
        return $this->json($res, ['data' => BS::impact($t, $id)]);
    }

    /** GET assets/{id}/bservices: what a device runs (for the asset's Services tab), plus open suggestions for it. */
    public function forAsset(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $id = (int)$a['id'];
        if (!Db::val('SELECT 1 FROM assets WHERE id = ? AND tenant_id = ?', [$id, $t])) throw new ApiException(404, 'not_found', 'Unknown asset.');
        $rows = Db::all('SELECT b.id, b.service_id, s.name service_name, s.kind, s.criticality, b.role, b.port, b.process, b.source FROM service_bindings b JOIN business_services s ON s.id = b.service_id WHERE b.tenant_id = ? AND b.asset_id = ? ORDER BY s.name', [$t, $id]);
        $rules = ServiceDiscovery::rules();
        $sug = Db::all("SELECT id, rule_key, confidence, evidence, status FROM service_suggestions WHERE tenant_id = ? AND asset_id = ? AND status <> 'dismissed' ORDER BY status = 'new' DESC", [$t, $id]);
        foreach ($sug as &$s) $s['label'] = $rules[$s['rule_key']][0] ?? $s['rule_key'];
        unset($s);
        return $this->json($res, ['bindings' => $rows, 'suggestions' => $sug, 'impact' => BS::impact($t, $id), 'roles' => BS::ROLES]);
    }

    public function export(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $out = [];
        foreach (Db::all('SELECT id, name, kind, criticality, owner FROM business_services WHERE tenant_id = ? ORDER BY name', [$t]) as $s) {
            $devs = array_filter(BS::devices($t, (int)$s['id']), static fn ($d) => (int)$d['service_id'] === (int)$s['id']);
            if (!$devs) $out[] = [$s['name'], BS::KINDS[$s['kind']], BS::CRITICALITY[$s['criticality']], $s['owner'], '', '', '', '', ''];
            foreach (BS::devices($t, (int)$s['id']) as $d) if ((int)$d['service_id'] === (int)$s['id']) $out[] = [$s['name'], BS::KINDS[$s['kind']], BS::CRITICALITY[$s['criticality']], $s['owner'], $d['hostname'], BS::ROLES[$d['role']] ?? $d['role'], $d['port'], $d['process'], $d['spof'] ? 'yes' : 'no'];
        }
        $csv = $this->csv(['Service', 'Kind', 'Criticality', 'Owner', 'Device', 'Role', 'Port', 'Process', 'Single point of failure'], $out);
        Audit::log($this->actor($req), 'bservices_exported', null, ['rows' => count($out)], $t);
        return $this->raw($res, $csv, 'text/csv; charset=utf-8', 'service-device-map.csv');
    }
}
