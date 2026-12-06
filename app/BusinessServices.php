<?php
declare(strict_types=1);

namespace Saip;

/** Business services > applications > components, the devices that run them (by role), the map, and the impact / single-point-of-failure check. */
final class BusinessServices
{
    public const KINDS = ['service' => 'Business service', 'application' => 'Application', 'component' => 'Component'];
    public const CRITICALITY = ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'critical' => 'Critical'];
    public const ROLES = ['web' => 'Web', 'application' => 'Application', 'database' => 'Database', 'cache' => 'Cache', 'messaging' => 'Messaging', 'storage' => 'Storage / files',
        'directory' => 'Directory / identity', 'network' => 'Network service', 'backup' => 'Backup', 'other' => 'Other'];
    private const CATEGORY_ROLE = ['Database' => 'database', 'Web' => 'web', 'Messaging' => 'messaging', 'Directory' => 'directory', 'Files' => 'storage', 'Infrastructure' => 'network',
        'Backup' => 'backup', 'Security' => 'directory', 'Access' => 'application', 'Management' => 'application', 'Monitoring' => 'application', 'Virtualization' => 'other'];

    public static function roleForCategory(string $category): string { return self::CATEGORY_ROLE[$category] ?? 'application'; }

    /** @return list<int> the service and all services below it */
    public static function subtree(int $tenant, int $id): array
    {
        $all = Db::all('SELECT id, parent_id FROM business_services WHERE tenant_id = ?', [$tenant]); $kids = [];
        foreach ($all as $r) $kids[(int)$r['parent_id']][] = (int)$r['id'];
        $out = [$id]; $q = [$id];
        while ($q) { $c = array_shift($q); foreach ($kids[$c] ?? [] as $k) if (!in_array($k, $out, true)) { $out[] = $k; $q[] = $k; } }
        return $out;
    }

    /** @return list<int> the service and its parents up to the top */
    public static function ancestors(int $tenant, int $id): array
    {
        $p = []; foreach (Db::all('SELECT id, parent_id FROM business_services WHERE tenant_id = ?', [$tenant]) as $r) $p[(int)$r['id']] = $r['parent_id'] === null ? null : (int)$r['parent_id'];
        $out = []; $c = $id;
        while ($c !== null && array_key_exists($c, $p) && !in_array($c, $out, true)) { $out[] = $c; $c = $p[$c]; }
        return $out;
    }

    /** A parent must be in the same company and must not be the service itself or one of its descendants. */
    public static function checkParent(int $tenant, ?int $parent, ?int $self): void
    {
        if ($parent === null) return;
        if (!Db::val('SELECT 1 FROM business_services WHERE id = ? AND tenant_id = ?', [$parent, $tenant])) throw new ApiException(422, 'validation_failed', 'Unknown parent service.', ['parent_id' => 'invalid']);
        if ($self !== null && in_array($parent, self::subtree($tenant, $self), true)) throw new ApiException(422, 'validation_failed', 'A service cannot sit below itself.', ['parent_id' => 'invalid']);
    }

    /**
     * Devices of a service (including everything below it) with role, port, process and whether the device is the only one in its role.
     * @return list<array<string,mixed>>
     */
    public static function devices(int $tenant, int $id): array
    {
        $ids = self::subtree($tenant, $id);
        $rows = Db::all('SELECT b.id, b.service_id, s.name service_name, b.asset_id, a.hostname, a.type_key, a.state, b.role, b.port, b.process, b.source, b.created_at
                         FROM service_bindings b JOIN business_services s ON s.id = b.service_id JOIN assets a ON a.id = b.asset_id
                         WHERE b.tenant_id = ? AND b.service_id IN (' . implode(',', $ids) . ') ORDER BY b.role, a.hostname', [$tenant]);
        $per = [];
        foreach ($rows as $r) $per[$r['role']][(int)$r['asset_id']] = true;
        foreach ($rows as &$r) $r['spof'] = $r['role'] !== 'other' && count($per[$r['role']]) === 1;
        unset($r);
        return $rows;
    }

    /**
     * What a device failing would do to services. outage = it is the only device in a role of that service; degraded = others remain in the role;
     * indirect = a device that depends on it (observed or manual dependency) runs the service.
     * @return list<array<string,mixed>>
     */
    public static function impact(int $tenant, int $assetId): array
    {
        $out = []; $seen = [];
        $info = static fn (int $sid) => Db::one('SELECT id, name, kind, criticality FROM business_services WHERE id = ? AND tenant_id = ?', [$sid, $tenant]);
        foreach (Db::all('SELECT service_id, role FROM service_bindings WHERE tenant_id = ? AND asset_id = ?', [$tenant, $assetId]) as $b) {
            foreach (self::ancestors($tenant, (int)$b['service_id']) as $sid) {
                $ids = self::subtree($tenant, $sid);
                $n = (int)Db::val('SELECT COUNT(DISTINCT asset_id) FROM service_bindings WHERE tenant_id = ? AND role = ? AND service_id IN (' . implode(',', $ids) . ')', [$tenant, $b['role']]);
                $level = $b['role'] !== 'other' && $n === 1 ? 'outage' : 'degraded';
                $k = $sid . ':' . $b['role'];
                if (isset($seen[$k]) || ($s = $info($sid)) === null) continue;
                $seen[$k] = true; $out[] = $s + ['level' => $level, 'role' => $b['role'], 'via' => null];
            }
        }
        $direct = array_column($out, 'id');
        foreach (Dependencies::impact($tenant, $assetId) as $dep) {
            foreach (Db::all('SELECT service_id, role FROM service_bindings WHERE tenant_id = ? AND asset_id = ?', [$tenant, $dep['asset_id']]) as $b) {
                foreach (self::ancestors($tenant, (int)$b['service_id']) as $sid) {
                    if (in_array($sid, $direct, true) || isset($seen["i$sid"]) || ($s = $info($sid)) === null) continue;
                    $seen["i$sid"] = true; $out[] = $s + ['level' => 'indirect', 'role' => $b['role'], 'via' => $dep['hostname']];
                }
            }
        }
        $rank = ['outage' => 0, 'degraded' => 1, 'indirect' => 2]; $crit = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];
        usort($out, static fn ($a, $b) => [$rank[$a['level']], $crit[$a['criticality']] ?? 9, $a['name']] <=> [$rank[$b['level']], $crit[$b['criticality']] ?? 9, $b['name']]);
        return $out;
    }

    /** Graph for one service: the service, its roles, its devices, and observed dependencies between those devices. */
    public static function map(int $tenant, int $id): array
    {
        $svc = Db::one('SELECT id, name, kind, criticality FROM business_services WHERE id = ? AND tenant_id = ?', [$id, $tenant]);
        $devs = self::devices($tenant, $id); $assetIds = array_values(array_unique(array_map('intval', array_column($devs, 'asset_id'))));
        $edges = [];
        if (count($assetIds) > 1) {
            $in = implode(',', $assetIds);
            foreach (Db::all("SELECT from_asset_id, to_asset_id, port FROM dependency_edges WHERE tenant_id = ? AND from_asset_id IN ($in) AND to_asset_id IN ($in)", [$tenant]) as $e) $edges[] = ['from' => (int)$e['from_asset_id'], 'to' => (int)$e['to_asset_id'], 'port' => $e['port'] === null ? null : (int)$e['port']];
        }
        $children = Db::all('SELECT id, name, kind FROM business_services WHERE tenant_id = ? AND parent_id = ? ORDER BY name', [$tenant, $id]);
        return ['service' => $svc, 'children' => $children, 'devices' => $devs, 'dependencies' => $edges];
    }
}
