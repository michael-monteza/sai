<?php
declare(strict_types=1);

namespace Saip;

/**
 * Managed (authorised) configuration of an asset compared with what the scanner discovered.
 *
 * Managed values live in asset_baseline and change only through apply(): every change needs a change reference and a reason,
 * is written to asset_baseline_changes and to the audit trail. Discovered values come from the scan and are never edited here.
 * evaluate() compares the two after every scan and after every baseline change; each difference is an open row in asset_deviations
 * and is audited the moment it is first seen, so it reaches SIEM/webhook integrations immediately.
 */
final class Baseline
{
    /** key => [label, type, severity, group]. Types: text, contains (either value contains the other), int, gb (tolerance), mac, bool. */
    public const FIELDS = [
        'manufacturer'  => ['Manufacturer', 'contains', 'low', 'Hardware'],
        'model'         => ['Model', 'contains', 'high', 'Hardware'],
        'serial_number' => ['Serial number', 'text', 'high', 'Hardware'],
        'cpu'           => ['Processor', 'contains', 'high', 'Hardware'],
        'cpu_cores'     => ['CPU cores', 'int', 'high', 'Hardware'],
        'ram_gb'        => ['Memory (GB)', 'gb', 'high', 'Hardware'],
        'storage_gb'    => ['Storage, total (GB)', 'gb', 'high', 'Hardware'],
        'mac_addresses' => ['Network adapters (MAC)', 'mac', 'high', 'Hardware'],
        'bios_version'  => ['BIOS / firmware', 'text', 'medium', 'Hardware'],
        'os_name'       => ['Operating system', 'contains', 'medium', 'Operating system'],
        'os_version'    => ['OS version', 'text', 'medium', 'Operating system'],
        'domain'        => ['Domain / workgroup', 'text', 'medium', 'Operating system'],
        'antivirus'     => ['Antivirus product', 'contains', 'high', 'Security posture'],
        'disk_encryption_required' => ['Disk encryption on', 'bool', 'high', 'Security posture'],
        'tpm_required'  => ['TPM present', 'bool', 'medium', 'Security posture'],
        'secure_boot_required' => ['Secure Boot on', 'bool', 'medium', 'Security posture'],
        'firewall_required' => ['Firewall on', 'bool', 'high', 'Security posture'],
    ];
    private const TEXT_MAX = ['manufacturer' => 100, 'model' => 150, 'serial_number' => 100, 'cpu' => 150, 'bios_version' => 100, 'os_name' => 100, 'os_version' => 100, 'domain' => 150, 'antivirus' => 150];
    public const LICENSE_TYPES = ['perpetual' => 'Perpetual', 'subscription' => 'Subscription', 'oem' => 'OEM', 'open_source' => 'Open source', 'freeware' => 'Freeware', 'other' => 'Other'];
    private const TOLERANCE = ['ram_gb' => 0.06, 'storage_gb' => 0.10];   // reported memory and disk sizes are a little under the nominal size

    // ---------------- discovered ----------------

    /** @return array<string,mixed>|null the scanner's view of the asset, comparable to the baseline fields; null when it was never scanned */
    public static function discovered(int $tenant, int $assetId): ?array
    {
        $h = Db::one('SELECT * FROM asset_hardware WHERE asset_id = ? AND tenant_id = ?', [$assetId, $tenant]);
        if (!$h) return null;
        $items = ['disk' => [], 'network' => [], 'bitlocker' => [], 'antivirus' => [], 'firewall' => []];
        foreach (Db::all("SELECT kind, name, detail FROM asset_inventory_items WHERE asset_id = ? AND kind IN ('disk','network','bitlocker','antivirus','firewall')", [$assetId]) as $r) $items[$r['kind']][] = ['name' => $r['name'], 'd' => json_decode((string)$r['detail'], true) ?: []];
        $d = ['_scanned_at' => $h['scanned_at'], '_source' => $h['source']];
        $d['manufacturer'] = $h['manufacturer']; $d['model'] = $h['model']; $d['serial_number'] = $h['serial_number'];
        $d['cpu'] = $h['cpu']; $d['cpu_cores'] = $h['cpu_cores'] === null ? null : (int)$h['cpu_cores'];
        $d['ram_gb'] = $h['ram_mb'] === null ? null : round((int)$h['ram_mb'] / 1024, 1);
        $d['storage_gb'] = $items['disk'] ? round(array_sum(array_map(static fn ($x) => (float)($x['d'][1] ?? 0), $items['disk'])), 1) : null;
        $macs = array_values(array_filter(array_map(static fn ($x) => self::mac((string)($x['d'][0] ?? '')), $items['network'])));
        $d['mac_addresses'] = $macs ? implode(', ', $macs) : null;
        $d['bios_version'] = $h['bios_version']; $d['os_name'] = $h['os_name']; $d['os_version'] = $h['os_version']; $d['domain'] = $h['domain'];
        $d['antivirus'] = $items['antivirus'] ? implode(', ', array_map(static fn ($x) => $x['name'], $items['antivirus'])) : null;
        $on = static fn ($v): bool => $v === true || $v === 1 || $v === '1' || (is_string($v) && in_array(strtolower($v), ['on', 'true', 'protectionon', 'protected'], true));
        $d['disk_encryption_required'] = $items['bitlocker'] ? (int)(bool)array_filter($items['bitlocker'], static fn ($x) => $on($x['d'][0] ?? null)) : null;
        $d['tpm_required'] = $h['tpm_present'] === null ? null : (int)$h['tpm_present'];
        $d['secure_boot_required'] = $h['secure_boot'] === null ? null : (int)$h['secure_boot'];
        $d['firewall_required'] = $items['firewall'] ? (int)!array_filter($items['firewall'], static fn ($x) => !$on($x['d'][0] ?? null)) : null;
        return $d;
    }

    private static function mac(string $m): string
    {
        $x = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $m) ?? '');
        return strlen($x) === 12 ? implode(':', str_split($x, 2)) : '';
    }

    // ---------------- comparison ----------------

    private static function norm(mixed $v): string { return strtolower(trim(preg_replace('/\s+/', ' ', (string)$v) ?? '')); }

    /** @return string 'match' | 'deviation' */
    private static function same(string $f, mixed $managed, mixed $found): string
    {
        $type = self::FIELDS[$f][1];
        switch ($type) {
            case 'int': return (int)$managed === (int)$found ? 'match' : 'deviation';
            case 'bool': return (int)$managed === 1 ? ((int)$found === 1 ? 'match' : 'deviation') : 'match';   // "required on" is violated only when it is off
            case 'gb':
                $m = (float)$managed; $x = (float)$found; $tol = self::TOLERANCE[$f];
                return $m > 0 && abs($m - $x) / $m <= $tol ? 'match' : 'deviation';
            case 'mac':
                $want = array_filter(array_map([self::class, 'mac'], explode(',', (string)$managed))); $have = array_map([self::class, 'mac'], explode(',', (string)$found));
                return !$want || array_intersect($want, $have) ? 'match' : 'deviation';
            case 'contains': $a = self::norm($managed); $b = self::norm($found); return $a === $b || ($a !== '' && $b !== '' && (str_contains($a, $b) || str_contains($b, $a))) ? 'match' : 'deviation';
            default: return self::norm($managed) === self::norm($found) ? 'match' : 'deviation';
        }
    }

    /**
     * The side-by-side table the console shows, and the deviations the flags are built from.
     * @return array{rows: list<array<string,mixed>>, software: list<array<string,mixed>>, has_baseline: bool, scanned_at: ?string}
     */
    public static function compare(int $tenant, int $assetId): array
    {
        $bl = Db::one('SELECT * FROM asset_baseline WHERE asset_id = ? AND tenant_id = ?', [$assetId, $tenant]);
        $d = self::discovered($tenant, $assetId);
        $rows = [];
        foreach (self::FIELDS as $f => [$label, $type, $sev, $group]) {
            $m = $bl[$f] ?? null; $x = $d[$f] ?? null;
            $status = $m === null || $m === '' ? 'unset' : ($d === null || $x === null || $x === '' ? 'unscanned' : self::same($f, $m, $x));
            if ($status === 'unscanned' && $type === 'bool' && (int)$m !== 1) $status = 'match';
            $rows[] = ['field' => $f, 'label' => $label, 'group' => $group, 'type' => $type, 'severity' => $sev, 'managed' => $m, 'discovered' => $x, 'status' => $status];
        }
        // Software: licensed list versus what was found. Expired licences are always a deviation; unlisted software only when the baseline enforces the list.
        $sw = [];
        $lic = Db::all('SELECT id, name, publisher, license_type, license_ref, expires_on FROM asset_licensed_software WHERE asset_id = ? AND tenant_id = ? ORDER BY name', [$assetId, $tenant]);
        $active = Db::all('SELECT name, version, publisher FROM asset_software WHERE asset_id = ? AND tenant_id = ? AND is_active = 1 ORDER BY name', [$assetId, $tenant]);
        $today = gmdate('Y-m-d'); $matched = [];
        foreach ($lic as $l) {
            $hit = array_filter($active, static fn ($s) => self::licMatch($l, $s));
            foreach ($hit as $s) $matched[$s['name'] . "\0" . $s['version']] = true;
            $exp = $l['expires_on'] !== null && $l['expires_on'] < $today;
            $sw[] = ['id' => (int)$l['id'], 'name' => $l['name'], 'publisher' => $l['publisher'], 'license_type' => $l['license_type'], 'license_ref' => $l['license_ref'], 'expires_on' => $l['expires_on'],
                     'installed' => count($hit), 'status' => $exp ? 'expired' : ($hit || $d === null ? 'ok' : 'not_installed')];
        }
        $unlisted = [];
        if ($bl && (int)$bl['software_enforced'] === 1 && $d !== null) {
            foreach ($active as $s) if (!isset($matched[$s['name'] . "\0" . $s['version']])) $unlisted[] = $s['name'] . ($s['version'] !== '' ? ' ' . $s['version'] : '');
        }
        return ['rows' => $rows, 'software' => $sw, 'unlisted' => $unlisted, 'enforced' => $bl && (int)$bl['software_enforced'] === 1, 'has_baseline' => $bl !== null, 'scanned_at' => $d['_scanned_at'] ?? null];
    }

    private static function licMatch(array $l, array $s): bool
    {
        if ($l['name'] === '*') return $l['publisher'] !== null && self::norm($l['publisher']) === self::norm($s['publisher'] ?? '');
        return str_contains(self::norm($s['name']), self::norm($l['name']));
    }

    // ---------------- deviations ----------------

    /** Compares managed with discovered, opens or refreshes a deviation per difference and resolves the ones that match again. @return int open deviations */
    public static function evaluate(int $tenant, int $assetId, string $actor = 'scanner'): int
    {
        $a = Db::one('SELECT hostname FROM assets WHERE id = ? AND tenant_id = ?', [$assetId, $tenant]);
        if (!$a) return 0;
        $c = self::compare($tenant, $assetId);
        $found = [];   // "field|detail" => [severity, expected, actual]
        foreach ($c['rows'] as $r) if ($r['status'] === 'deviation') $found[$r['field'] . '|'] = [$r['severity'], self::show($r), self::showFound($r)];
        foreach ($c['software'] as $s) if ($s['status'] === 'expired') $found['licence_expired|' . mb_substr($s['name'], 0, 190)] = ['medium', 'Licence valid', 'Expired ' . $s['expires_on']];
        foreach (array_slice($c['unlisted'], 0, 100) as $n) $found['unlicensed_software|' . mb_substr($n, 0, 190)] = ['high', 'In the licensed list', 'Installed, not licensed'];
        $now = gmdate('Y-m-d H:i:s');
        $open = []; foreach (Db::all("SELECT id, field, detail FROM asset_deviations WHERE asset_id = ? AND status = 'open'", [$assetId]) as $r) $open[$r['field'] . '|' . $r['detail']] = (int)$r['id'];
        foreach ($found as $k => [$sev, $exp, $act]) {
            [$field, $detail] = explode('|', $k, 2);
            if (isset($open[$k])) { Db::run('UPDATE asset_deviations SET severity = ?, expected = ?, actual = ?, last_seen = ? WHERE id = ?', [$sev, $exp, $act, $now, $open[$k]]); continue; }
            Db::run("INSERT INTO asset_deviations (tenant_id, asset_id, field, detail, severity, expected, actual, status, first_seen, last_seen) VALUES (?,?,?,?,?,?,?, 'open', ?, ?)
                     ON DUPLICATE KEY UPDATE severity = VALUES(severity), expected = VALUES(expected), actual = VALUES(actual), status = 'open', first_seen = VALUES(first_seen), last_seen = VALUES(last_seen), resolved_at = NULL",
                [$tenant, $assetId, $field, $detail, $sev, $exp, $act, $now, $now]);
            Audit::log($actor, 'asset_deviation_detected', $a['hostname'], ['field' => $field, 'item' => $detail, 'severity' => $sev, 'expected' => $exp, 'actual' => $act], $tenant);
        }
        foreach ($open as $k => $id) if (!isset($found[$k])) {
            Db::run("UPDATE asset_deviations SET status = 'resolved', resolved_at = ? WHERE id = ?", [$now, $id]);
            [$field, $detail] = explode('|', $k, 2);
            Audit::log($actor, 'asset_deviation_resolved', $a['hostname'], ['field' => $field, 'item' => $detail], $tenant);
        }
        return count($found);
    }

    private static function show(array $r): string { return self::fmt($r['field'], $r['managed']); }
    private static function showFound(array $r): string { return self::fmt($r['field'], $r['discovered']); }
    public static function fmt(string $f, mixed $v): string
    {
        if ($v === null || $v === '') return '';
        if (self::FIELDS[$f][1] === 'bool') return (int)$v === 1 ? 'Yes' : 'No';
        return mb_substr((string)$v, 0, 400);
    }

    // ---------------- controlled change ----------------

    /** @return array<string,mixed> cleaned values; unknown keys ignored */
    public static function clean(array $in): array
    {
        $out = [];
        foreach (self::FIELDS as $f => [$label, $type]) {
            if (!array_key_exists($f, $in)) continue;
            $v = $in[$f]; $v = is_string($v) ? trim($v) : $v;
            if ($v === null || $v === '') { $out[$f] = null; continue; }
            switch ($type) {
                case 'int': if (!is_numeric($v) || (int)$v != $v || $v < 0 || $v > 1024) throw new ApiException(422, 'validation_failed', "$label must be a whole number.", [$f => 'invalid']); $out[$f] = (int)$v; break;
                case 'gb': if (!is_numeric($v) || $v < 0 || $v > 10000000) throw new ApiException(422, 'validation_failed', "$label must be a number of GB.", [$f => 'invalid']); $out[$f] = round((float)$v, 1); break;
                case 'bool': $out[$f] = in_array($v, [1, '1', true, 'true', 'yes'], true) ? 1 : (in_array($v, [0, '0', false, 'false', 'no'], true) ? 0 : throw new ApiException(422, 'validation_failed', "$label must be yes or no.", [$f => 'invalid'])); break;
                case 'mac':
                    $list = array_filter(array_map('trim', preg_split('/[,;\s]+/', (string)$v) ?: []));
                    $norm = []; foreach ($list as $m) { $n = self::mac($m); if ($n === '') throw new ApiException(422, 'validation_failed', "$label: '$m' is not a MAC address.", [$f => 'invalid']); $norm[$n] = true; }
                    $out[$f] = $norm ? mb_substr(implode(', ', array_keys($norm)), 0, 300) : null; break;
                default: $out[$f] = mb_substr(preg_replace('/[\x00-\x1F]/', '', (string)$v) ?? '', 0, self::TEXT_MAX[$f] ?? 150);
            }
        }
        if (array_key_exists('software_enforced', $in)) $out['software_enforced'] = in_array($in['software_enforced'], [1, '1', true, 'true'], true) ? 1 : 0;
        return $out;
    }

    private static function need(string $ref, string $reason): array
    {
        $ref = trim(preg_replace('/[\x00-\x1F]/', '', $ref) ?? ''); $reason = trim(preg_replace('/[\x00-\x1F]/', '', $reason) ?? '');
        if ($ref === '' || mb_strlen($ref) > 60) throw new ApiException(422, 'validation_failed', 'A change reference (ticket or request number, up to 60 characters) is required.', ['change_ref' => 'required']);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 300) throw new ApiException(422, 'validation_failed', 'A reason of 5 to 300 characters is required.', ['reason' => 'required']);
        return [$ref, $reason];
    }

    /**
     * Applies a controlled change to the managed baseline. Only fields whose value actually changes are recorded.
     * @param array<string,mixed> $values cleaned by clean()
     * @return list<string> the fields that changed
     */
    public static function apply(int $tenant, int $assetId, array $values, string $ref, string $reason, string $actor, string $origin = 'manual'): array
    {
        [$ref, $reason] = self::need($ref, $reason);
        $a = Db::one('SELECT hostname FROM assets WHERE id = ? AND tenant_id = ?', [$assetId, $tenant]);
        if (!$a) throw new ApiException(404, 'not_found', 'Unknown asset.');
        $cur = Db::one('SELECT * FROM asset_baseline WHERE asset_id = ? AND tenant_id = ?', [$assetId, $tenant]);
        $changes = [];
        foreach ($values as $f => $v) {
            $old = $cur[$f] ?? null;
            $same = $old === $v || ($old !== null && $v !== null && (string)$old === (string)$v) || (is_numeric($old) && is_numeric($v) && (float)$old === (float)$v);
            if (!$same) $changes[$f] = [$old, $v];
        }
        if (!$changes) throw new ApiException(409, 'no_change', 'Nothing changed: the managed values are already these.');
        $now = gmdate('Y-m-d H:i:s'); $pdo = Db::pdo(); $pdo->beginTransaction();
        try {
            if (!$cur) Db::run('INSERT INTO asset_baseline (asset_id, tenant_id, updated_by, updated_at) VALUES (?,?,?,?)', [$assetId, $tenant, mb_substr($actor, 0, 100), $now]);
            $set = implode(', ', array_map(static fn ($f) => "`$f` = ?", array_keys($changes)));
            Db::run("UPDATE asset_baseline SET $set, updated_by = ?, updated_at = ? WHERE asset_id = ?", [...array_map(static fn ($c) => $c[1], array_values($changes)), mb_substr($actor, 0, 100), $now, $assetId]);
            foreach ($changes as $f => [$o, $n]) Db::run('INSERT INTO asset_baseline_changes (tenant_id, asset_id, field, old_value, new_value, change_ref, reason, origin, changed_by, changed_at) VALUES (?,?,?,?,?,?,?,?,?,?)',
                [$tenant, $assetId, $f, $o === null ? null : mb_substr((string)$o, 0, 400), $n === null ? null : mb_substr((string)$n, 0, 400), $ref, $reason, $origin, mb_substr($actor, 0, 100), $now]);
            $pdo->commit();
        } catch (\Throwable $e) { $pdo->rollBack(); throw $e; }
        Audit::log($actor, 'asset_baseline_changed', $a['hostname'], ['fields' => array_keys($changes), 'change_ref' => $ref, 'origin' => $origin], $tenant,
            array_map(static fn ($c) => $c[0], $changes), array_map(static fn ($c) => $c[1], $changes));
        self::evaluate($tenant, $assetId, $actor);
        return array_keys($changes);
    }

    /** Copies discovered values into the baseline (the first baseline, or accepting an authorised change). Fields the scanner did not report are skipped. */
    public static function capture(int $tenant, int $assetId, array $fields, string $ref, string $reason, string $actor): array
    {
        $d = self::discovered($tenant, $assetId);
        if ($d === null) throw new ApiException(409, 'not_scanned', 'This asset has not been scanned yet, so there is nothing to copy.');
        $had = (bool)Db::val('SELECT 1 FROM asset_baseline WHERE asset_id = ?', [$assetId]);
        $vals = [];
        foreach (self::FIELDS as $f => $_) {
            if ($fields && !in_array($f, $fields, true)) continue;
            if (($d[$f] ?? null) === null || $d[$f] === '') continue;
            if (self::FIELDS[$f][1] === 'bool' && !$fields) { if ((int)$d[$f] === 1) $vals[$f] = 1; continue; }   // an initial baseline requires only what is on
            $vals[$f] = $d[$f];
        }
        $vals = self::clean($vals);
        if (!$vals) throw new ApiException(409, 'nothing_to_copy', 'The scan has no values for these fields.');
        return self::apply($tenant, $assetId, $vals, $ref, $reason, $actor, $had ? 'accept_discovered' : 'initial');
    }

    // ---------------- licensed software ----------------

    public static function addLicence(int $tenant, int $assetId, array $b, string $ref, string $reason, string $actor): int
    {
        [$ref, $reason] = self::need($ref, $reason);
        $a = Db::one('SELECT hostname FROM assets WHERE id = ? AND tenant_id = ?', [$assetId, $tenant]);
        if (!$a) throw new ApiException(404, 'not_found', 'Unknown asset.');
        $name = trim((string)($b['name'] ?? '')); $pub = trim((string)($b['publisher'] ?? '')); $type = (string)($b['license_type'] ?? 'other');
        if ($name === '' || mb_strlen($name) > 190) throw new ApiException(422, 'validation_failed', 'Software name is required (up to 190 characters).', ['name' => 'required']);
        if ($name === '*' && $pub === '') throw new ApiException(422, 'validation_failed', 'A publisher is required when the name is *.', ['publisher' => 'required']);
        if (!isset(self::LICENSE_TYPES[$type])) throw new ApiException(422, 'validation_failed', 'Unknown licence type.', ['license_type' => 'invalid']);
        $exp = trim((string)($b['expires_on'] ?? '')); $d = $exp === '' ? null : \DateTime::createFromFormat('!Y-m-d', $exp);
        if ($exp !== '' && (!$d || $d->format('Y-m-d') !== $exp)) throw new ApiException(422, 'validation_failed', 'Expiry must be a date (YYYY-MM-DD).', ['expires_on' => 'invalid']);
        if ((int)Db::val('SELECT COUNT(*) FROM asset_licensed_software WHERE asset_id = ?', [$assetId]) >= 300) throw new ApiException(409, 'limit', 'An asset can list 300 licensed products at most.');
        if (Db::val('SELECT 1 FROM asset_licensed_software WHERE asset_id = ? AND name = ?', [$assetId, $name])) throw new ApiException(409, 'duplicate', 'This product is already in the licensed list.');
        $ref2 = trim((string)($b['license_ref'] ?? ''));
        Db::run('INSERT INTO asset_licensed_software (tenant_id, asset_id, name, publisher, license_type, license_ref, expires_on, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?)',
            [$tenant, $assetId, $name, $pub === '' ? null : mb_substr($pub, 0, 150), $type, $ref2 === '' ? null : mb_substr($ref2, 0, 100), $exp === '' ? null : $exp, mb_substr($actor, 0, 100), gmdate('Y-m-d H:i:s')]);
        $id = (int)Db::insertId();
        Db::run("INSERT INTO asset_baseline_changes (tenant_id, asset_id, field, old_value, new_value, change_ref, reason, origin, changed_by, changed_at) VALUES (?,?, 'licensed_software', NULL, ?, ?,?, 'manual', ?, ?)",
            [$tenant, $assetId, mb_substr($name, 0, 400), $ref, $reason, mb_substr($actor, 0, 100), gmdate('Y-m-d H:i:s')]);
        Audit::log($actor, 'asset_licence_added', $a['hostname'], ['product' => $name, 'change_ref' => $ref], $tenant);
        self::evaluate($tenant, $assetId, $actor);
        return $id;
    }

    public static function removeLicence(int $tenant, int $assetId, int $id, string $ref, string $reason, string $actor): void
    {
        [$ref, $reason] = self::need($ref, $reason);
        $l = Db::one('SELECT l.name, a.hostname FROM asset_licensed_software l JOIN assets a ON a.id = l.asset_id WHERE l.id = ? AND l.asset_id = ? AND l.tenant_id = ?', [$id, $assetId, $tenant]);
        if (!$l) throw new ApiException(404, 'not_found', 'Unknown licensed product.');
        Db::run('DELETE FROM asset_licensed_software WHERE id = ?', [$id]);
        Db::run("INSERT INTO asset_baseline_changes (tenant_id, asset_id, field, old_value, new_value, change_ref, reason, origin, changed_by, changed_at) VALUES (?,?, 'licensed_software', ?, NULL, ?,?, 'manual', ?, ?)",
            [$tenant, $assetId, mb_substr($l['name'], 0, 400), $ref, $reason, mb_substr($actor, 0, 100), gmdate('Y-m-d H:i:s')]);
        Audit::log($actor, 'asset_licence_removed', $l['hostname'], ['product' => $l['name'], 'change_ref' => $ref], $tenant);
        self::evaluate($tenant, $assetId, $actor);
    }
}
