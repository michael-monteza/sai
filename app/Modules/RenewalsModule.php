<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, Audit, Db, Renewals};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Saip\Security\Rbac;
use Slim\Routing\RouteCollectorProxy as Group;

/** Renewal calendar for contracts: what ends or needs notice soon, and the actions that close a renewal. Suppliers and contracts: ProcurementModule. */
final class RenewalsModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->get('/assets/renewals', [self::class, 'calendar'])->add(new Need('assets.read'));
        $g->post('/assets/contracts/{id:\d+}/renew', [self::class, 'renew'])->add(new Need('assets.write'));
        $g->post('/assets/contracts/{id:\d+}/status', [self::class, 'status'])->add(new Need('assets.write'));
    }

    public function calendar(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $h = max(30, min(730, (int)$this->q($req, 'days', 365)));
        $cal = Renewals::calendar($t, $h);
        return $this->json($res, ['summary' => Renewals::summary($t, $cal), 'data' => $cal, 'statuses' => Renewals::STATUS, 'days' => $h]);
    }

    private function contract(int $id, int $t): array
    {
        return Db::one('SELECT * FROM contracts WHERE id = ? AND tenant_id = ?', [$id, $t]) ?? throw new ApiException(404, 'not_found', 'Not found.');
    }

    /** POST contracts/{id}/renew {end_date, cost?}: the new end date must be later than the old one. */
    public function renew(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $c = $this->contract((int)$a['id'], $t);
        $d = (string)($b['end_date'] ?? ''); $dt = \DateTime::createFromFormat('!Y-m-d', $d);
        if (!$dt || $dt->format('Y-m-d') !== $d) throw new ApiException(422, 'validation_failed', 'New end date must be a date (YYYY-MM-DD).', ['end_date' => 'invalid']);
        if ($c['end_date'] !== null && $d <= $c['end_date']) throw new ApiException(422, 'validation_failed', 'The new end date must be later than the current one.', ['end_date' => 'invalid']);
        $money = Rbac::can((string)$this->user($req)['role'], 'assets.financial.read') && array_key_exists('cost', $b) && $b['cost'] !== '' && $b['cost'] !== null;
        if ($money && (!is_numeric($b['cost']) || (float)$b['cost'] < 0 || (float)$b['cost'] > 9999999999)) throw new ApiException(422, 'validation_failed', 'Cost must be an amount of 0 or more.', ['cost' => 'invalid']);
        Renewals::renew($t, (int)$c['id'], $d, $money ? number_format((float)$b['cost'], 2, '.', '') : null, $money);
        Audit::log($this->actor($req), 'contract_renewed', $c['title'], ['from' => $c['end_date'], 'to' => $d], $t);   // dates only, never the amount
        return $this->json($res, ['status' => 'ok']);
    }

    /** POST contracts/{id}/status {renewal_status}: mark a contract as being renewed, not renewed (cancelled) and so on. */
    public function status(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $c = $this->contract((int)$a['id'], $t);
        $s = (string)($b['renewal_status'] ?? '');
        if (!isset(Renewals::STATUS[$s])) throw new ApiException(422, 'validation_failed', 'Unknown renewal status.', ['renewal_status' => 'invalid']);
        Db::run('UPDATE contracts SET renewal_status = ? WHERE id = ? AND tenant_id = ?', [$s, $c['id'], $t]);
        Audit::log($this->actor($req), 'contract_status_changed', $c['title'], ['from' => $c['renewal_status'], 'to' => $s], $t);
        return $this->json($res, ['status' => 'ok']);
    }
}
