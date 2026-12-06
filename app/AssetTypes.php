<?php
declare(strict_types=1);

namespace Saip;

/** Asset taxonomy (config/asset_types.php): categories, types, aliases and the backfill of old free-text types. */
final class AssetTypes
{
    private static ?array $cfg = null;
    private static ?array $byName = null;

    public static function config(): array { return self::$cfg ??= require SAIP_ROOT . '/config/asset_types.php'; }

    private static function norm(string $s): string { return (string)preg_replace('/[^a-z0-9]+/', '', strtolower($s)); }

    private static function index(): array
    {
        if (self::$byName !== null) return self::$byName;
        $m = [];
        foreach (self::config() as $cat => $c) foreach ($c['types'] as $key => [$label, , $aliases]) {
            foreach (array_merge([$key, $label], $aliases) as $n) $m[self::norm((string)$n)] ??= $key;
        }
        return self::$byName = $m;
    }

    /** Type key for a type name, key or alias (case and punctuation ignored); null when it matches nothing. */
    public static function resolve(?string $text): ?string
    {
        $n = self::norm((string)$text);
        return $n === '' ? null : (self::index()[$n] ?? null);
    }

    /** @return array{label:string,icon:string,category:string,category_label:string}|null */
    public static function info(?string $key): ?array
    {
        if (!$key) return null;
        foreach (self::config() as $cat => $c) if (isset($c['types'][$key])) return ['label' => $c['types'][$key][0], 'icon' => $c['types'][$key][1], 'category' => $cat, 'category_label' => $c['label']];
        return null;
    }

    public static function label(string $key): string { return self::info($key)['label'] ?? $key; }

    /** Classify rows that have no type_key yet from their free-text type. Idempotent; never changes the text of unknown types. */
    public static function backfill(int $tenantId): void
    {
        foreach (Db::all('SELECT DISTINCT asset_type FROM assets WHERE tenant_id = ? AND type_key IS NULL AND asset_type IS NOT NULL', [$tenantId]) as $r) {
            $k = self::resolve($r['asset_type']);
            if ($k) Db::run('UPDATE assets SET type_key = ?, asset_type = ? WHERE tenant_id = ? AND type_key IS NULL AND asset_type = ?', [$k, self::label($k), $tenantId, $r['asset_type']]);
        }
    }

    /** Catalog with this company's counts (assets that are not ignored). Unclassified = no type_key. */
    public static function catalog(int $tenantId): array
    {
        self::backfill($tenantId);
        $n = [];
        foreach (Db::all("SELECT type_key, COUNT(*) c FROM assets WHERE tenant_id = ? AND state <> 'ignored' GROUP BY type_key", [$tenantId]) as $r) $n[(string)$r['type_key']] = (int)$r['c'];
        $cats = [];
        foreach (self::config() as $ck => $c) {
            $types = []; $sum = 0;
            foreach ($c['types'] as $k => [$label, $icon]) { $types[] = ['key' => $k, 'label' => $label, 'icon' => $icon, 'count' => $n[$k] ?? 0]; $sum += $n[$k] ?? 0; }
            $cats[] = ['key' => $ck, 'label' => $c['label'], 'icon' => $c['icon'], 'count' => $sum, 'types' => $types];
        }
        $unclassified = $n[''] ?? 0;
        return ['categories' => $cats, 'unclassified' => $unclassified, 'total' => array_sum($n)];
    }

    /** Decide the stored pair (type_key, asset_type label) for a submitted value: a key, a name or free text. */
    public static function normalise(?string $text, ?string $key = null): array
    {
        $k = ($key !== null && $key !== '' && self::info($key)) ? $key : self::resolve($text);
        if ($k) return [$k, self::label($k)];
        return [null, ($text === null || $text === '') ? null : mb_substr($text, 0, 40)];
    }
}
