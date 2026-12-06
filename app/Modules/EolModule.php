<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, Audit, Db, Eol};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Slim\Routing\RouteCollectorProxy as Group;

/** Warranty & end-of-life: tiles, the lists behind them, and the company's own end-of-support reference dates. */
final class EolModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->get('/eol', [self::class, 'overview'])->add(new Need('assets.read'));
        $g->get('/eol/entries', [self::class, 'entries'])->add(new Need('assets.read'));
        $g->post('/eol/entries', [self::class, 'create'])->add(new Need('assets.write'));
        $g->post('/eol/entries/{id:\d+}/delete', [self::class, 'delete'])->add(new Need('assets.write'));
    }

    public function overview(Request $req, Response $res): Response
    {
        $o = Eol::overview($this->tid($req));
        $cap = static fn (array $rows) => array_slice(array_values(array_filter($rows, static fn ($r) => $r['days_left'] <= 365)), 0, 1000);   // past and the coming year
        return $this->json($res, ['summary' => Eol::summary($o), 'warranty' => $cap($o['warranty']), 'device' => $cap($o['device']), 'os' => $cap($o['os']), 'software' => $cap($o['software'])]);
    }

    public function entries(Request $req, Response $res): Response
    {
        return $this->json($res, ['data' => Eol::entries($this->tid($req))]);
    }

    public function create(Request $req, Response $res): Response
    {
        $t = $this->tid($req); [$kind, $pat, $label, $date] = Eol::checkEntry($this->body($req));
        if ((int)Db::val('SELECT COUNT(*) FROM eol_entries WHERE tenant_id = ?', [$t]) >= 300) throw new ApiException(409, 'limit', 'At most 300 own entries.');
        Db::run('INSERT INTO eol_entries (tenant_id, kind, pattern, label, eol_date, created_by) VALUES (?,?,?,?,?,?)', [$t, $kind, $pat, $label, $date, $this->actor($req)]);
        $id = (int)Db::insertId();
        Audit::log($this->actor($req), 'eol_entry_created', $label, ['kind' => $kind, 'date' => $date], $t);
        return $this->json($res, ['id' => $id], 201);
    }

    public function delete(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $r = Db::one('SELECT label FROM eol_entries WHERE id = ? AND tenant_id = ?', [(int)$a['id'], $t]) ?? throw new ApiException(404, 'not_found', 'Unknown entry.');
        Db::run('DELETE FROM eol_entries WHERE id = ? AND tenant_id = ?', [(int)$a['id'], $t]);
        Audit::log($this->actor($req), 'eol_entry_deleted', $r['label'], null, $t);
        return $this->json($res, ['deleted' => 1]);
    }
}
