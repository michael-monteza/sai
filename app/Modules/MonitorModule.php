<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, AssetTypes, Audit, Db, Monitor};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Slim\Routing\RouteCollectorProxy as Group;

/** Health rules and alerts. Rules watch scan and discovery data; evaluation never changes assets. Scoped to the signed-in company. */
final class MonitorModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->get('/monitor', [self::class, 'overview'])->add(new Need('assets.read'));
        $g->post('/monitor/rules', [self::class, 'save'])->add(new Need('assets.write'));
        $g->post('/monitor/rules/{id:\d+}', [self::class, 'save'])->add(new Need('assets.write'));
        $g->post('/monitor/rules/{id:\d+}/delete', [self::class, 'delete'])->add(new Need('assets.write'));
        $g->post('/monitor/defaults', [self::class, 'defaults'])->add(new Need('assets.write'));
        $g->post('/monitor/run', [self::class, 'run'])->add(new Need('assets.write'));
        $g->post('/monitor/alerts/{id:\d+}/acknowledge', [self::class, 'acknowledge'])->add(new Need('assets.write'));
        $g->post('/monitor/alerts/{id:\d+}/resolve', [self::class, 'resolve'])->add(new Need('assets.write'));
    }

    public function overview(Request $req, Response $res): Response
    {
        $t = $this->tid($req);
        $rules = Db::all('SELECT r.*, (SELECT COUNT(*) FROM monitor_alerts a WHERE a.rule_id = r.id AND a.status <> \'resolved\') AS open_alerts FROM monitor_rules r WHERE r.tenant_id = ? ORDER BY r.name', [$t]);
        $alerts = Db::all("SELECT * FROM monitor_alerts WHERE tenant_id = ? AND (status <> 'resolved' OR resolved_at > UTC_TIMESTAMP() - INTERVAL 14 DAY) ORDER BY status = 'resolved', FIELD(severity,'critical','warning','info'), last_seen DESC LIMIT 500", [$t]);
        $meta = []; foreach (Monitor::METRICS as $k => $m) $meta[] = ['key' => $k, 'label' => $m[0], 'unit' => $m[1], 'help' => $m[2]];
        return $this->json($res, ['rules' => $rules, 'alerts' => $alerts, 'metrics' => $meta, 'types' => array_values(array_map(static fn ($k) => ['type_key' => $k, 'label' => AssetTypes::label($k)], array_keys(array_merge(...array_column(AssetTypes::config(), 'types'))))), 'open' => Monitor::openCount($t)]);
    }

    public function save(Request $req, Response $res, array $a = []): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $id = (int)($a['id'] ?? 0);
        $name = $this->str($b, 'name', 100) ?? throw new ApiException(422, 'invalid', 'A rule needs a name.');
        $metric = (string)($b['metric'] ?? ''); if (!isset(Monitor::METRICS[$metric])) throw new ApiException(422, 'invalid', 'Choose what the rule watches.');
        $th = (int)($b['threshold'] ?? -1); $max = ['silent_hours' => 8760, 'disk_free_percent' => 99, 'subnet_used_percent' => 100, 'scan_failed' => 50][$metric];
        if ($th < 1 || $th > $max) throw new ApiException(422, 'invalid', "The threshold must be between 1 and $max.");
        $sev = (string)($b['severity'] ?? 'warning'); if (!isset(Monitor::SEVERITY[$sev])) throw new ApiException(422, 'invalid', 'Choose a severity.');
        $tk = $this->str($b, 'type_key', 40);
        if ($tk !== null && $metric === 'subnet_used_percent') $tk = null;
        if ($tk !== null && AssetTypes::info($tk) === null) throw new ApiException(422, 'invalid', 'Unknown asset type.');
        $en = array_key_exists('enabled', $b) ? (int)(bool)$b['enabled'] : 1;
        if ($id) {
            if (!Db::val('SELECT 1 FROM monitor_rules WHERE id = ? AND tenant_id = ?', [$id, $t])) throw new ApiException(404, 'not_found', 'Not found.');
            Db::run('UPDATE monitor_rules SET name=?, metric=?, threshold=?, type_key=?, severity=?, enabled=? WHERE id=?', [$name, $metric, $th, $tk, $sev, $en, $id]);
        } else {
            Db::run('INSERT INTO monitor_rules (tenant_id, name, metric, threshold, type_key, severity, enabled, created_by) VALUES (?,?,?,?,?,?,?,?)', [$t, $name, $metric, $th, $tk, $sev, $en, $this->actor($req)]);
            $id = Db::insertId();
        }
        Audit::log($this->actor($req), 'monitor.rule.save', (string)$id, "$name ($metric $th)", $t);
        return $this->json($res, ['ok' => true, 'id' => $id]);
    }

    public function delete(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $id = (int)$a['id'];
        $r = Db::one('SELECT name FROM monitor_rules WHERE id = ? AND tenant_id = ?', [$id, $t]) ?? throw new ApiException(404, 'not_found', 'Not found.');
        Db::run('DELETE FROM monitor_rules WHERE id = ?', [$id]);
        Db::run("UPDATE monitor_alerts SET status = 'resolved', resolved_at = UTC_TIMESTAMP() WHERE tenant_id = ? AND rule_id IS NULL AND status <> 'resolved'", [$t]);
        Audit::log($this->actor($req), 'monitor.rule.delete', (string)$id, $r['name'], $t);
        return $this->json($res, ['ok' => true]);
    }

    public function defaults(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $n = 0;
        foreach (Monitor::defaults() as [$name, $metric, $th, $sev]) {
            if (Db::val('SELECT 1 FROM monitor_rules WHERE tenant_id = ? AND metric = ?', [$t, $metric])) continue;
            Db::run('INSERT INTO monitor_rules (tenant_id, name, metric, threshold, severity, created_by) VALUES (?,?,?,?,?,?)', [$t, $name, $metric, $th, $sev, $this->actor($req)]); $n++;
        }
        Audit::log($this->actor($req), 'monitor.rule.defaults', '', "$n suggested rule(s) created", $t);
        return $this->json($res, ['ok' => true, 'created' => $n]);
    }

    public function run(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $r = Monitor::evaluate($t);
        Audit::log($this->actor($req), 'monitor.run', '', "opened {$r['opened']}, resolved {$r['resolved']}", $t);
        return $this->json($res, ['ok' => true] + $r);
    }

    private function change(Request $req, Response $res, array $a, string $to, string $action): Response
    {
        $t = $this->tid($req); $id = (int)$a['id'];
        $al = Db::one('SELECT id, status, subject_label, rule_name FROM monitor_alerts WHERE id = ? AND tenant_id = ?', [$id, $t]) ?? throw new ApiException(404, 'not_found', 'Not found.');
        if ($al['status'] === 'resolved') throw new ApiException(409, 'conflict', 'This alert is already resolved.');
        if ($to === 'acknowledged') Db::run("UPDATE monitor_alerts SET status = 'acknowledged', acknowledged_by = ?, acknowledged_at = UTC_TIMESTAMP() WHERE id = ?", [$this->actor($req), $id]);
        else Db::run("UPDATE monitor_alerts SET status = 'resolved', resolved_at = UTC_TIMESTAMP() WHERE id = ?", [$id]);
        Audit::log($this->actor($req), $action, (string)$id, $al['rule_name'] . ': ' . $al['subject_label'], $t);
        return $this->json($res, ['ok' => true]);
    }

    public function acknowledge(Request $req, Response $res, array $a): Response { return $this->change($req, $res, $a, 'acknowledged', 'monitor.alert.acknowledge'); }
    public function resolve(Request $req, Response $res, array $a): Response { return $this->change($req, $res, $a, 'resolved', 'monitor.alert.resolve'); }
}
