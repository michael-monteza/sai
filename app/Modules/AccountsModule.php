<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, Audit, Db};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Slim\Routing\RouteCollectorProxy as Group;

/**
 * Local accounts per device. Opt-in per company and administrator-only (assets.identity.read).
 * Account names are personal data: reading them is written to the audit trail; passwords and hashes are never collected.
 */
final class AccountsModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->get('/assets/accounts/setting', [self::class, 'setting'])->add(new Need('assets.identity.read'));
        $g->post('/assets/accounts/setting', [self::class, 'saveSetting'])->add(new Need('assets.identity.read'));
        $g->get('/assets/{id:\d+}/accounts', [self::class, 'accounts'])->add(new Need('assets.identity.read'));
    }

    public function setting(Request $req, Response $res): Response
    {
        return $this->json($res, ['data' => ['enabled' => (int)Db::val('SELECT accounts_enabled FROM tenants WHERE id = ?', [$this->tid($req)]) === 1]]);
    }

    /** Turning collection off also deletes the stored accounts of the company: switching it off means they are gone, not hidden. */
    public function saveSetting(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $on = !empty($this->body($req)['enabled']);
        Db::run('UPDATE tenants SET accounts_enabled = ? WHERE id = ?', [$on ? 1 : 0, $t]);
        $removed = 0;
        if (!$on) { $removed = (int)Db::val('SELECT COUNT(*) FROM asset_accounts WHERE tenant_id = ?', [$t]); Db::run('DELETE FROM asset_accounts WHERE tenant_id = ?', [$t]); }
        Audit::log($this->actor($req), $on ? 'asset_accounts_enabled' : 'asset_accounts_disabled', null, ['removed' => $removed], $t);
        return $this->json($res, ['data' => ['enabled' => $on, 'removed' => $removed]]);
    }

    public function accounts(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $id = (int)$a['id'];
        if (!Db::val('SELECT 1 FROM assets WHERE id = ? AND tenant_id = ?', [$id, $t])) throw new ApiException(404, 'not_found', 'Unknown asset.');
        $rows = Db::all('SELECT name, account_type, is_enabled, is_admin, password_required, last_logon, is_active, first_seen, last_seen FROM asset_accounts WHERE asset_id = ? AND tenant_id = ? ORDER BY is_active DESC, is_admin DESC, name LIMIT 500', [$id, $t]);
        Audit::log($this->actor($req), 'asset_accounts_viewed', (string)$id, ['count' => count($rows)], $t);
        return $this->json($res, ['data' => $rows, 'enabled' => (int)Db::val('SELECT accounts_enabled FROM tenants WHERE id = ?', [$t]) === 1]);
    }
}
