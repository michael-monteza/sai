<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\SecurityPosture;
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Slim\Routing\RouteCollectorProxy as Group;

/** Fleet security pages: posture (TPM, Secure Boot, firewall, antivirus, BitLocker) and patches. Read-only. The report-backed security pages (certificates, ports, services, administrators) keep their own permissions. */
final class SecurityModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->get('/security/posture', [self::class, 'posture'])->add(new Need('security.read'));
        $g->get('/security/patches', [self::class, 'patches'])->add(new Need('security.read'));
    }

    public function posture(Request $req, Response $res): Response { return $this->json($res, SecurityPosture::posture($this->tid($req)) + ['stale_days' => SecurityPosture::STALE_PATCH_DAYS]); }

    public function patches(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $p = SecurityPosture::posture($t);
        return $this->json($res, ['hotfixes' => SecurityPosture::hotfixes($t), 'devices' => array_map(static fn ($r) => ['id' => $r['id'], 'hostname' => $r['hostname'], 'os' => $r['os'], 'patches' => $r['patches'], 'last_patch' => $r['last_patch'], 'patch_days' => $r['patch_days']], $p['rows']), 'stale_days' => SecurityPosture::STALE_PATCH_DAYS]);
    }
}
