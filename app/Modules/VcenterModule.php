<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, Audit, Db, Vcenter, VcenterImport};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Saip\Security\Secrets;
use Slim\Routing\RouteCollectorProxy as Group;

/** VMware vCenter targets (private HTTPS address and a read-only account) and the hosts and virtual machines imported from them. The password is stored encrypted and never returned. */
final class VcenterModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->get('/vcenter', [self::class, 'overview'])->add(new Need('assets.network.scan'));
        $g->post('/vcenter/targets', [self::class, 'save'])->add(new Need('assets.network.scan'));
        $g->post('/vcenter/targets/{id:\d+}', [self::class, 'save'])->add(new Need('assets.network.scan'));
        $g->post('/vcenter/targets/{id:\d+}/delete', [self::class, 'delete'])->add(new Need('assets.network.scan'));
        $g->post('/vcenter/targets/{id:\d+}/run', [self::class, 'run'])->add(new Need('assets.network.scan'));
    }

    public function overview(Request $req, Response $res): Response
    {
        $t = $this->tid($req);
        $targets = Db::all('SELECT id, name, url, username, verify_tls, enabled, authorization_note, authorized_by, authorized_at, last_run_at, last_status, last_error, last_hosts, last_vms, created_by FROM vcenter_targets WHERE tenant_id = ? ORDER BY name', [$t]);
        $obj = Db::all('SELECT o.id, o.kind, o.moid, o.name, o.power_state, o.cpu_count, o.memory_mb, o.guest_os, o.ip, o.host_moid, o.asset_id, o.last_seen, o.target_id, a.hostname, h.name AS host_name, tg.name AS target_name, (o.last_seen < tg.last_run_at) AS missing
                        FROM vcenter_objects o JOIN vcenter_targets tg ON tg.id = o.target_id LEFT JOIN assets a ON a.id = o.asset_id LEFT JOIN vcenter_objects h ON h.target_id = o.target_id AND h.kind = \'host\' AND h.moid = o.host_moid
                        WHERE o.tenant_id = ? ORDER BY o.kind, o.name LIMIT 3000', [$t]);
        return $this->json($res, ['targets' => $targets, 'objects' => $obj]);
    }

    public function save(Request $req, Response $res, array $a = []): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $id = (int)($a['id'] ?? 0);
        $name = $this->str($b, 'name', 100) ?? throw new ApiException(422, 'invalid', 'A vCenter needs a name.');
        try { [$scheme, $host, $port] = Vcenter::validateUrl((string)($b['url'] ?? '')); } catch (\InvalidArgumentException $e) { throw new ApiException(422, 'invalid', $e->getMessage()); }
        $url = strtolower("$scheme://$host" . (($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80) ? '' : ":$port"));
        $user = $this->str($b, 'username', 150) ?? throw new ApiException(422, 'invalid', 'Enter the read-only user name.');
        $note = $this->str($b, 'authorization_note', 500) ?? throw new ApiException(422, 'invalid', 'Record who authorised reading this vCenter.');
        $pw = (string)($b['password'] ?? ''); if (strlen($pw) > 200 || preg_match('/[\x00-\x1f\x7f]/', $pw)) throw new ApiException(422, 'invalid', 'Invalid password.');
        $en = array_key_exists('enabled', $b) ? (int)(bool)$b['enabled'] : 1; $vt = array_key_exists('verify_tls', $b) ? (int)(bool)$b['verify_tls'] : 1;
        if (Db::val('SELECT id FROM vcenter_targets WHERE tenant_id = ? AND url = ? AND id <> ?', [$t, $url, $id])) throw new ApiException(409, 'conflict', 'That vCenter already has a target.');
        if ($id) {
            if (!Db::val('SELECT 1 FROM vcenter_targets WHERE id = ? AND tenant_id = ?', [$id, $t])) throw new ApiException(404, 'not_found', 'Not found.');
            Db::run('UPDATE vcenter_targets SET name=?, url=?, username=?, verify_tls=?, enabled=?, authorization_note=? WHERE id=?', [$name, $url, $user, $vt, $en, $note, $id]);
            if ($pw !== '') Db::run('UPDATE vcenter_targets SET password_enc = ? WHERE id = ?', [Secrets::encrypt($pw), $id]);
        } else {
            if ($pw === '') throw new ApiException(422, 'invalid', 'Enter the password of the read-only account.');
            Db::run('INSERT INTO vcenter_targets (tenant_id, name, url, username, password_enc, verify_tls, enabled, authorization_note, authorized_by, authorized_at, created_by) VALUES (?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),?)', [$t, $name, $url, $user, Secrets::encrypt($pw), $vt, $en, $note, $this->actor($req), $this->actor($req)]);
            $id = Db::insertId();
        }
        Audit::log($this->actor($req), 'vcenter.target.save', (string)$id, "$name $url" . ($pw !== '' ? ' (password set)' : ''), $t);
        return $this->json($res, ['ok' => true, 'id' => $id]);
    }

    public function delete(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $id = (int)$a['id'];
        $r = Db::one('SELECT name, url FROM vcenter_targets WHERE id = ? AND tenant_id = ?', [$id, $t]) ?? throw new ApiException(404, 'not_found', 'Not found.');
        Db::run('DELETE FROM vcenter_targets WHERE id = ?', [$id]);
        Audit::log($this->actor($req), 'vcenter.target.delete', (string)$id, $r['name'] . ' ' . $r['url'], $t);
        return $this->json($res, ['ok' => true]);
    }

    public function run(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $id = (int)$a['id'];
        $tg = Db::one('SELECT * FROM vcenter_targets WHERE id = ? AND tenant_id = ?', [$id, $t]) ?? throw new ApiException(404, 'not_found', 'Not found.');
        @set_time_limit(120);
        $r = VcenterImport::run($t, $tg);
        Audit::log($this->actor($req), 'vcenter.import', (string)$id, $r['ok'] ? "{$r['hosts']} hosts, {$r['vms']} VMs, new {$r['created']}, links {$r['linked']}" : 'failed', $t);
        if (!$r['ok']) throw new ApiException(502, 'import_failed', (string)$r['error']);
        return $this->json($res, $r);
    }
}
