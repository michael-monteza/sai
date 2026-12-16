<?php
declare(strict_types=1);

namespace Saip;

/** Saved report definitions (Release C4): a catalogue report, the columns to keep, filters, a sort and a row limit. Runs on the rows the catalogue already produces, so no new data path. */
final class ReportBuilder
{
    public const OPS = ['contains' => 'contains', 'equals' => 'equals', 'not_equals' => 'does not equal', 'gt' => 'is more than', 'lt' => 'is less than', 'empty' => 'is empty', 'not_empty' => 'is not empty'];
    public const MAX_ROWS = 1000;
    public const MAX_FILTERS = 5;

    /** The extra permission a catalogue report needs on top of reports.read, or null. */
    public static function permission(string $base): ?string
    {
        return ['compliance-controls' => 'compliance.read', 'compliance-crosswalk' => 'compliance.read', 'compliance-evidence' => 'compliance.read', 'incident-log' => 'compliance.read', 'risk-register' => 'compliance.read', 'privacy-inventory' => 'compliance.read', 'privacy-assessments' => 'compliance.read', 'privacy-vendors' => 'compliance.read', 'certificate-expiry' => 'assets.security.read', 'privileged-services' => 'assets.security.read', 'exposed-ports' => 'assets.security.read', 'local-administrators' => 'assets.identity.read', 'asset-value-by-department' => 'assets.financial.read'][$base] ?? null;
    }

    public static function allowed(string $role, string $base): bool
    {
        $need = self::permission($base);
        return $need === null || Security\Rbac::can($role, $need);
    }

    /** Validate and normalise a definition from the browser. Throws ApiException(422). @return array<string,mixed> */
    public static function clean(array $b): array
    {
        $cat = Reports::catalog(); $base = (string)($b['base'] ?? '');
        if (!isset($cat[$base])) throw new ApiException(422, 'invalid', 'Choose a report to build on.');
        $all = array_keys($cat[$base][2]);
        $cols = array_values(array_unique(array_filter(array_map('strval', (array)($b['columns'] ?? [])), static fn ($c) => in_array($c, $all, true))));
        if (!$cols) throw new ApiException(422, 'invalid', 'Keep at least one column.');
        $filters = [];
        foreach (array_slice((array)($b['filters'] ?? []), 0, self::MAX_FILTERS) as $f) {
            if (!is_array($f) || empty($f['col'])) continue;
            if (!in_array($f['col'], $all, true)) throw new ApiException(422, 'invalid', 'A filter uses a column this report does not have.');
            $op = (string)($f['op'] ?? ''); if (!isset(self::OPS[$op])) throw new ApiException(422, 'invalid', 'Unknown filter condition.');
            $v = mb_substr(trim((string)($f['value'] ?? '')), 0, 100);
            if (in_array($op, ['gt', 'lt'], true) && !is_numeric($v)) throw new ApiException(422, 'invalid', 'A "more than / less than" filter needs a number.');
            $filters[] = ['col' => (string)$f['col'], 'op' => $op, 'value' => $v];
        }
        $sort = (string)($b['sort_col'] ?? ''); if ($sort !== '' && !in_array($sort, $all, true)) throw new ApiException(422, 'invalid', 'Cannot sort by that column.');
        $dir = ($b['sort_dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        $limit = max(1, min(self::MAX_ROWS, (int)($b['row_limit'] ?? 500)));
        return ['base' => $base, 'columns' => $cols, 'filters' => $filters, 'sort_col' => $sort ?: null, 'sort_dir' => $dir, 'row_limit' => $limit, 'days' => Reports::days($b['days'] ?? 30)];
    }

    private static function match(array $row, array $f): bool
    {
        $v = $row[$f['col']] ?? null; $s = $v === null ? '' : (string)$v; $w = $f['value'];
        return match ($f['op']) {
            'contains' => $w === '' || stripos($s, $w) !== false,
            'equals' => strcasecmp($s, $w) === 0,
            'not_equals' => strcasecmp($s, $w) !== 0,
            'gt' => is_numeric($s) && (float)$s > (float)$w,
            'lt' => is_numeric($s) && (float)$s < (float)$w,
            'empty' => $s === '',
            'not_empty' => $s !== '',
            default => true,
        };
    }

    /** Run a saved definition (row from saved_reports). @return array{title:string,columns:array<string,string>,rows:list<array>,total:int} */
    public static function run(array $def, int $t): array
    {
        $cat = Reports::catalog(); $base = $def['base'];
        if (!isset($cat[$base])) return ['title' => $def['name'], 'columns' => [], 'rows' => [], 'total' => 0];
        $filters = is_array($def['filters']) ? $def['filters'] : (json_decode((string)$def['filters'], true) ?: []);
        $keep = is_array($def['columns']) ? $def['columns'] : (json_decode((string)$def['columns'], true) ?: []);
        $rows = array_values(array_filter(Reports::rows($base, $t, (int)$def['days']), static function ($r) use ($filters) { foreach ($filters as $f) if (!self::match($r, $f)) return false; return true; }));
        if (!empty($def['sort_col'])) {
            $k = $def['sort_col']; $dir = $def['sort_dir'] === 'desc' ? -1 : 1;
            usort($rows, static function ($a, $b) use ($k, $dir) { $x = $a[$k] ?? ''; $y = $b[$k] ?? ''; return $dir * (is_numeric($x) && is_numeric($y) ? (float)$x <=> (float)$y : strcasecmp((string)$x, (string)$y)); });
        }
        $total = count($rows); $cols = [];
        foreach ($keep as $c) if (isset($cat[$base][2][$c])) $cols[$c] = $cat[$base][2][$c];
        $out = array_map(static fn ($r) => array_intersect_key($r, $cols) + ($r['asset_id'] ?? null ? ['asset_id' => $r['asset_id']] : []), array_slice($rows, 0, (int)$def['row_limit']));
        return ['title' => $def['name'], 'columns' => $cols, 'rows' => $out, 'total' => $total];
    }

    /** What a tile shows. @return array{value:?float,rows:list<array>,columns:array<string,string>,total:int} */
    public static function tile(array $tile, array $def, int $t): array
    {
        $r = self::run(['row_limit' => self::MAX_ROWS, 'columns' => array_keys(Reports::catalog()[$def['base']][2] ?? [])] + $def, $t);
        if ($tile['kind'] === 'sum') {
            $sum = 0.0; foreach ($r['rows'] as $x) { $v = $x[$tile['col']] ?? null; if (is_numeric($v)) $sum += (float)$v; }
            return ['value' => $sum, 'rows' => [], 'columns' => [], 'total' => $r['total']];
        }
        if ($tile['kind'] === 'table') { $cols = array_slice($r['columns'], 0, 3, true); return ['value' => null, 'rows' => array_map(static fn ($x) => array_intersect_key($x, $cols), array_slice($r['rows'], 0, 5)), 'columns' => $cols, 'total' => $r['total']]; }
        return ['value' => (float)$r['total'], 'rows' => [], 'columns' => [], 'total' => $r['total']];
    }
}
