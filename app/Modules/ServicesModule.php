<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, Audit, Db, ServiceDiscovery};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Slim\Routing\RouteCollectorProxy as Group;

/** Services discovery: suggestions of services running on devices (from scans), decided by a person; the rule library; the opt-in roles collection switch. */
final class ServicesModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->get('/services/suggestions', [self::class, 'suggestions'])->add(new Need('services.read'));
        $g->post('/services/suggestions/bulk', [self::class, 'bulk'])->add(new Need('services.write'));
        $g->post('/services/detect', [self::class, 'detect'])->add(new Need('services.write'));
        $g->get('/services/rules', [self::class, 'rules'])->add(new Need('services.read'));
        $g->get('/services/setting', [self::class, 'setting'])->add(new Need('services.read'));
        $g->post('/services/setting', [self::class, 'saveSetting'])->add(new Need('services.write'));
    }

    /** GET services/suggestions?status=new|accepted|dismissed|all */
    public function suggestions(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $st = (string)$this->q($req, 'status', 'all');
        $where = in_array($st, ['new', 'accepted', 'dismissed'], true) ? ' AND s.status = ' . Db::pdo()->quote($st) : '';
        $rows = Db::all("SELECT s.id, s.asset_id, a.hostname, a.type_key, s.rule_key, s.confidence, s.evidence, s.status, s.active, s.first_seen, s.last_seen, s.decided_by, s.decided_at
                         FROM service_suggestions s JOIN assets a ON a.id = s.asset_id WHERE s.tenant_id = ? AND a.state <> 'ignored'$where ORDER BY s.status = 'new' DESC, FIELD(s.confidence,'high','medium','low'), a.hostname", [$t]);
        $rules = ServiceDiscovery::rules();
        foreach ($rows as &$r) { $r['label'] = $rules[$r['rule_key']][0] ?? $r['rule_key']; $r['category'] = $rules[$r['rule_key']][1] ?? ''; }
        unset($r);
        $sum = Db::one("SELECT SUM(status = 'new') new_count, SUM(status = 'accepted') accepted, SUM(status = 'dismissed') dismissed FROM service_suggestions WHERE tenant_id = ?", [$t]) ?? [];
        return $this->json($res, ['data' => $rows, 'summary' => array_map('intval', $sum + ['new_count' => 0, 'accepted' => 0, 'dismissed' => 0])]);
    }

    /** POST services/suggestions/bulk {ids, action: accept|dismiss|reopen} */
    public function bulk(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $ids = $this->ids($b);
        $to = ['accept' => 'accepted', 'dismiss' => 'dismissed', 'reopen' => 'new'][(string)($b['action'] ?? '')] ?? null;
        if (!$to) throw new ApiException(422, 'validation_failed', 'Action must be accept, dismiss or reopen.', ['action' => 'invalid']);
        if (!Db::val('SELECT 1 FROM service_suggestions WHERE tenant_id = ? AND id IN (' . $this->in($ids) . ')', array_merge([$t], $ids))) throw new ApiException(404, 'not_found', 'No matching suggestions.');
        Db::run('UPDATE service_suggestions SET status = ?, decided_by = ?, decided_at = UTC_TIMESTAMP() WHERE tenant_id = ? AND id IN (' . $this->in($ids) . ')', array_merge([$to, $to === 'new' ? null : $this->actor($req), $t], $ids));
        Audit::log($this->actor($req), 'service_suggestions_' . $to, null, ['count' => count($ids)], $t);
        return $this->json($res, ['changed' => count($ids), 'status' => $to]);
    }

    public function detect(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $r = ServiceDiscovery::run($t);
        Audit::log($this->actor($req), 'services_detected', null, $r, $t);
        return $this->json($res, $r);
    }

    public function rules(Request $req, Response $res): Response
    {
        $out = [];
        foreach (ServiceDiscovery::rules() as $k => [$label, $cat, $signals]) $out[] = ['key' => $k, 'label' => $label, 'category' => $cat, 'signals' => array_map(static fn ($s) => $s[0] . ': ' . $s[1] . (isset($s[2]) ? ' (' . $s[2] . ')' : ''), $signals)];
        return $this->json($res, ['data' => $out]);
    }

    public function setting(Request $req, Response $res): Response
    {
        return $this->json($res, ['data' => ['roles_enabled' => (int)Db::val('SELECT roles_enabled FROM tenants WHERE id = ?', [$this->tid($req)]) === 1]]);
    }

    /** Turning role collection off deletes the stored roles, shares and zones of the company: off means gone, not hidden. */
    public function saveSetting(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $on = !empty($this->body($req)['roles_enabled']);
        Db::run('UPDATE tenants SET roles_enabled = ? WHERE id = ?', [$on ? 1 : 0, $t]);
        $removed = 0;
        if (!$on) { $removed = (int)Db::val('SELECT COUNT(*) FROM asset_roles WHERE tenant_id = ?', [$t]); Db::run('DELETE FROM asset_roles WHERE tenant_id = ?', [$t]); ServiceDiscovery::run($t); }
        Audit::log($this->actor($req), $on ? 'service_roles_enabled' : 'service_roles_disabled', null, ['removed' => $removed], $t);
        return $this->json($res, ['data' => ['roles_enabled' => $on, 'removed' => $removed]]);
    }
}
