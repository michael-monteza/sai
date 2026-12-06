<?php
declare(strict_types=1);

/**
 * One-time import of the old ServiceIT Inventory app into one Argus company.
 *
 *   php tools\import-inventory.php --tenant=ID --source-db=serviceit_inventory [--dry-run] [--no-admins] [--force]
 *
 * The old database must be on the same MySQL/MariaDB server (restore the .sql dump first: mysql -u root < serviceit_inventory.sql).
 * Imports machines and IT assets (as Managed assets, source "imported"), their hardware / software / security inventory, employees as the
 * holder of each asset, and lifecycle documents with their original numbers. Nothing is changed in the old database.
 * Assets that already exist in the company (same host name or serial number) are reused, not duplicated; documents with a number
 * that already exists are skipped, so running it twice is safe. Employee names and emails are personal data: run it only for the right company.
 * Windows user names ("last logged user") are not imported.
 */
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../app/bootstrap.php';

use Saip\{AssetInventory, Audit, Db, Lifecycle, Validator};

$o = getopt('', ['tenant:', 'source-db:', 'dry-run', 'no-admins', 'force']);
$tenant = (int)($o['tenant'] ?? 0); $src = (string)($o['source-db'] ?? '');
if ($tenant < 1 || !preg_match('/^[A-Za-z0-9_]{1,64}$/', $src)) { fwrite(STDERR, "Usage: php tools\\import-inventory.php --tenant=ID --source-db=NAME [--dry-run] [--no-admins] [--force]\n"); exit(2); }
$dry = isset($o['dry-run']); $admins = !isset($o['no-admins']);
$t = Db::one('SELECT id, name FROM tenants WHERE id = ?', [$tenant]);
if (!$t) { fwrite(STDERR, "No company with id $tenant.\n"); exit(2); }
if (!Db::val('SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$src])) { fwrite(STDERR, "Database `$src` was not found on this server.\n"); exit(2); }
if (!$dry && !isset($o['force']) && Db::val("SELECT 1 FROM audit_logs WHERE tenant_id = ? AND action = 'legacy_inventory_imported' LIMIT 1", [$tenant])) {
    fwrite(STDERR, "This company already had a legacy import. Use --dry-run to preview, or --force to run it again (existing assets and documents are reused).\n"); exit(3);
}
$q = fn (string $sql, array $a = []) => Db::all(str_replace('{db}', "`$src`", $sql), $a);
$has = fn (string $tbl) => (bool)Db::val('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?', [$src, $tbl]);
$c = ['assets_new' => 0, 'assets_reused' => 0, 'assets_skipped' => 0, 'inventories' => 0, 'documents' => 0, 'documents_skipped' => 0];
$warn = [];

$emp = [];
if ($has('employees')) foreach ($q('SELECT * FROM {db}.employees') as $e) {
    $emp[(int)$e['id']] = ['ref' => $e['employee_number'] ?: null, 'name' => trim(($e['first_name'] ?? '') . ' ' . ($e['last_name'] ?? '')) ?: null,
        'email' => filter_var($e['email'] ?? '', FILTER_VALIDATE_EMAIL) ?: null, 'dept' => $e['department'] ?: null, 'site' => $e['site_location'] ?: null];
}
$clip = static fn (?string $v, int $n): ?string => $v === null || trim($v) === '' ? null : mb_substr(trim($v), 0, $n);
$host = static function (?string $v, string $fallback): string {
    $h = trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '-', (string)$v), '-._');
    return Validator::computerName(substr($h, 0, 63)) ?? $fallback;
};
$find = static function (string $hostname, ?string $serial) use ($tenant): ?int {
    if ($serial !== null && ($id = Db::val('SELECT id FROM assets WHERE tenant_id = ? AND serial_number = ? LIMIT 1', [$tenant, $serial]))) return (int)$id;
    $id = Db::val('SELECT id FROM assets WHERE tenant_id = ? AND hostname = ? LIMIT 1', [$tenant, $hostname]);
    return $id ? (int)$id : null;
};
$lcMap = fn (?string $s) => array_key_exists($k = strtolower((string)$s), Lifecycle::STATUSES) ? $k : 'in_stock';
$create = function (array $a) use ($tenant, $dry, &$c): int {
    $c['assets_new']++;
    if ($dry) return 0;
    Db::run("INSERT INTO assets (tenant_id, hostname, serial_number, machine_guid, asset_type, manufacturer, model, os_name, location, notes, purchase_date, warranty_expiry, vendor, cost, department,
                employee_reference, employee_name, employee_email, state, lifecycle_status, source, state_changed_at, state_changed_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?, 'managed', ?, 'imported', UTC_TIMESTAMP(), 'legacy-import')",
        [$tenant, $a['hostname'], $a['serial'], $a['guid'] ?? null, $a['type'], $a['manufacturer'], $a['model'], $a['os'] ?? null, $a['location'], $a['notes'], $a['purchase'] ?? null, $a['warranty'] ?? null, $a['vendor'] ?? null, $a['cost'] ?? null,
         $a['dept'], $a['ref'], $a['name'], $a['email'], $a['life']]);
    return (int)Db::insertId();
};
$holder = static fn (?int $id, array $emp): array => $id && isset($emp[$id]) ? $emp[$id] : ['ref' => null, 'name' => null, 'email' => null, 'dept' => null, 'site' => null];
$dateOrNull = static fn ($v) => $v && preg_match('/^\d{4}-\d{2}-\d{2}/', (string)$v) && substr((string)$v, 0, 4) !== '0000' ? substr((string)$v, 0, 10) : null;

$mMap = []; $iMap = [];
if ($has('machines')) foreach ($q('SELECT * FROM {db}.machines ORDER BY id') as $m) {
    $hostname = $host($m['hostname'], 'MACHINE-' . $m['id']); $serial = Validator::serial($m['serial_number'] ?? null);
    $id = $find($hostname, $serial);
    if ($id) { $c['assets_reused']++; }
    else {
        $h = $holder($m['employee_id'] ? (int)$m['employee_id'] : null, $emp);
        $type = ['laptop' => 'Laptop', 'desktop' => 'Desktop', 'server' => 'Server'][strtolower((string)$m['machine_type'])] ?? 'Workstation';
        $id = $create(['hostname' => $hostname, 'serial' => $serial, 'guid' => Validator::uuid($m['machine_guid'] ?? null), 'type' => $type, 'manufacturer' => $clip($m['manufacturer'], 100), 'model' => $clip($m['model'], 150),
            'os' => $clip($m['os_name'], 100), 'location' => $clip($h['site'], 100), 'notes' => $clip($m['notes'] ?? null, 500), 'dept' => $clip($h['dept'], 100), 'ref' => $clip($h['ref'], 100), 'name' => $clip($h['name'], 150), 'email' => $h['email'],
            'life' => $lcMap($m['lifecycle_status'] ?? null)]);
    }
    $mMap[(int)$m['id']] = $id;
    // inventory
    $mid = (int)$m['id'];
    $snap = ['system' => ['hostname' => $hostname, 'manufacturer' => $m['manufacturer'], 'model' => $m['model'], 'bios_version' => $m['bios_version'], 'os_name' => $m['os_name'], 'os_version' => $m['os_version'], 'os_build' => $m['os_build'],
        'cpu' => $m['cpu'], 'cpu_cores' => $m['cpu_cores'], 'ram_mb' => $m['ram_mb'], 'domain' => $m['domain'], 'machine_type' => $m['machine_type'], 'tpm_present' => $m['tpm_present'], 'secure_boot_enabled' => $m['secure_boot_enabled']]];
    $tab = fn (string $name, string $where = '') => $has($name) ? $q("SELECT * FROM {db}.$name WHERE machine_id = ? $where", [$mid]) : [];
    $snap['software'] = $tab('machine_software', 'AND is_active = 1'); $snap['patches'] = $tab('machine_patches', 'AND is_active = 1'); $snap['disks'] = $tab('machine_disks');
    $snap['network'] = $tab('machine_network'); $snap['bitlocker'] = $tab('machine_bitlocker'); $snap['antivirus'] = $tab('machine_antivirus');
    $snap['firewall'] = $tab('machine_firewall_profiles'); $snap['listening_ports'] = $tab('machine_listening_ports');
    if ($admins) $snap['local_admins'] = $tab('machine_local_admins', 'AND is_active = 1');
    try {
        $n = AssetInventory::normalize($snap);
        if (!$dry && $id) AssetInventory::store($tenant, $id, $n, 'legacy');
        $c['inventories']++;
    } catch (Throwable $e) { $warn[] = "machine $hostname: no inventory ({$e->getMessage()})"; }
}
if ($has('it_assets')) foreach ($q('SELECT * FROM {db}.it_assets ORDER BY id') as $a) {
    $hostname = $host($a['asset_tag'] ?: $a['serial_number'], 'ASSET-' . $a['id']); $serial = Validator::serial($a['serial_number'] ?? null);
    $id = $find($hostname, $serial);
    if (!$id && Db::val('SELECT 1 FROM assets WHERE tenant_id = ? AND hostname = ?', [$tenant, $hostname])) $hostname = $host($hostname . '-' . $a['id'], 'ASSET-' . $a['id']);
    if ($id) { $c['assets_reused']++; }
    else {
        $h = $holder($a['employee_id'] ? (int)$a['employee_id'] : null, $emp);
        $disp = in_array($a['status'], ['disposed', 'retired'], true) && !in_array(strtolower((string)$a['lifecycle_status']), ['disposed', 'retired'], true) ? $a['status'] : $a['lifecycle_status'];
        $id = $create(['hostname' => $hostname, 'serial' => $serial, 'type' => $clip($a['asset_type'], 40) ?? 'Other', 'manufacturer' => $clip($a['manufacturer'], 100), 'model' => $clip($a['model'], 150), 'location' => $clip($a['location'] ?: $h['site'], 100),
            'notes' => $clip(trim(($a['description'] ?? '') . ' ' . ($a['notes'] ?? '')), 500), 'purchase' => $dateOrNull($a['purchase_date']), 'warranty' => $dateOrNull($a['warranty_expiry']), 'vendor' => $clip($a['vendor'], 150),
            'cost' => is_numeric($a['cost']) ? $a['cost'] : null, 'dept' => $clip($h['dept'], 100), 'ref' => $clip($h['ref'], 100), 'name' => $clip($h['name'], 150), 'email' => $h['email'], 'life' => $lcMap($disp)]);
    }
    $iMap[(int)$a['id']] = $id;
}

// lifecycle documents
if ($has('asset_lifecycle_events')) foreach ($q('SELECT * FROM {db}.asset_lifecycle_events ORDER BY id') as $e) {
    $type = (string)$e['event_type'];
    if (!isset(Lifecycle::TYPES[$type]) || !preg_match('/^[A-Z]{3}-(\d{4})-(\d+)$/', (string)$e['document_number'], $m)) { $c['documents_skipped']++; $warn[] = 'document ' . $e['document_number'] . ': unknown type or number'; continue; }
    if (Db::val('SELECT 1 FROM lifecycle_documents WHERE tenant_id = ? AND document_number = ?', [$tenant, $e['document_number']])) { $c['documents_skipped']++; continue; }
    $from = $holder($e['from_employee_id'] ? (int)$e['from_employee_id'] : null, $emp); $to = $holder($e['to_employee_id'] ? (int)$e['to_employee_id'] : null, $emp);
    $items = [];
    if ($e['asset_id'] && $e['asset_scope']) { $aid = ($e['asset_scope'] === 'machine' ? $mMap : $iMap)[(int)$e['asset_id']] ?? null; if ($aid) $items[] = $aid; }
    foreach ($has('asset_lifecycle_event_items') ? $q('SELECT * FROM {db}.asset_lifecycle_event_items WHERE event_id = ?', [(int)$e['id']]) : [] as $it) {
        $aid = ($it['asset_scope'] === 'machine' ? $mMap : $iMap)[(int)$it['asset_id']] ?? null; if ($aid) $items[] = $aid;
    }
    $items = array_values(array_unique($items));
    $c['documents']++;
    if ($dry) continue;
    Db::run('INSERT INTO lifecycle_documents (tenant_id, doc_type, doc_year, seq, document_number, event_date, from_reference, from_name, from_email, to_reference, to_name, to_email, from_location, to_location, condition_rating, accessories, notes,
                pullout_valid_from, pullout_valid_to, disposal_reason, salvage_value, releasing_officer, approving_officer, security_officer, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$tenant, $type, (int)$m[1], (int)$m[2], $e['document_number'], $dateOrNull($e['event_date']) ?? gmdate('Y-m-d'), $clip($from['ref'], 100), $clip($from['name'], 150), $from['email'], $clip($to['ref'], 100), $clip($to['name'], 150), $to['email'],
         $clip($e['from_location'], 100), $clip($e['to_location'], 100), $clip($e['condition_rating'], 30), $clip($e['accessories'], 500), $clip($e['notes'], 1000), $dateOrNull($e['pullout_valid_from']), $dateOrNull($e['pullout_valid_to']),
         $clip($e['disposal_reason'], 150), is_numeric($e['salvage_value']) ? $e['salvage_value'] : null, $clip($e['releasing_officer'], 150), $clip($e['approving_officer'], 150), $clip($e['security_officer'], 150), 'legacy-import', $e['created_at'] ?: gmdate('Y-m-d H:i:s')]);
    $docId = Db::insertId();
    foreach ($items as $aid) {
        $a = Db::one('SELECT hostname, serial_number, asset_type FROM assets WHERE id = ?', [$aid]);
        Db::run('INSERT INTO lifecycle_document_items (document_id, asset_id, hostname, serial_number, asset_type, prev_status, new_status, item_condition) VALUES (?,?,?,?,?,?,?,?)',
            [$docId, $aid, $a['hostname'], $a['serial_number'], $a['asset_type'], 'in_stock', Lifecycle::TYPES[$type][3], $clip($e['condition_rating'], 30)]);
    }
}

if (!$dry) Audit::log('cli:' . (getenv('USERNAME') ?: 'admin'), 'legacy_inventory_imported', $src, $c, $tenant);
echo ($dry ? "DRY RUN (nothing written) for " : "Imported into ") . "company '{$t['name']}' (id $tenant) from `$src`:\n";
foreach ($c as $k => $v) printf("  %-20s %d\n", str_replace('_', ' ', $k), $v);
foreach (array_slice($warn, 0, 20) as $w) echo "  note: $w\n";
if (count($warn) > 20) echo '  ... and ' . (count($warn) - 20) . " more notes\n";
