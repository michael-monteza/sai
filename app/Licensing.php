<?php
declare(strict_types=1);

namespace Saip;

/** Module licence switches per company (config/modules.php + table tenant_modules). No row = on. */
final class Licensing
{
    private static ?array $cfg = null;
    private static array $cache = [];

    public static function modules(): array { return self::$cfg ??= require SAIP_ROOT . '/config/modules.php'; }

    /** Modules that grant a permission; [] = always-on core. @return list<string> */
    public static function modulesFor(string $permission): array
    {
        $area = explode('.', $permission, 2)[0];
        $out = [];
        foreach (self::modules() as $k => $m) if (in_array($area, $m['areas'], true)) $out[] = $k;
        return $out;
    }

    /** @return array<string,bool> every module => on/off for the company */
    public static function state(int $tenantId): array
    {
        if (isset(self::$cache[$tenantId])) return self::$cache[$tenantId];
        $rows = [];
        foreach (Db::all('SELECT module, enabled, expires_at FROM tenant_modules WHERE tenant_id = ?', [$tenantId]) as $r) $rows[$r['module']] = $r;
        $now = gmdate('Y-m-d H:i:s'); $out = [];
        foreach (self::modules() as $k => $_) {
            $r = $rows[$k] ?? null;
            $out[$k] = !$r || ((int)$r['enabled'] === 1 && ($r['expires_at'] === null || $r['expires_at'] > $now));
        }
        $lic = Licence::allowedModules($tenantId);   // a signed licence file, when one is installed, narrows what the switches allow
        if ($lic !== null) foreach ($out as $k => $on) $out[$k] = $on && in_array($k, $lic, true);
        return self::$cache[$tenantId] = $out;
    }

    public static function flush(int $tenantId): void { unset(self::$cache[$tenantId]); }

    public static function allows(?int $tenantId, string $permission): bool
    {
        $need = self::modulesFor($permission);
        if (!$need || !$tenantId) return true;
        $s = self::state($tenantId);
        foreach ($need as $m) if (!empty($s[$m])) return true;
        return false;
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
        $rows = [];
        foreach (Db::all('SELECT module, enabled, expires_at FROM tenant_modules WHERE tenant_id = ?', [$tenantId]) as $r) $rows[$r['module']] = $r;
        $st = self::state($tenantId); $out = []; $lic = Licence::allowedModules($tenantId);
        foreach (self::modules() as $k => $m) $out[] = ['module' => $k, 'label' => $m['label'], 'about' => $m['about'], 'enabled' => !isset($rows[$k]) || (int)$rows[$k]['enabled'] === 1,
            'expires_at' => $rows[$k]['expires_at'] ?? null, 'active' => $st[$k], 'by_licence' => $lic !== null && !in_array($k, $lic, true)];
        return $out;
    }

    public static function set(int $tenantId, string $module, bool $enabled, ?string $expires, string $by): void
    {
        if (!isset(self::modules()[$module])) throw new ApiException(422, 'validation_failed', 'Unknown module.', ['module' => 'invalid']);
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
