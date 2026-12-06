<?php
declare(strict_types=1);

namespace Saip;

/**
 * Spreadsheet import of assets: parse (.csv / .xlsx), validate, match against the register, preview, apply, undo.
 * Rules: a row never overwrites a value that is already in the register (only empty fields are filled, differences are reported);
 * a device that was found by an agent and is still Discovered is not touched: the import creates its own record and the Review Queue proposes the link.
 */
final class AssetImport
{
    public const MAX_ROWS = 5000;
    public const MAX_BYTES = 5000000;
    public const FIELDS = ['hostname', 'serial_number', 'asset_type', 'department', 'business_unit', 'employee_reference', 'employee_name', 'employee_email', 'os_name', 'mac_address', 'location', 'notes', 'purchase_date', 'warranty_expiry', 'vendor', 'asset_tag', 'supplier', 'po_number', 'invoice_number', 'cost', 'contract_number'];
    /** Not columns of assets: resolved against the Suppliers and Contracts lists of the company. */
    private const VIRTUAL = ['supplier', 'contract_number'];
    /** Money fields: only read from the file when the role holds assets.financial.read. */
    private const FINANCIAL = ['po_number', 'invoice_number', 'cost'];
    private const DATES = ['purchase_date', 'warranty_expiry'];
    private const PII = ['employee_name', 'employee_email'];
    private const MAXLEN = ['serial_number' => 64, 'asset_type' => 40, 'department' => 100, 'business_unit' => 100, 'employee_reference' => 100, 'employee_name' => 150, 'employee_email' => 190, 'os_name' => 100, 'location' => 100, 'notes' => 500, 'purchase_date' => 10, 'warranty_expiry' => 10, 'vendor' => 150, 'asset_tag' => 40, 'supplier' => 150, 'po_number' => 100, 'invoice_number' => 100, 'cost' => 14, 'contract_number' => 100];
    private const ALIASES = [
        'hostname' => ['hostname', 'host_name', 'computer_name', 'computer', 'device_name', 'asset_name'],
        'serial_number' => ['serial_number', 'serial', 'serial_no', 'serial_nr', 'service_tag'],
        'asset_type' => ['asset_type', 'type', 'device_type', 'category'],
        'department' => ['department', 'dept'],
        'business_unit' => ['business_unit', 'bu', 'division'],
        'employee_reference' => ['employee_reference', 'owner_reference', 'owner', 'employee_id'],
        'employee_name' => ['employee_name', 'employee', 'assigned_to', 'user_name', 'owner_name'],
        'employee_email' => ['employee_email', 'email', 'owner_email', 'user_email'],
        'os_name' => ['os_name', 'os', 'operating_system'],
        'mac_address' => ['mac_address', 'mac'],
        'location' => ['location', 'site', 'office'],
        'notes' => ['notes', 'note', 'comments', 'remarks'],
        'purchase_date' => ['purchase_date', 'purchased', 'date_purchased', 'purchase'],
        'warranty_expiry' => ['warranty_expiry', 'warranty_end', 'warranty_expires', 'warranty'],
        'vendor' => ['vendor', 'reseller', 'purchased_from'],
        'asset_tag' => ['asset_tag', 'asset_reference', 'tag', 'asset_no'],
        'supplier' => ['supplier', 'supplier_name'],
        'po_number' => ['po_number', 'po', 'purchase_order'],
        'invoice_number' => ['invoice_number', 'invoice', 'invoice_no'],
        'cost' => ['cost', 'purchase_cost', 'price', 'purchase_price'],
        'contract_number' => ['contract_number', 'contract', 'contract_no', 'warranty_contract'],
    ];

    /** @return array{0: list<string>, 1: list<list<string>>} header and example rows for the downloadable template */
    public static function template(): array
    {
        return [self::FIELDS, [
            ['FIN-LT-019', 'PF6QR220', 'Laptop', 'Finance', 'Head office', 'E-1042', 'Alex Example', 'alex.example@example.com', 'Windows 11 Pro', '', 'Floor 2', 'Replaces FIN-LT-004', '2024-03-15', '2027-03-15', 'Example Reseller', 'FIN-0019', 'Example Reseller', 'PO-2024-0112', 'INV-88231', '1450.00', 'WAR-2024-001'],
            ['SRV-FILE-02', 'SGH8210KM', 'Server', 'IT', '', '', '', '', 'Windows Server 2022', '', 'Server room', '', '', '', '', '', '', '', '', '', ''],
            ['FIN-MON-021', 'CN41K2M0TZ', 'Monitor', 'Finance', 'Head office', '', '', '', '', '', 'Floor 2', '24-inch, on desk FIN-LT-019', '2024-03-15', '2027-03-15', 'Example Reseller', '', '', '', '', '', ''],
            ['HR-PRN-01', 'VNC3H11475', 'Printer', 'HR', 'Head office', '', '', '', '', 'AA:BB:CC:00:11:22', 'Floor 1', 'Shared printer', '', '', '', '', '', '', '', '', ''],
            ['MR-PROJ-03', 'X7SN4410', 'Projector', 'Operations', 'Head office', '', '', '', '', '', 'Meeting room 3', '', '', '', '', '', '', '', '', '', ''],
        ]];
    }

    /**
     * @return array{rows: list<array{0:int,1:array<string,string>}>, ignored: list<string>} spreadsheet rows keyed by field name; [sheet row number, values]
     * @throws ApiException when the file cannot be used
     */
    public static function parse(string $bytes, string $filename): array
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) throw new ApiException(422, 'invalid_file', 'The file is empty or larger than ' . (self::MAX_BYTES / 1000000) . ' MB.');
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if ($ext === 'xlsx') {
            if (!str_starts_with($bytes, 'PK')) throw new ApiException(422, 'invalid_file', 'This is not a valid .xlsx file.');
            try { $grid = Xlsx::read($bytes, self::MAX_ROWS + 2); } catch (\RuntimeException $e) { throw new ApiException(422, 'invalid_file', $e->getMessage()); }
        } elseif ($ext === 'csv' || $ext === 'txt') {
            if (str_contains($bytes, "\0")) throw new ApiException(422, 'invalid_file', 'This does not look like a CSV text file.');
            $grid = self::csv($bytes);
        } else {
            throw new ApiException(422, 'invalid_file', 'Upload a .csv or .xlsx file.');
        }
        $header = null; $map = []; $ignored = []; $rows = [];
        foreach ($grid as $i => $line) {
            if ($header === null) {
                if (!array_filter($line, static fn ($c) => trim((string)$c) !== '')) continue;
                $header = $i;
                foreach ($line as $col => $h) {
                    $key = trim((string)preg_replace('/[^a-z0-9]+/', '_', strtolower(trim((string)$h))), '_');
                    $field = null;
                    foreach (self::ALIASES as $f => $al) if (in_array($key, $al, true)) { $field = $f; break; }
                    if ($field !== null && !in_array($field, $map, true)) $map[$col] = $field;
                    elseif ($key !== '') $ignored[] = trim((string)$h);
                }
                if (!in_array('hostname', $map, true)) throw new ApiException(422, 'invalid_file', 'The first row must be a header that includes a "hostname" column. Download the template to see the layout.');
                continue;
            }
            $vals = [];
            foreach ($map as $col => $f) $vals[$f] = trim((string)($line[$col] ?? ''));
            if (!array_filter($vals, static fn ($v) => $v !== '')) continue;
            $rows[] = [$i + 1, $vals];
            if (count($rows) > self::MAX_ROWS) throw new ApiException(422, 'too_many_rows', 'At most ' . self::MAX_ROWS . ' rows per import. Split the file and import it in parts.');
        }
        if (!$rows) throw new ApiException(422, 'invalid_file', 'The file has a header but no data rows.');
        return ['rows' => $rows, 'ignored' => array_values(array_unique($ignored))];
    }

    /** @return list<list<string>> */
    private static function csv(string $s): array
    {
        $s = preg_replace('/^\xEF\xBB\xBF/', '', $s) ?? $s;
        if (!mb_check_encoding($s, 'UTF-8')) $s = mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
        $first = strtok($s, "\n") ?: '';
        $best = ','; $n = -1;
        foreach ([',', ';', "\t"] as $d) { $c = substr_count($first, $d); if ($c > $n) { $n = $c; $best = $d; } }
        $f = fopen('php://temp', 'r+'); fwrite($f, $s); rewind($f);
        $out = [];
        while (($row = fgetcsv($f, 0, $best, '"', '\\')) !== false) {
            $out[] = array_map(static fn ($c) => (string)$c, $row);
            if (count($out) > self::MAX_ROWS + 2) break;
        }
        fclose($f);
        return $out;
    }

    /** @return array{0: array<string,?string>, 1: list<string>, 2: bool, 3: bool} cleaned fields, problems, whether personal columns were dropped, whether money columns were dropped */
    public static function clean(array $raw, bool $pii, bool $financial = false): array
    {
        $f = []; $err = []; $dropped = false; $droppedFin = false;
        foreach (self::FIELDS as $k) {
            $v = trim((string)($raw[$k] ?? '')); $v = $v === '' ? null : $v;
            if ($v !== null && (preg_match('/^[=@\t\r]/', $v) || preg_match('/^[+\-][A-Za-z(]/', $v))) { $err[] = "$k may not start with = + - or @"; $v = null; }
            if ($v !== null && isset(self::MAXLEN[$k]) && mb_strlen($v) > self::MAXLEN[$k]) { $err[] = "$k is longer than " . self::MAXLEN[$k] . ' characters'; $v = null; }
            if ($v !== null && !$pii && in_array($k, self::PII, true)) { $v = null; $dropped = true; }
            if ($v !== null && !$financial && in_array($k, self::FINANCIAL, true)) { $v = null; $droppedFin = true; }
            $f[$k] = $v;
        }
        if ($f['asset_type'] !== null) $f['asset_type'] = \Saip\AssetTypes::normalise($f['asset_type'])[1];   // a known type name or alias becomes its standard label; other text is kept (Unclassified)
        if ($f['asset_type'] !== null) $f['asset_type'] = \Saip\AssetTypes::normalise($f['asset_type'])[1];   // a known type name or alias becomes its standard label; other text is kept (Unclassified)
        if ($f['hostname'] === null) { $err[] = 'host name is missing'; }
        elseif (($h = Validator::computerName($f['hostname'])) === null) { $err[] = 'host name is not valid (letters, digits, . _ - only, up to 63 characters)'; $f['hostname'] = null; }
        else $f['hostname'] = $h;
        if ($f['serial_number'] !== null && ($s = Validator::serial($f['serial_number'])) === null) { $err[] = 'serial number has characters that are not allowed'; $f['serial_number'] = null; }
        elseif ($f['serial_number'] !== null) $f['serial_number'] = $s;
        if ($f['mac_address'] !== null) {
            $hex = preg_replace('/[^0-9A-Fa-f]/', '', $f['mac_address']) ?? '';
            $m = strlen($hex) === 12 && preg_match('/^[0-9A-Fa-f:.\- ]+$/', $f['mac_address']) ? Validator::mac(implode(':', str_split($hex, 2))) : null;
            if ($m === null) $err[] = 'MAC address is not valid';
            $f['mac_address'] = $m;
        }
        foreach (self::DATES as $k) {
            if ($f[$k] === null) continue;
            $d = \DateTime::createFromFormat('!Y-m-d', $f[$k]);
            if (!$d || $d->format('Y-m-d') !== $f[$k]) { $err[] = "$k must be a date written YYYY-MM-DD"; $f[$k] = null; }
        }
        if ($f['employee_email'] !== null && !filter_var($f['employee_email'], FILTER_VALIDATE_EMAIL)) { $err[] = 'email address is not valid'; $f['employee_email'] = null; }
        if ($f['asset_tag'] !== null && !preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,39}$/', $f['asset_tag'])) { $err[] = 'asset tag may only use letters, digits and . _ - /'; $f['asset_tag'] = null; }
        if ($f['cost'] !== null) {
            if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $f['cost'])) { $err[] = 'cost must be a plain number such as 1450.00'; $f['cost'] = null; }
            else $f['cost'] = number_format((float)$f['cost'], 2, '.', '');
        }
        if ($f['vendor'] === null && $f['supplier'] !== null) $f['vendor'] = $f['supplier'];   // older files used the supplier column for the vendor text
        return [$f, $err, $dropped, $droppedFin];
    }

    /** All assets of a company, indexed for matching. */
    public static function index(int $tenant): array
    {
        $idx = ['serial' => [], 'mac' => [], 'host' => [], 'tag' => [], 'supplier' => [], 'contract' => []];
        foreach (Db::all('SELECT id, name FROM suppliers WHERE tenant_id = ?', [$tenant]) as $s) $idx['supplier'][mb_strtolower((string)$s['name'])] = (int)$s['id'];
        foreach (Db::all('SELECT id, contract_number FROM contracts WHERE tenant_id = ? AND contract_number IS NOT NULL ORDER BY id DESC', [$tenant]) as $c) $idx['contract'][mb_strtolower((string)$c['contract_number'])] = (int)$c['id'];
        foreach (Db::all('SELECT id, hostname, serial_number, mac_address, asset_type, os_name, location, notes, department, business_unit, employee_reference, employee_name, employee_email, purchase_date, warranty_expiry, vendor, asset_tag, po_number, invoice_number, cost, supplier_id, state, source, collector_id
                          FROM assets WHERE tenant_id = ?', [$tenant]) as $a) {
            if ($a['asset_tag'] !== null) $idx['tag'][strtoupper($a['asset_tag'])] = $a;
            if ($a['serial_number'] !== null) $idx['serial'][strtoupper($a['serial_number'])][] = $a;
            if ($a['mac_address'] !== null) $idx['mac'][strtoupper($a['mac_address'])][] = $a;
            $idx['host'][strtoupper($a['hostname'])][] = $a;
        }
        return $idx;
    }

    /**
     * Decides what a cleaned row would do. $seen tracks keys already used in this file (key => row number) and is updated.
     * @return array{0: string, 1: string, 2: ?int, 3: array<string,string>} action (new|update|skip|error), message, target asset id, field changes
     */
    public static function decide(array $f, int $rowNo, array $idx, array &$seen): array
    {
        $keys = array_filter(['h:' . $f['hostname'], $f['serial_number'] !== null ? 's:' . strtoupper($f['serial_number']) : null, $f['asset_tag'] !== null ? 't:' . strtoupper($f['asset_tag']) : null]);
        foreach ($keys as $k) if (isset($seen[$k])) return ['skip', 'Duplicate of row ' . $seen[$k] . ' in this file', null, []];
        foreach ($keys as $k) $seen[$k] = $rowNo;

        // A device that an agent found and nobody has adopted yet is left alone; the Review Queue handles that link.
        $usable = static fn (array $list): array => array_values(array_filter($list, static fn ($a) => !($a['collector_id'] !== null && $a['state'] === 'discovered')));
        $sawAgent = false; $match = null; $by = '';
        foreach ([['serial', $f['serial_number']], ['mac', $f['mac_address']], ['host', $f['hostname']]] as [$kind, $val]) {
            if ($val === null) continue;
            $all = $idx[$kind][strtoupper($val)] ?? [];
            $ok = $usable($all);
            if (count($all) > count($ok)) $sawAgent = true;
            if ($ok) { $match = $ok[0]; $by = $kind; break; }
        }
        $tagOwner = $f['asset_tag'] !== null ? ($idx['tag'][strtoupper($f['asset_tag'])] ?? null) : null;
        if ($tagOwner !== null && ($match === null || (int)$tagOwner['id'] !== (int)$match['id'])) return ['error', 'Asset tag ' . $f['asset_tag'] . ' is already used by ' . $tagOwner['hostname'], null, []];
        $sid = $f['supplier'] !== null ? ($idx['supplier'][mb_strtolower($f['supplier'])] ?? null) : null;
        $cid = $f['contract_number'] !== null ? ($idx['contract'][mb_strtolower($f['contract_number'])] ?? null) : null;
        $warn = [];
        if ($f['supplier'] !== null && $sid === null) $warn[] = 'supplier "' . $f['supplier'] . '" is not in Suppliers, so only the vendor text is kept';
        if ($f['contract_number'] !== null && $cid === null) $warn[] = 'contract "' . $f['contract_number'] . '" was not found, so it is not linked';
        $wtxt = $warn ? '. Note: ' . implode('; ', $warn) : '';
        if ($match === null) return ['new', ($sawAgent ? 'A matching device was found by its agent; it will show in the Review Queue to link' : '') . ($sawAgent ? $wtxt : ltrim($wtxt, '. ')), null, []];
        if ($match['state'] === 'ignored') return ['skip', 'Matches an ignored asset (' . $match['hostname'] . '). Restore it first if you want it updated', (int)$match['id'], []];
        if ($by === 'host' && $f['serial_number'] !== null && $match['serial_number'] !== null && strcasecmp($f['serial_number'], $match['serial_number']) !== 0) {
            return ['error', 'Host name already used by an asset with a different serial number (' . $match['serial_number'] . ')', null, []];
        }
        $changes = []; $differs = [];
        foreach (self::FIELDS as $k) {
            if ($k === 'hostname' || $f[$k] === null || in_array($k, self::VIRTUAL, true)) continue;
            if ($match[$k] === null) $changes[$k] = $f[$k];
            elseif (strcasecmp((string)$match[$k], $f[$k]) !== 0) $differs[] = $k;
        }
        if ($sid !== null) { if ($match['supplier_id'] === null) $changes['supplier_id'] = $sid; elseif ((int)$match['supplier_id'] !== $sid) $differs[] = 'supplier'; }
        if ($cid !== null && !Db::val('SELECT 1 FROM contract_assets WHERE contract_id = ? AND asset_id = ?', [$cid, $match['id']])) $changes['_contract'] = (string)$cid;
        if ($match['state'] === 'discovered' && $changes) $changes['state'] = 'managed';
        $note = ($differs ? '. Different from the register, kept: ' . implode(', ', $differs) : '') . $wtxt;
        if (!$changes) return ['skip', 'Already in the register (' . $match['hostname'] . '), nothing new to add' . $note, (int)$match['id'], []];
        return ['update', 'Fills ' . implode(', ', array_map(static fn ($k) => ['supplier_id' => 'supplier', '_contract' => 'contract link'][$k] ?? $k, array_diff(array_keys($changes), ['state']))) . ' on ' . $match['hostname'] . $note, (int)$match['id'], $changes];
    }

    /** Parses, validates and stages a file as a preview batch. @return array{batch: array, rows: list<array>, warnings: list<string>} */
    public static function preview(int $tenant, string $bytes, string $filename, string $actor, bool $pii, bool $financial = false): array
    {
        Db::run("DELETE FROM asset_import_batches WHERE tenant_id = ? AND status = 'preview' AND created_at < UTC_TIMESTAMP() - INTERVAL 1 DAY", [$tenant]);
        $p = self::parse($bytes, $filename);
        $idx = self::index($tenant); $seen = []; $out = []; $warn = []; $dropped = false; $droppedFin = false;
        $counts = ['new' => 0, 'update' => 0, 'skip' => 0, 'error' => 0];
        foreach ($p['rows'] as [$no, $raw]) {
            [$f, $errs, $d, $df] = self::clean($raw, $pii, $financial); $dropped = $dropped || $d; $droppedFin = $droppedFin || $df;
            if ($errs) { $a = 'error'; $msg = ucfirst(implode('; ', $errs)); $t = null; $ch = []; }
            else [$a, $msg, $t, $ch] = self::decide($f, $no, $idx, $seen);
            $counts[$a]++;
            $out[] = ['row' => $no, 'hostname' => $f['hostname'] ?? ($raw['hostname'] ?? ''), 'serial_number' => $f['serial_number'], 'asset_type' => $f['asset_type'], 'department' => $f['department'], 'action' => $a, 'message' => $msg, 'target' => $t, 'fields' => $f];
        }
        if ($p['ignored']) $warn[] = 'Columns not recognised and ignored: ' . implode(', ', array_slice($p['ignored'], 0, 8));
        if ($dropped) $warn[] = 'Employee name and email columns were ignored because your role is not allowed to handle personal data.';
        if ($droppedFin) $warn[] = 'Cost, PO number and invoice number columns were ignored because your role is not allowed to handle financial data.';
        $pdo = Db::pdo(); $pdo->beginTransaction();
        try {
            Db::run('INSERT INTO asset_import_batches (tenant_id, filename, status, rows_total, rows_new, rows_update, rows_skip, rows_error, created_by) VALUES (?,?,?,?,?,?,?,?,?)',
                [$tenant, mb_substr(basename(str_replace('\\', '/', $filename)), 0, 150), 'preview', count($out), $counts['new'], $counts['update'], $counts['skip'], $counts['error'], $actor]);
            $bid = Db::insertId();
            $ins = $pdo->prepare('INSERT INTO asset_import_rows (batch_id, row_no, hostname, serial_number, action, message, asset_id, data) VALUES (?,?,?,?,?,?,?,?)');
            foreach ($out as $r) $ins->execute([$bid, $r['row'], $r['hostname'] !== '' ? mb_substr((string)$r['hostname'], 0, 63) : null, $r['serial_number'], $r['action'], mb_substr($r['message'], 0, 300), $r['target'],
                in_array($r['action'], ['new', 'update'], true) ? json_encode($r['fields'], JSON_UNESCAPED_UNICODE) : null]);
            $pdo->commit();
        } catch (\Throwable $e) { $pdo->rollBack(); throw $e; }
        foreach ($out as &$r) unset($r['fields'], $r['target']);
        unset($r);
        return ['batch' => ['id' => $bid, 'filename' => $filename, 'rows' => count($out)] + $counts, 'rows' => $out, 'warnings' => $warn];
    }

    /** Applies a previewed batch. Every row is decided again against the current register, so a stale preview cannot overwrite anything. */
    public static function apply(int $tenant, int $batchId, string $actor): array
    {
        $b = Db::one("SELECT * FROM asset_import_batches WHERE id = ? AND tenant_id = ? AND status = 'preview'", [$batchId, $tenant]);
        if (!$b) throw new ApiException(404, 'not_found', 'This import preview does not exist or was already used.');
        $rows = Db::all("SELECT id, row_no, data FROM asset_import_rows WHERE batch_id = ? AND action IN ('new','update') ORDER BY row_no", [$batchId]);
        $idx = self::index($tenant); $seen = []; $c = ['new' => 0, 'update' => 0, 'skip' => (int)$b['rows_skip'], 'error' => (int)$b['rows_error']];
        Licence::assertRoom($tenant, (int)Db::val("SELECT COUNT(*) FROM asset_import_rows WHERE batch_id = ? AND action = 'new'", [$batchId]));   // a licence asset limit stops growth, never touches what exists
        $pdo = Db::pdo(); $pdo->beginTransaction();
        try {
            foreach ($rows as $r) {
                $f = json_decode((string)$r['data'], true) ?: [];
                [$a, $msg, $t, $ch] = self::decide($f, (int)$r['row_no'], $idx, $seen);
                if ($a === 'new') {
                    Db::run("INSERT INTO assets (tenant_id, hostname, serial_number, mac_address, asset_type, os_name, location, notes, department, business_unit, employee_reference, employee_name, employee_email, purchase_date, warranty_expiry, vendor,
                                                 asset_tag, po_number, invoice_number, cost, supplier_id, state, source, import_batch_id, state_changed_at, state_changed_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?, 'managed', 'imported', ?, UTC_TIMESTAMP(), ?)",
                        [$tenant, $f['hostname'], $f['serial_number'], $f['mac_address'], $f['asset_type'] ?? 'Other', $f['os_name'], $f['location'], $f['notes'], $f['department'], $f['business_unit'],
                         $f['employee_reference'], $f['employee_name'], $f['employee_email'], $f['purchase_date'], $f['warranty_expiry'], $f['vendor'], $f['asset_tag'] ?? null, $f['po_number'] ?? null, $f['invoice_number'] ?? null, $f['cost'] ?? null,
                         isset($f['supplier']) ? ($idx['supplier'][mb_strtolower((string)$f['supplier'])] ?? null) : null, $batchId, $actor]);
                    $id = Db::insertId();
                    if (empty($f['asset_tag'])) Assets::ensureTag($tenant, $id);
                    if (!empty($f['contract_number']) && ($cid = $idx['contract'][mb_strtolower((string)$f['contract_number'])] ?? null)) Db::run('INSERT IGNORE INTO contract_assets (contract_id, asset_id) VALUES (?,?)', [$cid, $id]);
                    Db::run('UPDATE asset_import_rows SET asset_id = ?, message = ? WHERE id = ?', [$id, 'Created', $r['id']]);
                    $c['new']++;
                } elseif ($a === 'update') {
                    $cid = null; if (isset($ch['_contract'])) { $cid = (int)$ch['_contract']; unset($ch['_contract']); }
                    $cur = null; foreach ($idx['host'][strtoupper((string)self::targetHost($idx, (int)$t))] ?? [] as $x) if ((int)$x['id'] === $t) $cur = $x;
                    $before = []; foreach ($ch as $k => $v) $before[$k] = $cur[$k] ?? null;
                    $set = implode(', ', array_map(static fn ($k) => "$k = ?", array_keys($ch)));
                    if ($ch) Db::run("UPDATE assets SET $set, updated_at = UTC_TIMESTAMP()" . (isset($ch['state']) ? ', state_changed_at = UTC_TIMESTAMP(), state_changed_by = ' . $pdo->quote($actor) : '') . ' WHERE id = ? AND tenant_id = ?', [...array_values($ch), $t, $tenant]);
                    self::mirror((int)$t, $tenant);
                    $after = $ch;
                    if ($cid !== null && Db::run('INSERT IGNORE INTO contract_assets (contract_id, asset_id) VALUES (?,?)', [$cid, $t]) > 0) $after['_contract'] = $cid;   // remembered so Undo removes only the link this import made
                    Db::run('UPDATE asset_import_rows SET asset_id = ?, message = ?, before_json = ?, after_json = ? WHERE id = ?', [$t, mb_substr($msg, 0, 300), json_encode($before, JSON_UNESCAPED_UNICODE), json_encode($after, JSON_UNESCAPED_UNICODE), $r['id']]);
                    $c['update']++;
                } else {
                    Db::run("UPDATE asset_import_rows SET action = ?, message = ? WHERE id = ?", [$a, mb_substr($msg, 0, 300), $r['id']]);
                    $c[$a === 'error' ? 'error' : 'skip']++;
                }
            }
            Db::run('UPDATE asset_import_rows SET data = NULL WHERE batch_id = ?', [$batchId]);
            Db::run("UPDATE asset_import_batches SET status = 'applied', applied_at = UTC_TIMESTAMP(), rows_new = ?, rows_update = ?, rows_skip = ?, rows_error = ? WHERE id = ?", [$c['new'], $c['update'], $c['skip'], $c['error'], $batchId]);
            $pdo->commit();
        } catch (\Throwable $e) { $pdo->rollBack(); throw $e; }
        \Saip\AssetTypes::backfill($tenant);
        \Saip\AssetTypes::backfill($tenant);
        Audit::log($actor, 'asset_import_applied', $b['filename'], ['batch' => $batchId] + $c, $tenant);
        return $c;
    }

    private static function targetHost(array $idx, int $id): string
    {
        foreach ($idx['host'] as $h => $list) foreach ($list as $a) if ((int)$a['id'] === $id) return (string)$a['hostname'];
        return '';
    }

    /** Keeps the department mapping used by adoption analytics in step for an asset that has an agent. */
    public static function mirror(int $assetId, int $tenant): void
    {
        $m = Db::one('SELECT a.department, a.business_unit, a.employee_reference, c.computer_name FROM assets a JOIN collectors c ON c.id = a.collector_id WHERE a.id = ?', [$assetId]);
        if ($m) Db::run('INSERT INTO employee_inventory (tenant_id, computer_name, employee_reference, department, business_unit) VALUES (?,?,?,?,?)
                         ON DUPLICATE KEY UPDATE employee_reference = VALUES(employee_reference), department = VALUES(department), business_unit = VALUES(business_unit)',
            [$tenant, $m['computer_name'], $m['employee_reference'], $m['department'], $m['business_unit']]);
    }

    /** Undoes an applied batch: removes the assets it created (unless they have since got an agent) and restores the fields it filled in, unless someone changed them afterwards. */
    public static function undo(int $tenant, int $batchId, string $actor): array
    {
        $b = Db::one("SELECT * FROM asset_import_batches WHERE id = ? AND tenant_id = ? AND status = 'applied'", [$batchId, $tenant]);
        if (!$b) throw new ApiException(404, 'not_found', 'This import does not exist or cannot be undone.');
        $removed = $restored = $kept = 0;
        $pdo = Db::pdo(); $pdo->beginTransaction();
        try {
            foreach (Db::all("SELECT asset_id, before_json, after_json, message FROM asset_import_rows WHERE batch_id = ? AND asset_id IS NOT NULL", [$batchId]) as $r) {
                $cur = Db::one('SELECT * FROM assets WHERE id = ? AND tenant_id = ?', [$r['asset_id'], $tenant]);
                if (!$cur) continue;
                if ($r['before_json'] === null) {   // created by this import
                    if ($cur['collector_id'] === null && (int)$cur['import_batch_id'] === $batchId) { Db::run('DELETE FROM assets WHERE id = ?', [$cur['id']]); $removed++; } else $kept++;
                    continue;
                }
                $before = json_decode($r['before_json'], true) ?: []; $after = json_decode((string)$r['after_json'], true) ?: [];
                if (!empty($after['_contract'])) Db::run('DELETE FROM contract_assets WHERE contract_id = ? AND asset_id = ?', [(int)$after['_contract'], $cur['id']]);
                $set = [];
                foreach ($before as $k => $old) if (($cur[$k] ?? null) !== null && strcasecmp((string)$cur[$k], (string)($after[$k] ?? '')) === 0) $set[$k] = $old;
                if ($set) {
                    Db::run('UPDATE assets SET ' . implode(', ', array_map(static fn ($k) => "$k = ?", array_keys($set))) . ', updated_at = UTC_TIMESTAMP() WHERE id = ?', [...array_values($set), $cur['id']]);
                    self::mirror((int)$cur['id'], $tenant); $restored++;
                }
            }
            Db::run('UPDATE asset_import_rows SET before_json = NULL, after_json = NULL WHERE batch_id = ?', [$batchId]);
            Db::run("UPDATE asset_import_batches SET status = 'undone', undone_at = UTC_TIMESTAMP(), undone_by = ? WHERE id = ?", [$actor, $batchId]);
            $pdo->commit();
        } catch (\Throwable $e) { $pdo->rollBack(); throw $e; }
        Audit::log($actor, 'asset_import_undone', $b['filename'], ['batch' => $batchId, 'removed' => $removed, 'restored' => $restored, 'kept' => $kept], $tenant);
        return ['removed' => $removed, 'restored' => $restored, 'kept' => $kept];
    }
}
