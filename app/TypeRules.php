<?php
declare(strict_types=1);

namespace Saip;

/** Automatic asset type detection: built-in rules (config/type_rules.php) plus a company's own (asset_type_rules). Guesses never overwrite a manual choice. */
final class TypeRules
{
    public const FIELDS = ['model' => 'Model', 'manufacturer' => 'Manufacturer', 'machine_type' => 'Machine type', 'os' => 'Operating system', 'mac_prefix' => 'MAC address starts with', 'hostname' => 'Host name word', 'port' => 'Open port'];

    /** @return list<array{id:?int,field:string,pattern:string,type_key:string,priority:int,enabled:bool,builtin:bool}> highest priority first */
    public static function rules(int $tenantId): array
    {
        $out = [];
        foreach (require SAIP_ROOT . '/config/type_rules.php' as $r) $out[] = ['id' => null, 'field' => $r[0], 'pattern' => $r[1], 'type_key' => $r[2], 'priority' => $r[3], 'enabled' => true, 'builtin' => true];
        foreach (Db::all('SELECT id, field, pattern, type_key, priority, enabled FROM asset_type_rules WHERE tenant_id = ?', [$tenantId]) as $r) {
            $out[] = ['id' => (int)$r['id'], 'field' => $r['field'], 'pattern' => $r['pattern'], 'type_key' => $r['type_key'], 'priority' => (int)$r['priority'], 'enabled' => (int)$r['enabled'] === 1, 'builtin' => false];
        }
        usort($out, static fn ($a, $b) => $b['priority'] <=> $a['priority']);   // stable: equal priorities keep file order
        return $out;
    }

    private static function hostWords(string $h): array
    {
        $w = [];
        foreach (preg_split('/[-_.]+/', strtolower($h)) ?: [] as $p) { $p = rtrim($p, '0123456789'); if ($p !== '') $w[$p] = true; }
        return array_keys($w);
    }

    private static function matches(array $r, array $f): bool
    {
        $alts = array_filter(array_map('trim', preg_split('/[|,]/', (string)$r['pattern']) ?: []), static fn ($x) => $x !== '');
        if (!$alts) return false;
        if ($r['field'] === 'port') {
            foreach ($alts as $p) if (in_array((int)$p, $f['ports'], true)) return true;
            return false;
        }
        $v = (string)($f[$r['field']] ?? '');
        if ($v === '') return false;
        if ($r['field'] === 'hostname') {
            $words = self::hostWords($v);
            foreach ($alts as $a) if (in_array(strtolower($a), $words, true)) return true;
            return false;
        }
        if ($r['field'] === 'mac_prefix') {
            $mac = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $v) ?? '');
            foreach ($alts as $a) { $p = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $a) ?? ''); if ($p !== '' && str_starts_with($mac, $p)) return true; }
            return false;
        }
        foreach ($alts as $a) if (stripos($v, $a) !== false) return true;
        return false;
    }

    /** First matching enabled rule for the facts, or null. @return array{type_key:string,rule:string}|null */
    public static function detect(array $rules, array $f): ?array
    {
        foreach ($rules as $r) {
            if ($r['enabled'] && AssetTypes::info($r['type_key']) && self::matches($r, $f)) {
                return ['type_key' => $r['type_key'], 'rule' => mb_substr(self::FIELDS[$r['field']] . ' ~ ' . $r['pattern'], 0, 120)];
            }
        }
        return null;
    }

    /**
     * Detect and store types for a company's assets (all, or just $ids). Assets with a manual type are never touched; imported assets that
     * already have a type are kept. Returns how many were set or changed.
     */
    public static function apply(int $tenantId, ?array $ids = null): array
    {
        $rules = self::rules($tenantId);
        $in = $ids === null ? '' : ($ids ? ' AND a.id IN (' . implode(',', array_map('intval', $ids)) . ')' : ' AND 1 = 0');
        $rows = Db::all("SELECT a.id, a.hostname, a.mac_address, a.os_name, a.model, a.manufacturer, a.source, a.type_key, a.type_source, a.type_rule, h.machine_type
                         FROM assets a LEFT JOIN asset_hardware h ON h.asset_id = a.id
                         WHERE a.tenant_id = ? AND a.state <> 'ignored' AND (a.type_source IS NULL OR a.type_source <> 'manual')$in", [$tenantId]);
        $ports = [];
        foreach (Db::all('SELECT asset_id, open_ports FROM network_hosts WHERE tenant_id = ? AND asset_id IS NOT NULL', [$tenantId]) as $n) {
            foreach (json_decode((string)$n['open_ports'], true) ?: [] as $p) $ports[(int)$n['asset_id']][] = (int)($p['port'] ?? 0);
        }
        $set = 0; $same = 0; $none = 0;
        foreach ($rows as $a) {
            $eligible = $a['type_source'] === 'guess' || $a['type_key'] === null || ($a['type_source'] === null && in_array($a['source'], ['agent', 'network'], true));
            if (!$eligible) continue;
            $g = self::detect($rules, ['model' => $a['model'], 'manufacturer' => $a['manufacturer'], 'machine_type' => $a['machine_type'], 'os' => $a['os_name'], 'mac_prefix' => $a['mac_address'], 'hostname' => $a['hostname'], 'ports' => $ports[(int)$a['id']] ?? []]);
            if (!$g) { $none++; continue; }
            if ($g['type_key'] === $a['type_key'] && $a['type_source'] === 'guess' && $g['rule'] === $a['type_rule']) { $same++; continue; }
            Db::run("UPDATE assets SET type_key = ?, asset_type = ?, type_source = 'guess', type_rule = ? WHERE id = ? AND tenant_id = ?", [$g['type_key'], AssetTypes::label($g['type_key']), $g['rule'], $a['id'], $tenantId]);
            $set++;
        }
        return ['set' => $set, 'unchanged' => $same, 'no_match' => $none];
    }

    /** Validate a custom rule from the console. Returns [field, pattern, type_key, priority]. */
    public static function checkRule(array $b): array
    {
        $field = (string)($b['field'] ?? ''); $pattern = trim((string)($b['pattern'] ?? '')); $type = (string)($b['type_key'] ?? '');
        $err = [];
        if (!isset(self::FIELDS[$field])) $err['field'] = 'invalid';
        if ($pattern === '' || mb_strlen($pattern) > 200) $err['pattern'] = 'required (up to 200 characters)';
        elseif ($field === 'port' && !preg_match('/^\d{1,5}(\s*,\s*\d{1,5})*$/', $pattern)) $err['pattern'] = 'list ports like 9100,515';
        if (!AssetTypes::info($type)) $err['type_key'] = 'invalid';
        $prio = isset($b['priority']) && is_numeric($b['priority']) ? (int)$b['priority'] : 100;
        if ($prio < 1 || $prio > 1000) $err['priority'] = 'between 1 and 1000';
        if ($err) throw new ApiException(422, 'validation_failed', 'Check the rule: ' . implode('; ', array_map(static fn ($k, $v) => "$k $v", array_keys($err), $err)), $err);
        return [$field, $pattern, $type, $prio];
    }
}
