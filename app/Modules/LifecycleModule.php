<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, Db, Lifecycle, LifecyclePdf};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Saip\Security\Rbac;
use Slim\Routing\RouteCollectorProxy as Group;

/** Lifecycle documents for assets: issue, list, view, download as PDF, cancel. Scoped to the signed-in company. */
final class LifecycleModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->get('/assets/lifecycle', [self::class, 'list'])->add(new Need('assets.read'));
        $g->post('/assets/lifecycle', [self::class, 'issue'])->add(new Need('assets.lifecycle'));
        $g->get('/assets/lifecycle/{id:\d+}', [self::class, 'show'])->add(new Need('assets.read'));
        $g->get('/assets/lifecycle/{id:\d+}/pdf', [self::class, 'pdf'])->add(new Need('assets.read'));
        $g->post('/assets/lifecycle/{id:\d+}/cancel', [self::class, 'cancel'])->add(new Need('assets.lifecycle'));
    }

    private function pii(Request $req): bool { return Rbac::can((string)$this->user($req)['role'], 'assets.pii.read'); }

    public function list(Request $req, Response $res): Response
    {
        $asset = (int)$this->q($req, 'asset_id', 0);
        $type = $this->q($req, 'type');
        return $this->json($res, ['data' => Lifecycle::listing($this->tid($req), $this->pii($req), $asset ?: null, is_string($type) ? $type : null),
            'types' => array_map(static fn ($t) => $t[1], Lifecycle::TYPES), 'statuses' => Lifecycle::STATUSES]);
    }

    public function issue(Request $req, Response $res): Response
    {
        $r = Lifecycle::issue($this->tid($req), $this->actor($req), $this->pii($req), $this->body($req));
        return $this->json($res, ['data' => $r], 201);
    }

    public function show(Request $req, Response $res, array $a): Response
    {
        $d = Lifecycle::find($this->tid($req), (int)$a['id'], $this->pii($req));
        if (!$d) throw new ApiException(404, 'not_found', 'Unknown document.');
        return $this->json($res, ['data' => $d]);
    }

    public function pdf(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req);
        $d = Lifecycle::find($t, (int)$a['id'], $this->pii($req));
        if (!$d) throw new ApiException(404, 'not_found', 'Unknown document.');
        $company = (string)Db::val('SELECT name FROM tenants WHERE id = ?', [$t]);
        return $this->raw($res, LifecyclePdf::render($d, $company), 'application/pdf', $d['document_number'] . '.pdf');
    }

    public function cancel(Request $req, Response $res, array $a): Response
    {
        $b = $this->body($req);
        Lifecycle::cancel($this->tid($req), (int)$a['id'], $this->actor($req), (string)($b['reason'] ?? ''));
        return $this->json($res, ['status' => 'ok']);
    }
}
