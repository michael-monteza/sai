<?php
declare(strict_types=1);

namespace Saip;

/** Services discovery: applies the rules in config/service_rules.php to what scans already collected and keeps a queue of suggestions to accept or dismiss. */
final class ServiceDiscovery
{
    public const ROLE_KINDS = ['feature', 'iis_site', 'share', 'dhcp_scope', 'dns_zone', 'vm', 'container'];
    private const STRENGTH = ['svc' => 3, 'role' => 3, 'sw' => 2];
    private const LEVEL = [1 => 'low', 2 => 'medium', 3 => 'high'];

    public static function rules(): array { return require SAIP_ROOT . '/config/service_rules.php'; }

    public static function label(string $key): string { return self::rules()[$key][0] ?? $key; }

    private static function like(string $pattern, string $value): bool
    {
        $p = strtolower($pattern); $v = strtolower($value);
        return str_ends_with($p, '*') ? str_starts_with($v, substr($p, 0, -1)) : $v === $p;
    }

    /**
     * Matches of every rule against one device's facts.
     * @param array{svc:list<string>,sw:list<string>,ports:list<array{0:int,1:string}>,roles:list<array{0:string,1:string}>} $f
     * @return array<string,array{confidence:string,evidence:string}>
     */
    public static function evaluate(array $f): array
    {
        $out = [];
        foreach (self::rules() as $key => [$label, $cat, $signals]) {
            $hits = []; $best = 0; $types = [];
            foreach ($signals as $s) {
                $t = $s[0]; $found = null; $strength = self::STRENGTH[$t] ?? 0;
                if ($t === 'svc') { foreach ($f['svc'] as $n) if (self::like((string)$s[1], $n)) { $found = "service $n"; break; } }
                elseif ($t === 'sw') { foreach ($f['sw'] as $n) if (stripos($n, (string)$s[1]) !== false) { $found = "software $n"; break; } }
                elseif ($t === 'role') {
                    [$kind, $name] = explode(':', (string)$s[1], 2);
                    foreach ($f['roles'] as [$k, $n]) if ($k === $kind && ($name === '*' || strcasecmp($n, $name) === 0)) { $found = $name === '*' ? "$kind $n" : "$kind $name"; break; }
                } elseif ($t === 'port') {
                    foreach ($f['ports'] as [$p, $proc]) {
                        if ($p !== (int)$s[1]) continue;
                        if (($s[2] ?? null) === null) { $found = "port $p"; $strength = 1; break; }
                        if (stripos($proc, (string)$s[2]) !== false) { $found = "port $p ($proc)"; $strength = 2; break; }
                    }
                }
                if ($found !== null) { $hits[] = $found; $types[$t] = true; $best = max($best, $strength); }
            }
            if (!$hits) continue;
            $lvl = min(3, $best + (count($types) > 1 ? 1 : 0));
            $out[$key] = ['confidence' => self::LEVEL[$lvl], 'evidence' => mb_substr(implode('; ', array_slice(array_unique($hits), 0, 6)), 0, 500)];
        }
        return $out;
    }

    /** Facts of the given assets (or every non-ignored one) from the stored scan data. @return array<int,array> */
    private static function facts(int $tenant, ?array $ids): array
    {
        $in = $ids === null ? '' : ' AND asset_id IN (' . implode(',', array_map('intval', $ids ?: [0])) . ')';
        $f = [];
        $add = static function (int $id, string $k, mixed $v) use (&$f): void { $f[$id] ??= ['svc' => [], 'sw' => [], 'ports' => [], 'roles' => []]; $f[$id][$k][] = $v; };
        foreach (Db::all("SELECT asset_id, name FROM asset_services WHERE tenant_id = ? AND is_active = 1$in", [$tenant]) as $r) $add((int)$r['asset_id'], 'svc', (string)$r['name']);
        foreach (Db::all("SELECT asset_id, name FROM asset_software WHERE tenant_id = ? AND is_active = 1$in", [$tenant]) as $r) $add((int)$r['asset_id'], 'sw', (string)$r['name']);
        foreach (Db::all("SELECT asset_id, kind, name FROM asset_roles WHERE tenant_id = ?$in", [$tenant]) as $r) $add((int)$r['asset_id'], 'roles', [(string)$r['kind'], (string)$r['name']]);
        $in2 = $ids === null ? '' : ' AND i.asset_id IN (' . implode(',', array_map('intval', $ids ?: [0])) . ')';
        foreach (Db::all("SELECT i.asset_id, i.name, i.detail FROM asset_inventory_items i JOIN assets a ON a.id = i.asset_id WHERE a.tenant_id = ? AND i.kind = 'port'$in2", [$tenant]) as $r) {
            if (!preg_match('~^TCP/(\d+)$~', (string)$r['name'], $m)) continue;
            $d = json_decode((string)$r['detail'], true) ?: [];
            $add((int)$r['asset_id'], 'ports', [(int)$m[1], (string)($d[1] ?? '')]);
        }
        return $f;
    }

    /** Re-evaluates devices and updates the queue. A decision (accepted / dismissed) is never changed; open suggestions whose evidence is gone are removed. */
    public static function run(int $tenant, ?array $ids = null): array
    {
        $now = gmdate('Y-m-d H:i:s'); $new = 0; $upd = 0; $gone = 0;
        $assets = $ids === null ? array_map('intval', array_column(Db::all("SELECT id FROM assets WHERE tenant_id = ? AND state <> 'ignored'", [$tenant]), 'id')) : array_map('intval', $ids);
        $facts = self::facts($tenant, $ids);
        foreach ($assets as $aid) {
            $m = self::evaluate($facts[$aid] ?? ['svc' => [], 'sw' => [], 'ports' => [], 'roles' => []]);
            $have = []; foreach (Db::all('SELECT id, rule_key, status FROM service_suggestions WHERE tenant_id = ? AND asset_id = ?', [$tenant, $aid]) as $r) $have[$r['rule_key']] = $r;
            foreach ($m as $key => $x) {
                if (isset($have[$key])) { Db::run('UPDATE service_suggestions SET confidence = ?, evidence = ?, last_seen = ?, active = 1 WHERE id = ?', [$x['confidence'], $x['evidence'], $now, $have[$key]['id']]); $upd++; }
                else { Db::run('INSERT INTO service_suggestions (tenant_id, asset_id, rule_key, confidence, evidence, first_seen, last_seen) VALUES (?,?,?,?,?,?,?)', [$tenant, $aid, $key, $x['confidence'], $x['evidence'], $now, $now]); $new++; }
            }
            foreach ($have as $key => $r) {
                if (isset($m[$key])) continue;
                if ($r['status'] === 'new') { Db::run('DELETE FROM service_suggestions WHERE id = ?', [$r['id']]); $gone++; }
                else Db::run('UPDATE service_suggestions SET active = 0 WHERE id = ?', [$r['id']]);
            }
        }
        return ['new' => $new, 'updated' => $upd, 'removed' => $gone];
    }

    /** Roles reported by an agent, cleaned: kind from a fixed list, short text, capped. */
    public static function cleanRoles(mixed $in): array
    {
        $out = [];
        foreach (array_slice(is_array($in) ? $in : [], 0, 600) as $r) {
            if (!is_array($r) || !in_array($r['kind'] ?? '', self::ROLE_KINDS, true)) continue;
            $n = trim((string)($r['name'] ?? '')); if ($n === '' || mb_strlen($n) > 190 || preg_match('/[\x00-\x1f]/', $n)) continue;
            $d = trim((string)($r['detail'] ?? '')); $d = $d === '' ? null : mb_substr(preg_replace('/[\x00-\x1f]/', ' ', $d) ?? '', 0, 200);
            $out[$r['kind'] . "\0" . mb_strtolower($n)] = ['kind' => $r['kind'], 'name' => $n, 'detail' => $d];
        }
        return array_values($out);
    }
}
