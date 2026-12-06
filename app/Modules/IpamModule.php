<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, Audit, Db, Ipam};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Slim\Routing\RouteCollectorProxy as Group;

/** Subnets, reservations and the address picture (in use, conflicts, free ranges). Scoped to the signed-in company. Addresses in use come from scans and network discovery; nothing here scans. */
final class IpamModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->get('/ipam', [self::class, 'overview'])->add(new Need('assets.read'));
        $g->post('/ipam/subnets', [self::class, 'save'])->add(new Need('assets.write'));
        $g->post('/ipam/subnets/{id:\d+}', [self::class, 'save'])->add(new Need('assets.write'));
        $g->post('/ipam/subnets/{id:\d+}/delete', [self::class, 'delete'])->add(new Need('assets.write'));
        $g->get('/ipam/subnets/{id:\d+}', [self::class, 'detail'])->add(new Need('assets.read'));
        $g->post('/ipam/subnets/{id:\d+}/reserve', [self::class, 'reserve'])->add(new Need('assets.write'));
        $g->post('/ipam/reservations/{id:\d+}/delete', [self::class, 'unreserve'])->add(new Need('assets.write'));
    }

    private function subnet(int $id, int $t): array
    {
        return Db::one('SELECT * FROM subnets WHERE id = ? AND tenant_id = ?', [$id, $t]) ?? throw new ApiException(404, 'not_found', 'Not found.');
    }

    public function overview(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $sn = Ipam::subnets($t); $or = Ipam::orphans($t);
        return $this->json($res, ['subnets' => $sn, 'orphans' => $or, 'conflicts' => array_sum(array_column($sn, 'conflicts')), 'nearly_full' => count(array_filter($sn, static fn ($s) => $s['percent'] >= 90))]);
    }

    private function ipField(array $b, string $k, array $range): ?string
    {
        $v = $this->str($b, $k, 15); if ($v === null) return null;
        $n = Ipam::toInt($v);
        if ($n === null || $n <= $range[0] || $n >= $range[1]) throw new ApiException(422, 'validation_failed', "$k must be an address inside the subnet (not its network or broadcast address).", [$k => 'invalid']);
        return $v;
    }

    public function save(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $id = (int)($a['id'] ?? 0);
        $name = (string)$this->str($b, 'name', 100, true);
        $r = Ipam::parse((string)($b['cidr'] ?? '')); if (!$r) throw new ApiException(422, 'validation_failed', 'Enter an IPv4 network from /16 to /30 with its network address, for example 10.1.2.0/24.', ['cidr' => 'invalid']);
        $cidr = Ipam::toIp($r[0]) . '/' . $r[2];
        $cur = $id ? $this->subnet($id, $t) : null;
        foreach (Db::all('SELECT id, name, cidr FROM subnets WHERE tenant_id = ? AND id <> ?', [$t, $id]) as $o) {
            $p = Ipam::parse($o['cidr']);
            if ($p && $r[0] <= $p[1] && $r[1] >= $p[0]) throw new ApiException(409, 'overlap', "This range overlaps {$o['name']} ({$o['cidr']}).", ['cidr' => 'overlap']);
        }
        $site = isset($b['site_id']) && $b['site_id'] !== '' ? (int)$b['site_id'] : null;
        if ($site !== null && !Db::val('SELECT 1 FROM sites WHERE id = ? AND tenant_id = ?', [$site, $t])) throw new ApiException(404, 'not_found', 'Unknown site.');
        $vlan = $b['vlan'] ?? null; if ($vlan === '' || $vlan === null) $vlan = null; elseif (!is_numeric($vlan) || (int)$vlan < 1 || (int)$vlan > 4094) throw new ApiException(422, 'validation_failed', 'VLAN must be 1 to 4094.', ['vlan' => 'invalid']); else $vlan = (int)$vlan;
        $gw = $this->ipField($b, 'gateway', $r); $ds = $this->ipField($b, 'dhcp_start', $r); $de = $this->ipField($b, 'dhcp_end', $r);
        if (($ds === null) !== ($de === null) || ($ds !== null && Ipam::toInt($ds) > Ipam::toInt($de))) throw new ApiException(422, 'validation_failed', 'Give both ends of the DHCP range, the first not after the last.', ['dhcp_start' => 'invalid']);
        if ($cur) {
            foreach (Db::all('SELECT ip FROM ip_reservations WHERE subnet_id = ?', [$id]) as $x) { $n = Ipam::toInt($x['ip']); if ($n < $r[0] || $n > $r[1]) throw new ApiException(409, 'conflict', "Reservation {$x['ip']} would fall outside the new range. Remove it first.", ['cidr' => 'invalid']); }
        }
        $f = [$name, $cidr, $site, $vlan, $gw, $ds, $de, $this->str($b, 'purpose', 100), $this->str($b, 'notes', 300)];
        if ($cur) Db::run('UPDATE subnets SET name=?, cidr=?, site_id=?, vlan=?, gateway=?, dhcp_start=?, dhcp_end=?, purpose=?, notes=? WHERE id=? AND tenant_id=?', [...$f, $id, $t]);
        else {
            if (Db::val('SELECT 1 FROM subnets WHERE tenant_id = ? AND cidr = ?', [$t, $cidr])) throw new ApiException(409, 'duplicate', 'This subnet already exists.', ['cidr' => 'duplicate']);
            Db::run('INSERT INTO subnets (name, cidr, site_id, vlan, gateway, dhcp_start, dhcp_end, purpose, notes, tenant_id, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?)', [...$f, $t, $this->actor($req)]);
            $id = (int)Db::insertId();
        }
        Audit::log($this->actor($req), $a ? 'subnet_updated' : 'subnet_created', "$name $cidr", [], $t);
        return $this->json($res, ['id' => $id, 'cidr' => $cidr], $a ? 200 : 201);
    }

    public function delete(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $s = $this->subnet((int)$a['id'], $t);
        Db::run('DELETE FROM subnets WHERE id = ? AND tenant_id = ?', [$s['id'], $t]);   // reservations go with it; addresses seen by scans are unaffected
        Audit::log($this->actor($req), 'subnet_deleted', $s['name'] . ' ' . $s['cidr'], [], $t);
        return $this->json($res, ['status' => 'ok']);
    }

    public function detail(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $s = $this->subnet((int)$a['id'], $t); $r = Ipam::parse($s['cidr']);
        $s['usable'] = max(0, $r[1] - $r[0] - 1); $s['site_name'] = $s['site_id'] ? Db::val('SELECT name FROM sites WHERE id = ?', [$s['site_id']]) : null;
        return $this->json($res, ['subnet' => $s] + Ipam::detail($t, $s));
    }

    /** POST subnets/{id}/reserve {ip, label, asset_id?}: documents a static or reserved address. Refused when another device is seen using it. */
    public function reserve(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $s = $this->subnet((int)$a['id'], $t); $r = Ipam::parse($s['cidr']);
        $ip = $this->ipField($b, 'ip', $r); if ($ip === null) throw new ApiException(422, 'validation_failed', 'Enter the address.', ['ip' => 'required']);
        $label = (string)$this->str($b, 'label', 100, true);
        $asset = isset($b['asset_id']) && $b['asset_id'] !== '' ? (int)$b['asset_id'] : null;
        if ($asset !== null && !Db::val('SELECT 1 FROM assets WHERE id = ? AND tenant_id = ?', [$asset, $t])) throw new ApiException(404, 'not_found', 'Unknown asset.');
        if (Db::val('SELECT 1 FROM ip_reservations WHERE tenant_id = ? AND ip = ?', [$t, $ip])) throw new ApiException(409, 'duplicate', 'This address is already reserved.', ['ip' => 'duplicate']);
        foreach (Ipam::observed($t)[Ipam::toInt($ip)] ?? [] as $e) if ($e['asset_id'] === null || $e['asset_id'] !== $asset) throw new ApiException(409, 'conflict', 'This address is in use by ' . ($e['hostname'] ?? 'another device') . '.', ['ip' => 'in_use']);
        Db::run('INSERT INTO ip_reservations (tenant_id, subnet_id, ip, label, asset_id, created_by) VALUES (?,?,?,?,?,?)', [$t, $s['id'], $ip, $label, $asset, $this->actor($req)]);
        $id = (int)Db::insertId();
        Audit::log($this->actor($req), 'ip_reserved', "$ip $label", [], $t);
        return $this->json($res, ['id' => $id], 201);
    }

    public function unreserve(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $r = Db::one('SELECT id, ip, label FROM ip_reservations WHERE id = ? AND tenant_id = ?', [(int)$a['id'], $t]) ?? throw new ApiException(404, 'not_found', 'Not found.');
        Db::run('DELETE FROM ip_reservations WHERE id = ?', [$r['id']]);
        Audit::log($this->actor($req), 'ip_unreserved', $r['ip'] . ' ' . $r['label'], [], $t);
        return $this->json($res, ['status' => 'ok']);
    }
}
