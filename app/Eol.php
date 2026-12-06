<?php
declare(strict_types=1);

namespace Saip;

/** Warranty, device end-of-life and operating-system / software end-of-support, for the Warranty & End-of-life page, report and alerts. */
final class Eol
{
    private const LIVE = "state = 'managed' AND lifecycle_status NOT IN ('disposed','retired')";

    /** Company entries first (they win), then the bundled reference dates. @return list<array{id:?int,kind:string,pattern:string,label:string,eol_date:string,builtin:bool}> */
    public static function entries(int $tenant): array
    {
        $out = [];
        foreach (Db::all('SELECT id, kind, pattern, label, eol_date FROM eol_entries WHERE tenant_id = ? ORDER BY eol_date', [$tenant]) as $r) $out[] = ['id' => (int)$r['id'], 'kind' => $r['kind'], 'pattern' => $r['pattern'], 'label' => $r['label'], 'eol_date' => $r['eol_date'], 'builtin' => false];
        foreach (require SAIP_ROOT . '/config/eol.php' as [$k, $p, $l, $d]) $out[] = ['id' => null, 'kind' => $k, 'pattern' => $p, 'label' => $l, 'eol_date' => $d, 'builtin' => true];
        return $out;
    }

    private static function hit(string $pattern, string $value): bool
    {
        foreach (explode('|', $pattern) as $a) { $a = trim($a); if ($a !== '' && stripos($value, $a) !== false) return true; }
        return false;
    }

    private static function days(string $date): int { return (int)floor((strtotime($date . ' 00:00:00 UTC') - strtotime(gmdate('Y-m-d') . ' 00:00:00 UTC')) / 86400); }

    /**
     * Everything with a date, for live managed assets:
     *  warranty  - warranty_expiry set
     *  device    - end-of-life date, or in-service/purchase date + useful life
     *  os / software - bundled or company reference dates matched against the OS name and the installed software
     * @return array{warranty:list<array>,device:list<array>,os:list<array>,software:list<array>,no_warranty:int,assets:int}
     */
    public static function overview(int $tenant): array
    {
        $live = self::LIVE;
        $rows = Db::all("SELECT id, asset_tag, hostname, asset_type, type_key, department, vendor, os_name, warranty_expiry,
                                COALESCE(end_of_life_date, IF(useful_life_months IS NOT NULL AND COALESCE(in_service_date, purchase_date) IS NOT NULL, DATE_ADD(COALESCE(in_service_date, purchase_date), INTERVAL useful_life_months MONTH), NULL)) device_eol
                         FROM assets WHERE tenant_id = ? AND $live", [$tenant]);
        $out = ['warranty' => [], 'device' => [], 'os' => [], 'software' => [], 'no_warranty' => 0, 'assets' => count($rows)];
        $ents = self::entries($tenant); $osE = array_values(array_filter($ents, static fn ($e) => $e['kind'] === 'os')); $swE = array_values(array_filter($ents, static fn ($e) => $e['kind'] === 'software'));
        $base = static fn (array $a): array => ['asset_id' => (int)$a['id'], 'asset_tag' => $a['asset_tag'], 'hostname' => $a['hostname'], 'asset_type' => $a['asset_type'], 'type_key' => $a['type_key'], 'department' => $a['department']];
        foreach ($rows as $a) {
            if ($a['warranty_expiry'] === null) $out['no_warranty']++;
            else $out['warranty'][] = $base($a) + ['vendor' => $a['vendor'], 'date' => $a['warranty_expiry'], 'days_left' => self::days($a['warranty_expiry'])];
            if ($a['device_eol'] !== null) $out['device'][] = $base($a) + ['date' => $a['device_eol'], 'days_left' => self::days($a['device_eol'])];
            if ($a['os_name']) foreach ($osE as $e) if (self::hit($e['pattern'], $a['os_name'])) { $out['os'][] = $base($a) + ['product' => $e['label'], 'detail' => $a['os_name'], 'date' => $e['eol_date'], 'days_left' => self::days($e['eol_date']), 'custom' => !$e['builtin']]; break; }
        }
        if ($swE) {
            $byId = []; foreach ($rows as $a) $byId[(int)$a['id']] = $a;
            $seen = [];
            foreach (Db::all('SELECT s.asset_id, s.name, s.version FROM asset_software s JOIN assets a ON a.id = s.asset_id WHERE s.tenant_id = ? AND s.is_active = 1 AND a.' . str_replace(' AND ', ' AND a.', self::LIVE), [$tenant]) as $s) {
                $a = $byId[(int)$s['asset_id']] ?? null; if (!$a) continue;
                foreach ($swE as $e) if (self::hit($e['pattern'], (string)$s['name'])) {
                    $k = $s['asset_id'] . '|' . $e['label']; if (isset($seen[$k])) break; $seen[$k] = true;
                    $out['software'][] = $base($a) + ['product' => $e['label'], 'detail' => trim($s['name'] . ' ' . $s['version']), 'date' => $e['eol_date'], 'days_left' => self::days($e['eol_date']), 'custom' => !$e['builtin']];
                    break;
                }
            }
        }
        foreach (['warranty', 'device', 'os', 'software'] as $k) usort($out[$k], static fn ($x, $y) => $x['days_left'] <=> $y['days_left']);
        return $out;
    }

    /** Counts for tiles: expired, within 30, within 90 (warranty); passed / within 180 for the others. */
    public static function summary(array $o): array
    {
        $c = static fn (array $rows, callable $f): int => count(array_filter($rows, $f));
        $dist = static fn (array $rows): int => count(array_unique(array_column(array_filter($rows, static fn ($r) => $r['days_left'] < 0), 'asset_id')));
        return [
            'assets' => $o['assets'], 'no_warranty' => $o['no_warranty'],
            'unsupported_assets' => count(array_unique(array_merge(array_column(array_filter($o['os'], static fn ($r) => $r['days_left'] < 0), 'asset_id'), array_column(array_filter($o['software'], static fn ($r) => $r['days_left'] < 0), 'asset_id')))),
            'warranty_expired' => $c($o['warranty'], static fn ($r) => $r['days_left'] < 0),
            'warranty_30' => $c($o['warranty'], static fn ($r) => $r['days_left'] >= 0 && $r['days_left'] <= 30),
            'warranty_90' => $c($o['warranty'], static fn ($r) => $r['days_left'] > 30 && $r['days_left'] <= 90),
            'device_eol_passed' => $c($o['device'], static fn ($r) => $r['days_left'] < 0),
            'device_eol_180' => $c($o['device'], static fn ($r) => $r['days_left'] >= 0 && $r['days_left'] <= 180),
            'os_unsupported' => $dist($o['os']), 'os_180' => $c($o['os'], static fn ($r) => $r['days_left'] >= 0 && $r['days_left'] <= 180),
            'software_unsupported' => $dist($o['software']), 'software_180' => $c($o['software'], static fn ($r) => $r['days_left'] >= 0 && $r['days_left'] <= 180),
        ];
    }

    /** Alerts due now: [key, type, stage, row]. A key is stable per asset, item and stage, so each stage alerts once. */
    public static function dueAlerts(array $o): array
    {
        $out = [];
        $stage = static function (string $kind, int $d): ?string {
            return match ($kind) { 'warranty' => $d < 0 ? 'ended' : ($d <= 30 ? '30d' : null), 'device' => $d < 0 ? 'ended' : ($d <= 90 ? '90d' : null), default => $d < 0 ? 'ended' : ($d <= 180 ? '180d' : null) };
        };
        foreach (['warranty', 'device', 'os', 'software'] as $kind) foreach ($o[$kind] as $r) {
            $st = $stage($kind, $r['days_left']); if ($st === null) continue;
            $out[] = ['key' => "$kind:{$r['asset_id']}:" . ($r['product'] ?? '') . ":$st", 'kind' => $kind, 'stage' => $st, 'row' => $r];
        }
        return $out;
    }

    public static function checkEntry(array $b): array
    {
        $kind = (string)($b['kind'] ?? ''); $pat = trim((string)($b['pattern'] ?? '')); $label = trim((string)($b['label'] ?? '')); $date = (string)($b['eol_date'] ?? '');
        $err = [];
        if (!in_array($kind, ['os', 'software'], true)) $err['kind'] = 'invalid';
        if ($pat === '' || mb_strlen($pat) > 200) $err['pattern'] = 'required';
        if ($label === '' || mb_strlen($label) > 120) $err['label'] = 'required';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !checkdate((int)substr($date, 5, 2), (int)substr($date, 8, 2), (int)substr($date, 0, 4))) $err['eol_date'] = 'use YYYY-MM-DD';
        if ($err) throw new ApiException(422, 'validation_failed', 'Check the entry: ' . implode('; ', array_map(static fn ($k, $v) => "$k $v", array_keys($err), $err)), $err);
        return [$kind, $pat, $label, $date];
    }
}
