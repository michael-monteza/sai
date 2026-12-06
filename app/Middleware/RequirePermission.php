<?php
declare(strict_types=1);

namespace Saip\Middleware;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Psr\Http\Server\{MiddlewareInterface, RequestHandlerInterface as Handler};
use Saip\{ApiException, Audit, Licensing};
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
        return $next->handle($req);
    }
}
