<?php
declare(strict_types=1);

namespace Saip\Middleware;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Psr\Http\Server\{MiddlewareInterface, RequestHandlerInterface as Handler};
use Saip\{ApiException, Audit, Db, Licence, Licensing};
use Slim\Routing\RouteContext;
use Saip\Security\Rbac;

/** Route guard (deny by default): `->add(new RequirePermission('registry.write'))`. Denials are audited. */
final class RequirePermission implements MiddlewareInterface
{
    public function __construct(private readonly string $permission) {}

    public function process(Request $req, Handler $next): Response
    {
        $u = $req->getAttribute('user');
        if (!$u || !Rbac::can($u['role'], $this->permission)) {
            if ($u) Audit::log($u['username'], 'access_denied', $req->getMethod() . ' ' . $req->getUri()->getPath(), ['permission' => $this->permission, 'role' => $u['role']], $u['tenant_id'] !== null ? (int)$u['tenant_id'] : null);
            throw new ApiException(403, 'forbidden', 'Your role does not permit this action.');
        }
        if (!Licensing::allows(Licensing::tenantOf($u), $this->permission)) {
            Audit::log($u['username'], 'module_not_licensed', $req->getMethod() . ' ' . $req->getUri()->getPath(), ['permission' => $this->permission], Licensing::tenantOf($u));
            throw new ApiException(403, 'module_not_licensed', 'This module is not licensed for this company.');
        }
        $t = Licensing::tenantOf($u);
        if ($t && Licensing::modulesFor($this->permission)) {
            $path = $req->getUri()->getPath();
            if (!in_array($req->getMethod(), ['GET', 'HEAD'], true) && Licence::readOnly($t)) throw new ApiException(403, 'licence_read_only', 'The licence has expired. Data stays readable and exportable; renew the licence to make changes.');
            if ($ft = Licensing::featureForPath($path)) if (!Licensing::feature($t, $ft[0], $ft[1])) throw new ApiException(403, 'feature_not_licensed', 'This part of the module is not in the licence.');
            $args = RouteContext::fromRequest($req)->getRoute()?->getArguments() ?? [];
            if (str_starts_with($this->permission, 'assets.') && isset($args['id']) && preg_match('#/assets/\{id#', (string)RouteContext::fromRequest($req)->getRoute()?->getPattern())) {
                $st = Db::val('SELECT state FROM assets WHERE id = ? AND tenant_id = ?', [(int)$args['id'], $t]);
                if ($st !== null && !Licensing::stateAllowed($t, (string)$st)) throw new ApiException(403, 'module_not_licensed', 'This module is not licensed for this company.');
            }
        }
        return $next->handle($req);
    }
}
