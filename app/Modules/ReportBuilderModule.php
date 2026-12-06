<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, Audit, Db, Reports, ReportBuilder, Xlsx};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Slim\Routing\RouteCollectorProxy as Group;

/** Saved report definitions and the board of pinned tiles. A saved report runs the same catalogue rows as Reports, so a role that may not run the base report cannot see it, run it or see a tile built on it. */
final class ReportBuilderModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->get('/builder', [self::class, 'overview'])->add(new Need('reports.read'));
        $g->post('/builder/reports', [self::class, 'save'])->add(new Need('reports.write'));
        $g->post('/builder/reports/{id:\d+}', [self::class, 'save'])->add(new Need('reports.write'));
        $g->post('/builder/reports/{id:\d+}/delete', [self::class, 'delete'])->add(new Need('reports.write'));
        $g->get('/builder/reports/{id:\d+}/run', [self::class, 'run'])->add(new Need('reports.read'));
        $g->get('/builder/board', [self::class, 'board'])->add(new Need('reports.read'));
        $g->post('/builder/tiles', [self::class, 'pin'])->add(new Need('reports.write'));
        $g->post('/builder/tiles/{id:\d+}/delete', [self::class, 'unpin'])->add(new Need('reports.write'));
        $g->post('/builder/tiles/{id:\d+}/move', [self::class, 'move'])->add(new Need('reports.write'));
    }

    private function role(Request $req): string { return (string)$this->user($req)['role']; }

    private function def(int $id, int $t, Request $req): array
    {
        $d = Db::one('SELECT * FROM saved_reports WHERE id = ? AND tenant_id = ?', [$id, $t]) ?? throw new ApiException(404, 'not_found', 'Not found.');
        if (!ReportBuilder::allowed($this->role($req), $d['base'])) throw new ApiException(403, 'forbidden', 'Your role may not run the report this is built on.');
        return $d;
    }

    public function overview(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $role = $this->role($req); $cat = Reports::catalog(); $base = [];
        foreach ($cat as $k => [$title, $desc, $cols]) if (ReportBuilder::allowed($role, $k)) $base[] = ['name' => $k, 'title' => $title, 'columns' => $cols];
        $rows = array_values(array_filter(Db::all('SELECT * FROM saved_reports WHERE tenant_id = ? ORDER BY name', [$t]), fn ($r) => ReportBuilder::allowed($role, $r['base'])));
        foreach ($rows as &$r) { $r['columns'] = json_decode($r['columns'], true) ?: []; $r['filters'] = json_decode($r['filters'], true) ?: []; $r['base_title'] = $cat[$r['base']][0] ?? $r['base']; $r['pinned'] = (int)Db::val('SELECT COUNT(*) FROM board_tiles WHERE report_id = ?', [$r['id']]); }
        return $this->json($res, ['reports' => $rows, 'bases' => $base, 'ops' => ReportBuilder::OPS]);
    }

    public function save(Request $req, Response $res, array $a = []): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $id = (int)($a['id'] ?? 0);
        $name = $this->str($b, 'name', 100) ?? throw new ApiException(422, 'invalid', 'A saved report needs a name.');
        $c = ReportBuilder::clean($b);
        if (!ReportBuilder::allowed($this->role($req), $c['base'])) throw new ApiException(403, 'forbidden', 'Your role may not run that report.');
        $vals = [$name, $c['base'], json_encode($c['columns']), json_encode($c['filters']), $c['sort_col'], $c['sort_dir'], $c['row_limit'], $c['days']];
        if ($id) {
            $this->def($id, $t, $req);
            Db::run('UPDATE saved_reports SET name=?, base=?, columns=?, filters=?, sort_col=?, sort_dir=?, row_limit=?, days=? WHERE id=?', [...$vals, $id]);
        } else {
            Db::run('INSERT INTO saved_reports (name, base, columns, filters, sort_col, sort_dir, row_limit, days, tenant_id, created_by) VALUES (?,?,?,?,?,?,?,?,?,?)', [...$vals, $t, $this->actor($req)]);
            $id = Db::insertId();
        }
        Audit::log($this->actor($req), 'report.save', (string)$id, "$name on {$c['base']}", $t);
        return $this->json($res, ['ok' => true, 'id' => $id]);
    }

    public function delete(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $d = $this->def((int)$a['id'], $t, $req);
        Db::run('DELETE FROM saved_reports WHERE id = ?', [$d['id']]);
        Audit::log($this->actor($req), 'report.delete', (string)$d['id'], $d['name'], $t);
        return $this->json($res, ['ok' => true]);
    }

    public function run(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $d = $this->def((int)$a['id'], $t, $req);
        $format = (string)$this->q($req, 'format', 'json');
        if (!in_array($format, ['json', 'csv', 'xlsx'], true)) throw new ApiException(422, 'validation_failed', 'format must be json, csv or xlsx.');
        $r = ReportBuilder::run($d, $t);
        if ($format === 'json') return $this->json($res, $r + ['id' => (int)$d['id'], 'base' => $d['base'], 'days' => (int)$d['days']]);
        $table = array_map(static fn (array $row) => array_map(static fn ($k) => $row[$k] ?? null, array_keys($r['columns'])), $r['rows']);
        Audit::log($this->actor($req), 'report_export', 'saved:' . $d['id'], ['format' => $format, 'rows' => count($table)], $t);
        $file = 'report-' . $d['id'] . '-' . gmdate('Ymd');
        if ($format === 'xlsx') return $this->raw($res, Xlsx::build($d['name'], array_values($r['columns']), $table), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', "$file.xlsx");
        return $this->raw($res, $this->csv(array_values($r['columns']), $table), 'text/csv; charset=utf-8', "$file.csv");
    }

    public function board(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $role = $this->role($req); $cat = Reports::catalog(); $out = [];
        foreach (Db::all('SELECT b.*, r.name AS report_name, r.base, r.columns, r.filters, r.sort_col, r.sort_dir, r.days FROM board_tiles b JOIN saved_reports r ON r.id = b.report_id WHERE b.tenant_id = ? ORDER BY b.position, b.id', [$t]) as $x) {
            $tile = ['id' => (int)$x['id'], 'report_id' => (int)$x['report_id'], 'title' => $x['title'], 'kind' => $x['kind'], 'col' => $x['col'], 'report_name' => $x['report_name']];
            if (!ReportBuilder::allowed($role, $x['base'])) { $out[] = $tile + ['restricted' => true]; continue; }
            $def = ['name' => $x['report_name'], 'base' => $x['base'], 'filters' => json_decode($x['filters'], true) ?: [], 'sort_col' => $x['sort_col'], 'sort_dir' => $x['sort_dir'], 'days' => (int)$x['days']];
            $out[] = $tile + ['restricted' => false, 'unit' => $x['col'] ? ($cat[$x['base']][2][$x['col']] ?? $x['col']) : null] + ReportBuilder::tile($x, $def, $t);
        }
        return $this->json($res, ['tiles' => $out]);
    }

    public function pin(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $d = $this->def((int)($b['report_id'] ?? 0), $t, $req);
        $kind = (string)($b['kind'] ?? 'count'); if (!in_array($kind, ['count', 'sum', 'table'], true)) throw new ApiException(422, 'invalid', 'Choose a tile type.');
        $col = $this->str($b, 'col', 60);
        if ($kind === 'sum') { if ($col === null || !isset(Reports::catalog()[$d['base']][2][$col])) throw new ApiException(422, 'invalid', 'Choose the column to add up.'); } else $col = null;
        $title = $this->str($b, 'title', 100) ?? $d['name'];
        if ((int)Db::val('SELECT COUNT(*) FROM board_tiles WHERE tenant_id = ?', [$t]) >= 24) throw new ApiException(422, 'invalid', 'The board holds up to 24 tiles.');
        Db::run('INSERT INTO board_tiles (tenant_id, report_id, title, kind, col, position, created_by) VALUES (?,?,?,?,?,?,?)', [$t, $d['id'], $title, $kind, $col, (int)Db::val('SELECT COALESCE(MAX(position),0)+1 FROM board_tiles WHERE tenant_id = ?', [$t]), $this->actor($req)]);
        $id = Db::insertId(); Audit::log($this->actor($req), 'report.pin', (string)$id, $title, $t);
        return $this->json($res, ['ok' => true, 'id' => $id]);
    }

    private function tile(int $id, int $t): array { return Db::one('SELECT * FROM board_tiles WHERE id = ? AND tenant_id = ?', [$id, $t]) ?? throw new ApiException(404, 'not_found', 'Not found.'); }

    public function unpin(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $x = $this->tile((int)$a['id'], $t);
        Db::run('DELETE FROM board_tiles WHERE id = ?', [$x['id']]); Audit::log($this->actor($req), 'report.unpin', (string)$x['id'], $x['title'], $t);
        return $this->json($res, ['ok' => true]);
    }

    public function move(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $x = $this->tile((int)$a['id'], $t); $up = ($this->body($req)['dir'] ?? '') === 'up';
        $ids = array_map('intval', array_column(Db::all('SELECT id FROM board_tiles WHERE tenant_id = ? ORDER BY position, id', [$t]), 'id'));
        $i = array_search((int)$x['id'], $ids, true); $j = $up ? $i - 1 : $i + 1;
        if (isset($ids[$j])) { [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]]; foreach ($ids as $n => $id) Db::run('UPDATE board_tiles SET position = ? WHERE id = ?', [$n + 1, $id]); }
        return $this->json($res, ['ok' => true]);
    }
}
