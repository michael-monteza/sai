<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, Audit, Config, Db, NetworkDiscovery, RateLimiter};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Slim\Routing\RouteCollectorProxy as Group;

/**
 * Network discovery. Administrators approve address ranges and record who authorised the scan (console, assets.network.scan).
 * The discovery agent (Discover-Network.ps1, run from one designated host) pulls the approved ranges and posts what it found, using a
 * per-company token with scope network.discover. The server re-checks every address against the approved range.
 */
final class NetworkDiscoveryModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->get('/assets/network/scopes', [self::class, 'scopes'])->add(new Need('assets.network.scan'));
        $g->post('/assets/network/scopes', [self::class, 'saveScope'])->add(new Need('assets.network.scan'));
        $g->post('/assets/network/scopes/{id:\d+}', [self::class, 'saveScope'])->add(new Need('assets.network.scan'));
        $g->delete('/assets/network/scopes/{id:\d+}', [self::class, 'deleteScope'])->add(new Need('assets.network.scan'));
        $g->get('/assets/network/hosts', [self::class, 'hosts'])->add(new Need('assets.network.scan'));
    }

    /** Machine endpoints, registered on the API group (no browser session). */
    public static function registerAgent(Group $api): void
    {
        $api->get('/network/scopes', [self::class, 'agentScopes']);
        $api->post('/network/results', [self::class, 'agentResults']);
    }

    // ---------------- console ----------------
    public function scopes(Request $req, Response $res): Response
    {
        return $this->json($res, ['data' => Db::all('SELECT id, name, cidr, enabled, rate_per_sec, authorization_note, authorized_by, authorized_at, last_run_at, last_hosts, created_by, created_at FROM network_scan_scopes WHERE tenant_id = ? ORDER BY name', [$this->tid($req)])]);
    }

    public function saveScope(Request $req, Response $res, array $a = []): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $id = isset($a['id']) ? (int)$a['id'] : null;
        $cur = null;
        if ($id) { $cur = Db::one('SELECT * FROM network_scan_scopes WHERE id = ? AND tenant_id = ?', [$id, $t]); if (!$cur) throw new ApiException(404, 'not_found', 'Unknown scope.'); }
        $name = $this->str($b, 'name', 100, true);
        $cidr = $cur ? $cur['cidr'] : (string)$this->str($b, 'cidr', 18, true);
        if (!$cur && NetworkDiscovery::parseCidr($cidr) === null) throw new ApiException(422, 'validation_failed', 'Use a private network address such as 10.1.2.0/24 (between /20 and /30). Public ranges are never scanned.', ['cidr' => 'invalid']);
        $note = $this->str($b, 'authorization_note', 500, true);
        $rate = max(1, min(100, (int)($b['rate_per_sec'] ?? 20)));
        $enabled = !empty($b['enabled']) ? 1 : 0;
        $actor = $this->actor($req);
        try {
            if ($cur) {
                // Changing the recorded authorization records who changed it and when; the range itself cannot be edited (create a new scope instead).
                $reauth = $note !== $cur['authorization_note'];
                Db::run('UPDATE network_scan_scopes SET name = ?, enabled = ?, rate_per_sec = ?, authorization_note = ?, authorized_by = ?, authorized_at = ? WHERE id = ?',
                    [$name, $enabled, $rate, $note, $reauth ? $actor : $cur['authorized_by'], $reauth ? gmdate('Y-m-d H:i:s') : $cur['authorized_at'], $id]);
            } else {
                Db::run('INSERT INTO network_scan_scopes (tenant_id, name, cidr, enabled, rate_per_sec, authorization_note, authorized_by, authorized_at, created_by) VALUES (?,?,?,?,?,?,?,?,?)',
                    [$t, $name, $cidr, $enabled, $rate, $note, $actor, gmdate('Y-m-d H:i:s'), $actor]);
                $id = (int)Db::insertId();
            }
        } catch (\PDOException $e) {
            if ($e->getCode() === '23000') throw new ApiException(409, 'duplicate', 'That range is already approved.');
            throw $e;
        }
        Audit::log($actor, $cur ? 'network_scope_updated' : 'network_scope_approved', $cidr, ['id' => $id, 'enabled' => $enabled, 'rate_per_sec' => $rate], $t);
        return $this->json($res, ['id' => $id], $cur ? 200 : 201);
    }

    public function deleteScope(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $s = Db::one('SELECT id, cidr FROM network_scan_scopes WHERE id = ? AND tenant_id = ?', [(int)$a['id'], $t]);
        if (!$s) throw new ApiException(404, 'not_found', 'Unknown scope.');
        Db::run('DELETE FROM network_scan_scopes WHERE id = ?', [$s['id']]);
        Audit::log($this->actor($req), 'network_scope_removed', $s['cidr'], null, $t);
        return $this->json($res, ['status' => 'deleted']);
    }

    public function hosts(Request $req, Response $res): Response
    {
        $rows = Db::all('SELECT h.id, h.ip, h.mac, h.hostname, h.asset_id, a.hostname AS asset_name, a.state AS asset_state, a.source AS asset_source, h.open_ports, h.tls, h.first_seen, h.last_seen, s.name AS scope_name
                         FROM network_hosts h LEFT JOIN assets a ON a.id = h.asset_id LEFT JOIN network_scan_scopes s ON s.id = h.scope_id WHERE h.tenant_id = ? ORDER BY INET_ATON(h.ip) LIMIT 5000', [$this->tid($req)]);
        foreach ($rows as &$r) { $r['open_ports'] = json_decode((string)$r['open_ports'], true) ?: []; $r['tls'] = json_decode((string)$r['tls'], true) ?: []; }
        unset($r);
        return $this->json($res, ['data' => $rows]);
    }

    // ---------------- discovery agent ----------------
    /** @return array<string,mixed> the token row; a missing or wrong token counts against the caller's failure budget */
    private function token(Request $req): array
    {
        $ip = (string)$req->getAttribute('client_ip');
        $tok = preg_match('/^Bearer\s+(saip_net_[a-f0-9]{48})$/', $req->getHeaderLine('Authorization'), $m) ? $m[1] : null;
        $row = $tok ? Db::one("SELECT id, tenant_id, name FROM api_tokens WHERE token_hash = ? AND revoked = 0 AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP()) AND scope = 'network.discover'", [hash('sha256', $tok)]) : null;
        if (!$row) {
            RateLimiter::hit('authfail:' . $ip, (int)Config::get('limits.rate_auth_fail_ip', 30));
            throw new ApiException(401, 'unauthorized', 'A valid network discovery token is required.');
        }
        RateLimiter::hit('nettoken:' . $row['id'], 600);
        Db::run('UPDATE api_tokens SET last_used_at = UTC_TIMESTAMP() WHERE id = ?', [$row['id']]);
        return $row;
    }

    public function agentScopes(Request $req, Response $res): Response
    {
        $row = $this->token($req);
        return $this->json($res, ['data' => Db::all('SELECT id, name, cidr, rate_per_sec FROM network_scan_scopes WHERE tenant_id = ? AND enabled = 1 ORDER BY id', [$row['tenant_id']])]);
    }

    public function agentResults(Request $req, Response $res): Response
    {
        $row = $this->token($req); $t = (int)$row['tenant_id']; $b = $this->body($req);
        $scope = Db::one('SELECT id, cidr FROM network_scan_scopes WHERE id = ? AND tenant_id = ? AND enabled = 1', [(int)($b['scope_id'] ?? 0), $t]);
        if (!$scope) throw new ApiException(404, 'no_scope', 'That range is not approved for scanning.');
        $r = NetworkDiscovery::ingest($t, $scope, is_array($b['hosts'] ?? null) ? $b['hosts'] : []);
        Audit::log('token:' . $row['name'], 'network_scan_results', $scope['cidr'], $r, $t);
        return $this->json($res, ['status' => 'ok'] + $r);
    }
}
