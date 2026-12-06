<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, Db, Dependencies};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Slim\Routing\RouteCollectorProxy as Group;

/** What each device talks to, what talks to it, and what is affected if it goes down. Scoped to the signed-in company. */
final class DependencyModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->get('/assets/{id:\d+}/dependencies', [self::class, 'dependencies'])->add(new Need('assets.read'));
        $g->get('/assets/{id:\d+}/impact', [self::class, 'impact'])->add(new Need('assets.read'));
        $g->get('/assets/{id:\d+}/connections', [self::class, 'connections'])->add(new Need('assets.security.read'));
    }

    /** @return array<string,mixed> */
    private function asset(Request $req, int $id): array
    {
        $a = Db::one('SELECT id, hostname, asset_tag FROM assets WHERE id = ? AND tenant_id = ?', [$id, $this->tid($req)]);
        if (!$a) throw new ApiException(404, 'not_found', 'Unknown asset.');
        return $a;
    }

    public function dependencies(Request $req, Response $res, array $a): Response
    {
        $me = $this->asset($req, (int)$a['id']);
        return $this->json($res, ['asset' => $me, 'data' => Dependencies::neighbours($this->tid($req), (int)$me['id']), 'stale_days' => Dependencies::STALE_DAYS]);
    }

    public function impact(Request $req, Response $res, array $a): Response
    {
        $me = $this->asset($req, (int)$a['id']);
        $lv = max(1, min(6, (int)$this->q($req, 'levels', 4)));
        return $this->json($res, ['asset' => $me, 'data' => Dependencies::impact($this->tid($req), (int)$me['id'], $lv), 'levels' => $lv]);
    }

    /** Raw summarised connections: remote addresses reveal where a device talks to, so this needs the security permission. */
    public function connections(Request $req, Response $res, array $a): Response
    {
        $me = $this->asset($req, (int)$a['id']);
        $rows = Db::all('SELECT c.process_name, c.remote_address, c.remote_port, c.protocol, c.first_seen, c.last_seen, c.seen_count FROM asset_connections c WHERE c.tenant_id = ? AND c.asset_id = ? ORDER BY c.last_seen DESC, c.seen_count DESC LIMIT 500', [$this->tid($req), $me['id']]);
        $own = Dependencies::ipOwners($this->tid($req)); $names = [];
        foreach (Db::all('SELECT id, hostname FROM assets WHERE tenant_id = ?', [$this->tid($req)]) as $r) $names[(int)$r['id']] = $r['hostname'];
        foreach ($rows as &$r) $r['known_asset'] = isset($own[$r['remote_address']]) ? ($names[$own[$r['remote_address']]] ?? null) : null;   // matched only when exactly one asset owns the address
        unset($r);
        return $this->json($res, ['data' => $rows, 'retention_days' => Dependencies::RETENTION_DAYS]);
    }
}
