<?php
declare(strict_types=1);

namespace Saip;

/**
 * Network connections summarised per device, and the dependency edges derived from them.
 *
 * Rule (same as the asset Review Queue): an address is matched only within one company, and only when exactly one other asset owns it.
 * An address that belongs to several assets, or to none, stays unmatched; nothing is guessed. Edges are never deleted automatically:
 * an edge that stops appearing turns stale (STALE_DAYS) and stays visible until a person removes the asset.
 */
final class Dependencies
{
    public const RETENTION_DAYS = 30;   // connection rows older than this are removed
    public const STALE_DAYS = 14;       // an edge not seen for this long is shown as stale
    private const MAX_ROWS = 500;       // per upload

    /** Cleans connection rows from an agent. Loopback, unspecified and link-local addresses are dropped. @return list<array<string,mixed>> */
    public static function clean(mixed $rows): array
    {
        $out = [];
        foreach (array_slice(is_array($rows) ? $rows : [], 0, self::MAX_ROWS * 2) as $r) {
            if (!is_array($r)) continue;
            $ip = is_string($r['remote_address'] ?? null) ? trim($r['remote_address']) : '';
            if (!filter_var($ip, FILTER_VALIDATE_IP) || self::ignorable($ip)) continue;
            $port = is_numeric($r['remote_port'] ?? null) ? (int)$r['remote_port'] : 0; if ($port < 1 || $port > 65535) continue;
            $proc = trim(preg_replace('/[\x00-\x1F]/', '', (string)($r['process_name'] ?? '')) ?? '');
            $proto = strtoupper(is_string($r['protocol'] ?? null) ? substr($r['protocol'], 0, 5) : 'TCP'); if (!in_array($proto, ['TCP', 'UDP'], true)) $proto = 'TCP';
            $key = "$proc|$ip|$port|$proto";
            $n = is_numeric($r['count'] ?? null) ? max(1, min(100000, (int)$r['count'])) : 1;
            $out[$key] = ['process_name' => mb_substr($proc, 0, 100), 'remote_address' => $ip, 'remote_port' => $port, 'protocol' => $proto, 'count' => ($out[$key]['count'] ?? 0) + $n];
            if (count($out) >= self::MAX_ROWS) break;
        }
        return array_values($out);
    }

    private static function ignorable(string $ip): bool
    {
        return $ip === '::1' || $ip === '::' || $ip === '0.0.0.0' || str_starts_with($ip, '127.') || str_starts_with($ip, '169.254.') || stripos($ip, 'fe80:') === 0
            || str_starts_with($ip, '224.') || str_starts_with($ip, '239.') || stripos($ip, 'ff') === 0 && str_contains($ip, ':') || $ip === '255.255.255.255';
    }

    /** address => asset id for addresses that exactly one asset of the company owns. */
    public static function ipOwners(int $tenant): array
    {
        $seen = [];
        foreach (Db::all("SELECT i.asset_id, i.detail FROM asset_inventory_items i JOIN assets a ON a.id = i.asset_id WHERE a.tenant_id = ? AND i.kind = 'network' AND a.state <> 'ignored'", [$tenant]) as $r) {
            $d = json_decode((string)$r['detail'], true);
            foreach (preg_split('/[,\s]+/', (string)($d[1] ?? '')) ?: [] as $ip) if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) $seen[$ip][(int)$r['asset_id']] = true;
        }
        $own = [];
        foreach ($seen as $ip => $ids) if (count($ids) === 1) $own[$ip] = (int)array_key_first($ids);
        return $own;
    }

    /** Stores the summarised connections of one device and derives edges to other known devices. Returns counts. */
    public static function record(int $tenant, int $assetId, array $rows, string $now): array
    {
        $st = Db::pdo()->prepare('INSERT INTO asset_connections (tenant_id, asset_id, process_name, remote_address, remote_port, protocol, first_seen, last_seen, seen_count) VALUES (?,?,?,?,?,?,?,?,1)
                                  ON DUPLICATE KEY UPDATE last_seen = VALUES(last_seen), seen_count = seen_count + 1');
        foreach ($rows as $r) $st->execute([$tenant, $assetId, $r['process_name'], $r['remote_address'], $r['remote_port'], $r['protocol'], $now, $now]);
        Db::run('DELETE FROM asset_connections WHERE asset_id = ? AND last_seen < DATE_SUB(?, INTERVAL ' . self::RETENTION_DAYS . ' DAY)', [$assetId, $now]);
        $own = self::ipOwners($tenant); $edges = 0; $unmatched = 0;
        $es = Db::pdo()->prepare('INSERT INTO dependency_edges (tenant_id, from_asset_id, to_asset_id, port, protocol, process_name, source, confidence, first_seen, last_seen, seen_count) VALUES (?,?,?,?,?,?,\'observed\',90,?,?,1)
                                  ON DUPLICATE KEY UPDATE process_name = VALUES(process_name), last_seen = VALUES(last_seen), seen_count = seen_count + 1');
        foreach ($rows as $r) {
            $to = $own[$r['remote_address']] ?? null;
            if ($to === null) { $unmatched++; continue; }
            if ($to === $assetId) continue;
            $es->execute([$tenant, $assetId, $to, $r['remote_port'], $r['protocol'], $r['process_name'], $now, $now]); $edges++;
        }
        return ['connections' => count($rows), 'edges' => $edges, 'unmatched' => $unmatched];
    }

    /** @return array{depends_on:list<array>,depended_by:list<array>} observed edges plus manual "depends on" relationships, with a stale flag */
    public static function neighbours(int $tenant, int $assetId): array
    {
        $cut = 'DATEDIFF(UTC_TIMESTAMP(), e.last_seen) > ' . self::STALE_DAYS;
        $base = 'SELECT e.id, e.port, e.protocol, e.process_name, e.source, e.confidence, e.last_seen, e.seen_count, ' . $cut . ' AS stale, a.id AS asset_id, a.hostname, a.asset_tag FROM dependency_edges e JOIN assets a ON a.id = %s WHERE e.tenant_id = ? AND %s = ? ORDER BY a.hostname, e.port';
        $fmt = static fn (array $r, string $src) => ['asset_id' => (int)$r['asset_id'], 'hostname' => $r['hostname'], 'asset_tag' => $r['asset_tag'], 'port' => (int)$r['port'], 'protocol' => $r['protocol'], 'process' => $r['process_name'], 'source' => $src, 'confidence' => (int)$r['confidence'], 'last_seen' => $r['last_seen'], 'stale' => (bool)$r['stale'], 'count' => (int)$r['seen_count']];
        $out = ['depends_on' => [], 'depended_by' => []];
        foreach (Db::all(sprintf($base, 'e.to_asset_id', 'e.from_asset_id'), [$tenant, $assetId]) as $r) $out['depends_on'][] = $fmt($r, $r['source']);
        foreach (Db::all(sprintf($base, 'e.from_asset_id', 'e.to_asset_id'), [$tenant, $assetId]) as $r) $out['depended_by'][] = $fmt($r, $r['source']);
        foreach (Db::all("SELECT r.from_asset_id, r.to_asset_id, a.id AS asset_id, a.hostname, a.asset_tag FROM asset_relationships r JOIN assets a ON a.id = IF(r.from_asset_id = ?, r.to_asset_id, r.from_asset_id)
                          WHERE r.tenant_id = ? AND r.rel_type = 'depends_on' AND (r.from_asset_id = ? OR r.to_asset_id = ?)", [$assetId, $tenant, $assetId, $assetId]) as $r) {
            $m = ['asset_id' => (int)$r['asset_id'], 'hostname' => $r['hostname'], 'asset_tag' => $r['asset_tag'], 'port' => null, 'protocol' => null, 'process' => '', 'source' => 'manual', 'confidence' => 100, 'last_seen' => null, 'stale' => false, 'count' => 0];
            $out[(int)$r['from_asset_id'] === $assetId ? 'depends_on' : 'depended_by'][] = $m;
        }
        return $out;
    }

    /**
     * What is affected if this asset is down: everything that depends on it (observed or manual), then what depends on those, and the
     * children of a parent (for example VMs on a host). Breadth-first, so each asset shows once at its shortest distance. Bounded.
     * @return list<array{asset_id:int,hostname:string,asset_tag:?string,level:int,via:string}>
     */
    public static function impact(int $tenant, int $assetId, int $maxLevel = 4, int $maxNodes = 300): array
    {
        $edges = [];   // from => list of [to, via]   (reverse: who depends on `to`)
        foreach (Db::all('SELECT from_asset_id, to_asset_id, port, protocol FROM dependency_edges WHERE tenant_id = ?', [$tenant]) as $r) $edges[(int)$r['to_asset_id']][] = [(int)$r['from_asset_id'], 'uses port ' . $r['protocol'] . '/' . $r['port']];
        foreach (Db::all('SELECT from_asset_id, to_asset_id, rel_type FROM asset_relationships WHERE tenant_id = ?', [$tenant]) as $r) {
            if ($r['rel_type'] === 'depends_on') $edges[(int)$r['to_asset_id']][] = [(int)$r['from_asset_id'], 'depends on it (manual)'];
            else $edges[(int)$r['from_asset_id']][] = [(int)$r['to_asset_id'], 'child of it'];
        }
        $seen = [$assetId => true]; $level = [$assetId => 0]; $queue = [$assetId]; $out = [];
        while ($queue && count($out) < $maxNodes) {
            $cur = array_shift($queue);
            if ($level[$cur] >= $maxLevel) continue;
            foreach ($edges[$cur] ?? [] as [$x, $via]) {
                if (isset($seen[$x])) continue;
                $seen[$x] = true; $level[$x] = $level[$cur] + 1; $queue[] = $x; $out[] = ['asset_id' => $x, 'level' => $level[$x], 'via' => $via, 'from' => $cur];
            }
        }
        if (!$out) return [];
        $names = []; foreach (Db::all('SELECT id, hostname, asset_tag FROM assets WHERE tenant_id = ? AND id IN (' . implode(',', array_map('intval', array_column($out, 'asset_id'))) . ')', [$tenant]) as $r) $names[(int)$r['id']] = $r;
        $res = [];
        foreach ($out as $o) if (isset($names[$o['asset_id']])) $res[] = ['asset_id' => $o['asset_id'], 'hostname' => $names[$o['asset_id']]['hostname'], 'asset_tag' => $names[$o['asset_id']]['asset_tag'], 'level' => $o['level'], 'via' => $o['via']];
        return $res;
    }
}
