<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, Baseline, Db};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Slim\Routing\RouteCollectorProxy as Group;

/** Managed baseline versus discovered configuration of an asset. Discovered values are read-only; managed values change only through a recorded change. */
final class BaselineModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->get('/assets/deviations', [self::class, 'deviations'])->add(new Need('assets.read'));
        $g->get('/assets/{id:\d+}/baseline', [self::class, 'show'])->add(new Need('assets.read'));
        $g->post('/assets/{id:\d+}/baseline', [self::class, 'save'])->add(new Need('assets.baseline.write'));
        $g->post('/assets/{id:\d+}/baseline/capture', [self::class, 'capture'])->add(new Need('assets.baseline.write'));
        $g->post('/assets/{id:\d+}/licensed', [self::class, 'addLicence'])->add(new Need('assets.baseline.write'));
        $g->post('/assets/{id:\d+}/licensed/{lid:\d+}/remove', [self::class, 'removeLicence'])->add(new Need('assets.baseline.write'));
    }

    private function mine(Request $req, int $id): array
    {
        $a = Db::one('SELECT id, hostname, state FROM assets WHERE id = ? AND tenant_id = ?', [$id, $this->tid($req)]);
        if (!$a) throw new ApiException(404, 'not_found', 'Unknown asset.');
        return $a;
    }

    /** GET assets/{id}/baseline: side-by-side table, licensed software, open deviations and the change log. */
    public function show(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $id = (int)$a['id']; $this->mine($req, $id);
        $c = Baseline::compare($t, $id);
        $bl = Db::one('SELECT * FROM asset_baseline WHERE asset_id = ? AND tenant_id = ?', [$id, $t]);
        return $this->json($res, $c + [
            'baseline' => $bl,
            'deviations' => Db::all("SELECT field, detail, severity, expected, actual, first_seen, last_seen FROM asset_deviations WHERE asset_id = ? AND status = 'open' ORDER BY FIELD(severity,'high','medium','low'), field", [$id]),
            'changes' => Db::all('SELECT field, old_value, new_value, change_ref, reason, origin, changed_by, changed_at FROM asset_baseline_changes WHERE asset_id = ? AND tenant_id = ? ORDER BY id DESC LIMIT 200', [$id, $t]),
            'license_types' => Baseline::LICENSE_TYPES, 'can_edit' => \Saip\Security\Rbac::can((string)$this->user($req)['role'], 'assets.baseline.write'),
        ]);
    }

    /** POST assets/{id}/baseline {values:{field:value}, change_ref, reason} */
    public function save(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $id = (int)$a['id']; $this->mine($req, $id); $b = $this->body($req);
        $changed = Baseline::apply($t, $id, Baseline::clean(is_array($b['values'] ?? null) ? $b['values'] : []), (string)($b['change_ref'] ?? ''), (string)($b['reason'] ?? ''), $this->actor($req));
        return $this->json($res, ['status' => 'ok', 'changed' => $changed]);
    }

    /** POST assets/{id}/baseline/capture {fields?:[..], change_ref, reason}: copy discovered values into the baseline (first baseline, or accepting an authorised change). */
    public function capture(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $id = (int)$a['id']; $this->mine($req, $id); $b = $this->body($req);
        $fields = array_values(array_filter(is_array($b['fields'] ?? null) ? $b['fields'] : [], static fn ($f) => is_string($f) && isset(Baseline::FIELDS[$f])));
        $changed = Baseline::capture($t, $id, $fields, (string)($b['change_ref'] ?? ''), (string)($b['reason'] ?? ''), $this->actor($req));
        return $this->json($res, ['status' => 'ok', 'changed' => $changed]);
    }

    public function addLicence(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $id = (int)$a['id']; $this->mine($req, $id); $b = $this->body($req);
        $new = Baseline::addLicence($t, $id, $b, (string)($b['change_ref'] ?? ''), (string)($b['reason'] ?? ''), $this->actor($req));
        return $this->json($res, ['status' => 'ok', 'id' => $new], 201);
    }

    public function removeLicence(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $id = (int)$a['id']; $this->mine($req, $id); $b = $this->body($req);
        Baseline::removeLicence($t, $id, (int)$a['lid'], (string)($b['change_ref'] ?? ''), (string)($b['reason'] ?? ''), $this->actor($req));
        return $this->json($res, ['status' => 'ok']);
    }

    /** GET assets/deviations: every open deviation of the company, worst first. */
    public function deviations(Request $req, Response $res): Response
    {
        $t = $this->tid($req);
        $rows = Db::all("SELECT d.asset_id, a.hostname, a.asset_tag, d.field, d.detail, d.severity, d.expected, d.actual, d.first_seen FROM asset_deviations d JOIN assets a ON a.id = d.asset_id
                         WHERE d.tenant_id = ? AND d.status = 'open' AND a.state <> 'ignored' ORDER BY FIELD(d.severity,'high','medium','low'), d.first_seen DESC LIMIT 500", [$t]);
        $labels = array_map(static fn ($f) => $f[0], Baseline::FIELDS) + ['licence_expired' => 'Licence expired', 'unlicensed_software' => 'Unlicensed software'];
        foreach ($rows as &$r) $r['label'] = $labels[$r['field']] ?? $r['field'];
        return $this->json($res, ['data' => $rows, 'assets' => count(array_unique(array_column($rows, 'asset_id')))]);
    }
}
