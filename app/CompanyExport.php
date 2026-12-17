<?php
declare(strict_types=1);

namespace Saip;

/**
 * Everything a company owns, as one zip of JSON files plus a manifest (counts and a SHA-256 per file). Used for the trial wrap-up, "export and close", the safety copy
 * before a clean start, and customer self-service. Never included: password hashes, API keys and tokens, enrollment keys, integration secrets and licence files
 * (columns whose name looks like a secret are removed from every table; whole tables that only hold secrets are left out).
 */
final class CompanyExport
{
    public const MAX_ROWS = 100000;
    /** Tables that are secrets or machinery, never exported. */
    private const SKIP = ['api_tokens', 'integrations', 'event_outbox', 'tenant_licences', 'integration_deliveries', 'rate_limits', 'schema_migrations'];
    /** Child tables without their own tenant_id: exported through their parent. */
    private const CHILD = ['asset_patches' => 'assets', 'asset_inventory_items' => 'assets', 'asset_scan_status' => 'assets', 'collector_heartbeats' => 'collectors'];
    private const SECRET_COLUMN = '/(password|secret|token|key_hash|api_key|_enc$|_key$|signature|google_sub)/i';

    /** @return list<string> tables that carry the company id */
    public static function tables(): array
    {
        $out = [];
        foreach (Db::all("SELECT DISTINCT TABLE_NAME t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'tenant_id' ORDER BY TABLE_NAME") as $r) if (!in_array($r['t'], self::SKIP, true) && $r['t'] !== 'tenants') $out[] = $r['t'];
        return $out;
    }

    private static function rows(string $table, int $t): array
    {
        $cols = array_values(array_filter(array_column(Db::all('SELECT COLUMN_NAME c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$table]), 'c'), static fn ($c) => !preg_match(self::SECRET_COLUMN, $c)));
        $list = implode(', ', array_map(static fn ($c) => "x.`$c`", $cols)); $lim = self::MAX_ROWS + 1;
        if (isset(self::CHILD[$table])) {
            $parent = self::CHILD[$table]; $fk = $parent === 'assets' ? 'asset_id' : 'collector_id';
            $rows = Db::all("SELECT $list FROM `$table` x JOIN `$parent` p ON p.id = x.$fk WHERE p.tenant_id = ? LIMIT $lim", [$t]);
        } else $rows = Db::all("SELECT $list FROM `$table` x WHERE x.tenant_id = ? LIMIT $lim", [$t]);
        return $rows;
    }

    /** @return array{zip:string,manifest:array<string,mixed>} */
    public static function build(int $t, string $by): array
    {
        $tenant = Db::one('SELECT id, name, slug, privacy_role, status, created_at FROM tenants WHERE id = ?', [$t]) ?? throw new ApiException(404, 'not_found', 'Unknown company.');
        $files = []; $manifest = ['company' => $tenant['name'], 'exported_at_utc' => gmdate('Y-m-d\TH:i:s\Z'), 'exported_by' => $by, 'app_version' => Installer::version(), 'tables' => []];
        $names = array_merge(self::tables(), array_keys(self::CHILD));
        foreach ($names as $table) {
            $rows = self::rows($table, $t); $trunc = count($rows) > self::MAX_ROWS; if ($trunc) array_pop($rows);
            if (!$rows) continue;
            $json = json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT);
            $files["data/$table.json"] = $json;
            $manifest['tables'][$table] = ['rows' => count($rows), 'truncated' => $trunc, 'sha256' => hash('sha256', $json)];
        }
        $users = Db::all('SELECT username, display_name, email, role, active, last_login FROM admin_users WHERE tenant_id = ? ORDER BY username', [$t]);   // names and roles only
        $files['data/users.json'] = json_encode($users, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $manifest['tables']['users'] = ['rows' => count($users), 'truncated' => false, 'sha256' => hash('sha256', $files['data/users.json'])];
        $files['data/company.json'] = json_encode($tenant, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $manifest['excluded'] = 'password hashes, API keys and tokens, enrollment keys, integration secrets, licence files';
        $files['manifest.json'] = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $dir = 'argus-export-' . preg_replace('/[^a-z0-9-]/', '', (string)$tenant['slug']) . '-' . gmdate('Ymd');
        $zip = []; foreach ($files as $n => $c) $zip["$dir/$n"] = $c;
        return ['zip' => \Saip\Xlsx::zip($zip), 'manifest' => $manifest, 'name' => "$dir.zip"];
    }
}
