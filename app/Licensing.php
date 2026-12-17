<?php
declare(strict_types=1);

namespace Saip;

/**
 * Module licensing per company, driven by the registry in config/modules.php.
 *
 * A module is on for a company when ALL of these hold:
 *   - its own switch (table tenant_modules) allows it (no row = on, an expiry date switches it off). 2.3.x switches were converted to these by migration 048;
 *   - the signed licence file, when one is installed, lists it (the file decides; switches can only narrow);
 *   - the company is not "licence required" without a verifiable licence file (then only Foundation is on).
 * A permission belongs to the modules whose patterns match it most specifically; with none, it is Foundation (always on).
 */
final class Licensing
{
    private static ?array $cfg = null;
    private static array $cache = [];
    private static array $reqCache = [];
    private static array $ownerCache = [];

    private static function cfg(): array { return self::$cfg ??= require SAIP_ROOT . '/config/modules.php'; }

    /** @return array<string,array<string,mixed>> module key => definition */
    public static function modules(): array { return self::cfg()['modules']; }
    /** @return array<string,mixed> the Foundation definition (label, about, areas) */
    public static function core(): array { return self::cfg()['core']; }
    /** @return list<string> */
    public static function limitKeys(): array { return self::cfg()['limits']; }
    /** @return array<string,array<string,mixed>> */
    public static function presets(): array { return self::cfg()['presets']; }
    /** @return array<string,array<string,mixed>> */
    public static function editions(): array { return self::cfg()['editions']; }
    /** @return array<string,array<string,list<string>>> edition => module => features */
    public static function editionFeatures(): array { return self::cfg()['edition_features'] ?? []; }

    /** The 2.3.x module names and the modules that replace them. @return array<string,list<string>> */
    public static function legacyMap(): array
    {
        $out = [];
        foreach (self::modules() as $k => $m) if (!empty($m['legacy'])) $out[$m['legacy']][] = $k;
        return $out;
    }

    /** Turns module names (current or 2.3.x) into current keys; unknown names are returned in $unknown. @param list<string> $names @return list<string> */
    public static function expand(array $names, ?array &$unknown = null): array
    {
        $legacy = self::legacyMap(); $out = []; $unknown = [];
        foreach ($names as $n) {
            if (isset(self::modules()[$n])) $out[$n] = true;
            elseif (isset($legacy[$n])) foreach ($legacy[$n] as $k) $out[$k] = true;
            else $unknown[] = $n;
        }
        $more = true;   // add what the modules depend on (a pack is sold whole: AI+ always brings agent asset discovery)
        while ($more) { $more = false; foreach (array_keys($out) as $k) foreach (self::modules()[$k]['depends'] as $d) if (!isset($out[$d])) { $out[$d] = true; $more = true; } }
        return array_keys($out);
    }

    private static function patternRank(string $p): int { return str_ends_with($p, '.*') ? strlen($p) - 1 : 1000 + strlen($p); }
    private static function patternMatches(string $p, string $perm): bool { return $p === $perm || (str_ends_with($p, '.*') && str_starts_with($perm, substr($p, 0, -1))); }

    /** Modules that grant a permission (the most specific matching patterns); [] = Foundation or unowned. @return list<string> */
    public static function modulesFor(string $permission): array
    {
        if (isset(self::$ownerCache[$permission])) return self::$ownerCache[$permission];
        $best = -1; $out = [];
        foreach (self::modules() as $k => $m) foreach ($m['permissions'] as $p) {
            if (!self::patternMatches($p, $permission)) continue;
            $r = self::patternRank($p);
            if ($r > $best) { $best = $r; $out = [$k]; } elseif ($r === $best && !in_array($k, $out, true)) $out[] = $k;
        }
        return self::$ownerCache[$permission] = $out;
    }

    /** True when the permission is Foundation: no module claims it and its area is a core area. */
    public static function isCore(string $permission): bool
    {
        return !self::modulesFor($permission) && in_array(explode('.', $permission, 2)[0], self::core()['areas'], true);
    }

    /** A company created with the "licence required" flag has Foundation only until a licence file is installed. */
    public static function required(int $tenantId): bool
    {
        return self::$reqCache[$tenantId] ??= (bool)Db::val('SELECT licence_required FROM tenants WHERE id = ?', [$tenantId]);
    }

    /** @return array<string,array{enabled:int,expires_at:?string}> raw switches keyed by module */
    private static function switches(int $tenantId): array
    {
        $rows = [];
        foreach (Db::all('SELECT module, enabled, expires_at FROM tenant_modules WHERE tenant_id = ?', [$tenantId]) as $r) $rows[$r['module']] = $r;
        return $rows;
    }

    private static function switchOn(?array $r, string $now): bool { return !$r || ((int)$r['enabled'] === 1 && ($r['expires_at'] === null || $r['expires_at'] > $now)); }

    /** @return array<string,bool> every module => on/off for the company */
    public static function state(int $tenantId): array
    {
        if (isset(self::$cache[$tenantId])) return self::$cache[$tenantId];
        $rows = self::switches($tenantId); $now = gmdate('Y-m-d H:i:s'); $out = [];
        $lic = Licence::allowedModules($tenantId);   // resolved module keys, or null when no (verifiable) licence file has an effect
        $foundationOnly = $lic === null && self::required($tenantId);
        foreach (self::modules() as $k => $m) {
            $on = self::switchOn($rows[$k] ?? null, $now);
            if ($lic !== null) $on = $on && in_array($k, $lic, true);
            if ($foundationOnly) $on = false;
            $out[$k] = $on;
        }
        $again = true;   // dependencies: a module needs every module in depends, and at least one of needs_any
        while ($again) {
            $again = false;
            foreach (self::modules() as $k => $m) {
                if (!$out[$k]) continue;
                $ok = !array_filter($m['depends'], static fn ($d) => empty($out[$d])) && (!$m['needs_any'] || array_filter($m['needs_any'], static fn ($d) => !empty($out[$d])));
                if (!$ok) { $out[$k] = false; $again = true; }
            }
        }
        return self::$cache[$tenantId] = $out;
    }

    public static function flush(int $tenantId): void { unset(self::$cache[$tenantId], self::$reqCache[$tenantId]); }

    public static function allows(?int $tenantId, string $permission): bool
    {
        $need = self::modulesFor($permission);
        if (!$need || !$tenantId) return true;
        $s = self::state($tenantId);
        foreach ($need as $m) if (!empty($s[$m])) return true;
        return false;
    }

    /** A module is on and, when the licence restricts the module's features, the feature is listed. */
    public static function feature(?int $tenantId, string $module, string $feature): bool
    {
        if (!$tenantId) return true;
        if (empty(self::state($tenantId)[$module])) return false;
        $f = Licence::features($tenantId);
        return !isset($f[$module]) || in_array($feature, $f[$module], true);
    }

    /** Separation of duties (per company, off by default): risk acceptance and snapshot sign-off need a different person from the one who prepared them. */
    public static function separation(int $tenantId): bool { return (bool)Db::val('SELECT separation_of_duties FROM tenants WHERE id = ?', [$tenantId]); }

    /** True when the module is on for the company. */
    public static function moduleOn(?int $tenantId, string $module): bool { return !$tenantId || !empty(self::state($tenantId)[$module]); }

    /** Which module an asset in this state belongs to: managed -> asset_management, discovered and ignored -> asset_discovery. */
    public static function stateModule(string $state): string { return $state === 'managed' ? 'asset_management' : 'asset_discovery'; }

    public static function stateAllowed(?int $tenantId, string $state): bool { return self::moduleOn($tenantId, self::stateModule($state)); }

    /** @return list<string> asset states the company may see */
    public static function visibleStates(?int $tenantId): array
    {
        $out = [];
        if (self::moduleOn($tenantId, 'asset_management')) $out[] = 'managed';
        if (self::moduleOn($tenantId, 'asset_discovery')) { $out[] = 'discovered'; $out[] = 'ignored'; }
        return $out;
    }

    /** Agent scan categories the company's licence covers (each module lists the categories it owns in config/modules.php). @return list<string> */
    public static function scanCategories(?int $tenantId): array
    {
        $out = [];
        foreach (self::modules() as $k => $m) if (self::moduleOn($tenantId, $k)) foreach ($m['scan'] as $c) $out[$c] = true;
        return array_keys($out);
    }

    /** The licence feature a console path belongs to, as [module, feature], or null. */
    public static function featureForPath(string $path): ?array
    {
        if (!preg_match('#/(?:export/)?(compliance|privacy|incidents|risks|snapshots?)(?:/|$)#', $path, $m)) return null;
        return ['compliance', ['compliance' => 'frameworks', 'privacy' => 'privacy', 'incidents' => 'incidents', 'risks' => 'risks', 'snapshot' => 'evidence_packs', 'snapshots' => 'evidence_packs'][$m[1]]];
    }

    /** The company a console user is working in (platform administrators: the selected one); null if none. */
    public static function tenantOf(array $u): ?int
    {
        $t = $u['role'] === 'super_admin' ? (int)($_SESSION['tenant_id'] ?? 0) : (int)($u['tenant_id'] ?? 0);
        return $t > 0 ? $t : null;
    }

    /** @param list<string> $permissions @return list<string> */
    public static function filter(array $u, array $permissions): array
    {
        $t = self::tenantOf($u);
        return array_values(array_filter($permissions, static fn ($p) => self::allows($t, $p)));
    }

    /** Admin view: every module with its switch, expiry and label. */
    public static function list(int $tenantId): array
    {
        $rows = self::switches($tenantId); $now = gmdate('Y-m-d H:i:s');
        $st = self::state($tenantId); $out = []; $lic = Licence::allowedModules($tenantId); $req = self::required($tenantId);
        foreach (self::modules() as $k => $m) {
            $own = $rows[$k] ?? null; $switchOn = self::switchOn($own, $now);
            $out[] = ['module' => $k, 'label' => $m['label'], 'about' => $m['about'], 'pack' => $m['pack'], 'enabled' => $switchOn,
                'expires_at' => $own['expires_at'] ?? null, 'active' => $st[$k],
                'by_licence' => $switchOn && (($lic !== null && !in_array($k, $lic, true)) || ($lic === null && $req))];
        }
        return $out;
    }

    /** Sets a switch. The module may be named with a current key, or with a 2.3.x name, which sets every module that replaced it. */
    public static function set(int $tenantId, string $module, bool $enabled, ?string $expires, string $by): void
    {
        if (!isset(self::modules()[$module])) {
            if (!isset(self::legacyMap()[$module])) throw new ApiException(422, 'validation_failed', 'Unknown module.', ['module' => 'invalid']);
            foreach (self::legacyMap()[$module] as $k) self::set($tenantId, $k, $enabled, $expires, $by);
            return;
        }
        if ($expires !== null && $expires !== '') {
            $ts = strtotime($expires . ' UTC');
            if ($ts === false) throw new ApiException(422, 'validation_failed', 'Invalid expiry date.', ['expires_at' => 'invalid']);
            $expires = gmdate('Y-m-d 23:59:59', $ts);
        } else $expires = null;
        Db::run('INSERT INTO tenant_modules (tenant_id, module, enabled, expires_at, updated_by) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), expires_at = VALUES(expires_at), updated_by = VALUES(updated_by)',
            [$tenantId, $module, $enabled ? 1 : 0, $expires, $by]);
        unset(self::$cache[$tenantId]);
    }
}
