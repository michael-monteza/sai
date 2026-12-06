<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, Audit, Db, NetMap};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Slim\Routing\RouteCollectorProxy as Group;

/** The Asset Map (sites on a map) and the Network Map (subnets, devices, links). Read-only apart from placing a site. */
final class MapModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->get('/map', [self::class, 'sites'])->add(new Need('assets.read'));
        $g->post('/map/sites/{id:\d+}/place', [self::class, 'place'])->add(new Need('assets.write'));
        $g->get('/map/network', [self::class, 'network'])->add(new Need('assets.read'));
    }

    public function sites(Request $req, Response $res): Response { return $this->json($res, NetMap::sites($this->tid($req))); }

    /** Sets or clears a site's position. */
    public function place(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $id = (int)$a['id'];
        $s = Db::one('SELECT name FROM sites WHERE id = ? AND tenant_id = ?', [$id, $t]) ?? throw new ApiException(404, 'not_found', 'Not found.');
        $c = NetMap::validCoords($b['latitude'] ?? null, $b['longitude'] ?? null);
        Db::run('UPDATE sites SET latitude = ?, longitude = ? WHERE id = ?', [$c[0] ?? null, $c[1] ?? null, $id]);
        Audit::log($this->actor($req), 'site_placed', $s['name'], $c ? ['lat' => $c[0], 'lng' => $c[1]] : ['cleared' => true], $t);
        return $this->json($res, ['ok' => true]);
    }

    public function network(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $sn = $this->q($req, 'subnet'); $st = $this->q($req, 'site');
        return $this->json($res, NetMap::topology($t, $sn !== null && $sn !== '' ? (int)$sn : null, $st !== null && $st !== '' ? (int)$st : null));
    }
}
