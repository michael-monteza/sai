<?php
declare(strict_types=1);

namespace Saip;

use Saip\Middleware\{CollectorAuth, RequirePermission};

/**
 * Reads the real Slim application and lists every route with its guard, permission and owning licence module (config/modules.php).
 * Used by tools/route-inventory.php (the reviewed inventory) and by the test suite (isolation and licence-gating sweeps), so a new route is picked up automatically.
 */
final class RouteInventory
{
    /** Console routes reviewed as "any signed-in user, no permission". */
    public const OPEN_CONSOLE = ['GET /me', 'POST /me/password', 'GET /me/security', 'POST /me/mfa/setup', 'POST /me/mfa/enable', 'POST /me/mfa/disable', 'POST /me/sessions/{id:\d+}/revoke', 'POST /me/sessions/revoke-others'];
    /** Routes with no session or key guard that are reviewed: sign-in pages and endpoints that authenticate inside the handler with an enrollment key or scoped token. */
    public const OPEN_PUBLIC = ['/', '/index.php', '/login', '/login.php', '/logout', '/auth/google', '/auth/google/callback', '/collector/register', '/inventory/upload', '/network/results', '/network/scopes', '/siem/events', '/siem/usage'];
    /** Permission areas that belong to no licensable module on purpose. */

    /** @return list<string> permissions guarding the route, '@collector' for a collector key */
    private static function guards(object $route): array
    {
        $rm = new \ReflectionProperty(\Slim\Routing\Route::class, 'middlewareDispatcher'); $rm->setAccessible(true);
        $rt = new \ReflectionProperty(\Slim\MiddlewareDispatcher::class, 'tip'); $rt->setAccessible(true);
        $h = $rt->getValue($rm->getValue($route)); $out = [];
        for ($i = 0; $i < 50 && is_object($h); $i++) {
            $r = new \ReflectionObject($h);
            if (!$r->hasProperty('middleware')) break;
            $p = $r->getProperty('middleware'); $p->setAccessible(true); $mw = $p->getValue($h);
            if ($mw instanceof RequirePermission) { $pp = new \ReflectionProperty(RequirePermission::class, 'permission'); $pp->setAccessible(true); $out[] = $pp->getValue($mw); }
            elseif ($mw instanceof CollectorAuth) $out[] = '@collector';
            $n = $r->getProperty('next'); $n->setAccessible(true); $h = $n->getValue($h);
        }
        return $out;
    }

    /** @return list<array{method:string,pattern:string,short:string,owner:string,perm:string,kind:string,mods:list<string>}> sorted by handler and route */
    public static function all(): array
    {
        $_SERVER['SCRIPT_NAME'] = $_SERVER['SCRIPT_NAME'] ?? '/index.php';
        $app = Kernel::create(); $rows = [];
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            $pattern = preg_replace('#^.*?(/api/v1)#', '$1', $route->getPattern()) ?? $route->getPattern();
            $call = $route->getCallable();
            $perm = ''; $kind = 'public';
            foreach (self::guards($route) as $x) { if ($x === '@collector') $kind = 'collector key'; else { $perm = $x; $kind = 'permission'; } }
            $console = str_contains($pattern, '/api/v1/console');
            if ($kind === 'public' && $console) $kind = 'session only';
            $rows[] = ['method' => implode(',', $route->getMethods()), 'pattern' => $pattern, 'short' => (string)preg_replace('#^/api/v1(/console)?#', '', $pattern),
                'owner' => is_array($call) ? (new \ReflectionClass($call[0]))->getShortName() : 'closure', 'perm' => $perm, 'kind' => $kind, 'console' => $console,
                'mods' => $perm !== '' ? Licensing::modulesFor($perm) : []];
        }
        usort($rows, static fn ($a, $b) => [$a['owner'], $a['pattern'], $a['method']] <=> [$b['owner'], $b['pattern'], $b['method']]);
        return $rows;
    }

    /** @return list<string> problems: unreviewed open routes, and permission areas that belong to no module and are not core */
    public static function problems(array $rows): array
    {
        $bad = [];
        foreach ($rows as $r) {
            $key = $r['method'] . ' ' . $r['short'];
            if ($r['kind'] === 'session only' && !in_array($key, self::OPEN_CONSOLE, true)) $bad[] = "console route without a permission: $key ({$r['owner']})";
            if ($r['kind'] === 'public' && !in_array($r['short'], self::OPEN_PUBLIC, true)) $bad[] = "unreviewed public route: $key ({$r['owner']})";
            if ($r['perm'] !== '' && !$r['mods'] && !Licensing::isCore($r['perm'])) $bad[] = "permission '{$r['perm']}' belongs to no module and is not core: $key";
        }
        return array_values(array_unique($bad));
    }
}
