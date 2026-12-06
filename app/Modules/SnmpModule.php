<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, Audit, Db, NetworkDiscovery, SnmpDiscovery};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Saip\Security\Secrets;
use Slim\Routing\RouteCollectorProxy as Group;

/** SNMP discovery targets (approved private ranges with a read-only community) and the devices they found. The community is stored encrypted and never returned. */
final class SnmpModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->get('/snmp', [self::class, 'overview'])->add(new Need('assets.network.scan'));
        $g->post('/snmp/targets', [self::class, 'save'])->add(new Need('assets.network.scan'));
        $g->post('/snmp/targets/{id:\d+}', [self::class, 'save'])->add(new Need('assets.network.scan'));
        $g->post('/snmp/targets/{id:\d+}/delete', [self::class, 'delete'])->add(new Need('assets.network.scan'));
        $g->post('/snmp/targets/{id:\d+}/run', [self::class, 'run'])->add(new Need('assets.network.scan'));
    }

    public function overview(Request $req, Response $res): Response
    {
        $t = $this->tid($req);
        $targets = Db::all('SELECT id, name, cidr, port, enabled, authorization_note, authorized_by, authorized_at, last_run_at, last_found, created_by, (SELECT COUNT(*) FROM snmp_devices d WHERE d.target_id = snmp_targets.id) AS devices FROM snmp_targets WHERE tenant_id = ? ORDER BY name', [$t]);
        $dev = Db::all('SELECT d.id, d.ip, d.asset_id, d.sys_name, d.sys_descr, d.vendor, d.sys_location, d.uptime_days, d.serial, d.model, d.if_count, d.last_seen, a.hostname, a.type_key, a.state, tg.name AS target_name FROM snmp_devices d LEFT JOIN assets a ON a.id = d.asset_id LEFT JOIN snmp_targets tg ON tg.id = d.target_id WHERE d.tenant_id = ? ORDER BY INET_ATON(d.ip) LIMIT 2000', [$t]);
        return $this->json($res, ['targets' => $targets, 'devices' => $dev]);
    }

    public function save(Request $req, Response $res, array $a = []): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $id = (int)($a['id'] ?? 0);
        $name = $this->str($b, 'name', 100) ?? throw new ApiException(422, 'invalid', 'A target needs a name.');
        $cidr = $this->str($b, 'cidr', 18) ?? ''; if (NetworkDiscovery::parseCidr($cidr) === null) throw new ApiException(422, 'invalid', 'The range must be a private IPv4 network from /20 to /30 written with its network address, for example 10.1.2.0/24.');
        $port = (int)($b['port'] ?? 161); if ($port < 1 || $port > 65535) throw new ApiException(422, 'invalid', 'Invalid port.');
        $note = $this->str($b, 'authorization_note', 500) ?? throw new ApiException(422, 'invalid', 'Record who authorised polling this range.');
        $comm = (string)($b['community'] ?? ''); if (strlen($comm) > 100 || preg_match('/[\x00-\x1f\x7f]/', $comm)) throw new ApiException(422, 'invalid', 'Invalid community string.');
        $en = array_key_exists('enabled', $b) ? (int)(bool)$b['enabled'] : 1;
        $dupe = Db::val('SELECT id FROM snmp_targets WHERE tenant_id = ? AND cidr = ? AND id <> ?', [$t, $cidr, $id]); if ($dupe) throw new ApiException(409, 'conflict', 'That range already has a target.');
        if ($id) {
            if (!Db::val('SELECT 1 FROM snmp_targets WHERE id = ? AND tenant_id = ?', [$id, $t])) throw new ApiException(404, 'not_found', 'Not found.');
            Db::run('UPDATE snmp_targets SET name=?, cidr=?, port=?, enabled=?, authorization_note=? WHERE id=?', [$name, $cidr, $port, $en, $note, $id]);
            if ($comm !== '') Db::run('UPDATE snmp_targets SET community_enc = ? WHERE id = ?', [Secrets::encrypt($comm), $id]);
        } else {
            if ($comm === '') throw new ApiException(422, 'invalid', 'Enter the read-only community string.');
            Db::run('INSERT INTO snmp_targets (tenant_id, name, cidr, port, community_enc, enabled, authorization_note, authorized_by, authorized_at, created_by) VALUES (?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),?)', [$t, $name, $cidr, $port, Secrets::encrypt($comm), $en, $note, $this->actor($req), $this->actor($req)]);
            $id = Db::insertId();
        }
        Audit::log($this->actor($req), 'snmp.target.save', (string)$id, "$name $cidr" . ($comm !== '' ? ' (community set)' : ''), $t);
        return $this->json($res, ['ok' => true, 'id' => $id]);
    }

    public function delete(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $id = (int)$a['id'];
        $r = Db::one('SELECT name, cidr FROM snmp_targets WHERE id = ? AND tenant_id = ?', [$id, $t]) ?? throw new ApiException(404, 'not_found', 'Not found.');
        Db::run('DELETE FROM snmp_targets WHERE id = ?', [$id]);
        Audit::log($this->actor($req), 'snmp.target.delete', (string)$id, $r['name'] . ' ' . $r['cidr'], $t);
        return $this->json($res, ['ok' => true]);
    }

    /** Polls now. Ranges larger than a /24 are left to the scheduled job, so a request never waits for minutes. */
    public function run(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $id = (int)$a['id'];
        $tg = Db::one('SELECT * FROM snmp_targets WHERE id = ? AND tenant_id = ?', [$id, $t]) ?? throw new ApiException(404, 'not_found', 'Not found.');
        if ((int)substr($tg['cidr'], strpos($tg['cidr'], '/') + 1) < 24) throw new ApiException(422, 'too_large', 'Ranges larger than a /24 are polled by the scheduled job (tools/snmp-poll.php).');
        @set_time_limit(120);
        try { $r = SnmpDiscovery::ingest($t, $tg, SnmpDiscovery::poll($tg)); } catch (\RuntimeException $e) { throw new ApiException(500, 'poll_failed', $e->getMessage()); }
        Audit::log($this->actor($req), 'snmp.poll', (string)$id, "{$tg['cidr']}: found {$r['found']}, new {$r['created']}", $t);
        return $this->json($res, ['ok' => true] + $r);
    }
}
