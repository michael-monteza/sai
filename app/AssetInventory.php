<?php
declare(strict_types=1);

namespace Saip;

/**
 * Hardware and software inventory of an asset. One snapshot format is used by the collector and by uploaded scan files:
 * {system:{...}, software:[], patches:[], disks:[], network:[], bitlocker:[], antivirus:[], firewall:[], local_admins:[], listening_ports:[]}.
 * Values are clipped and cleaned here; unknown keys are ignored. Windows usernames (for example "last_logged_user") are never stored.
 */
final class AssetInventory
{
    private const MAX = ['software' => 3000, 'patches' => 1500, 'disks' => 30, 'network' => 30, 'bitlocker' => 30, 'antivirus' => 20, 'firewall' => 6, 'local_admins' => 100, 'listening_ports' => 300, 'services' => 1500, 'certificates' => 500, 'accounts' => 200];

    /** Scan categories an agent can report, and the stored kinds each one owns. A scan only replaces what its categories cover. */
    public const CATEGORIES = ['identity', 'hardware', 'software', 'security', 'network', 'services', 'certificates', 'ports', 'connections', 'accounts', 'roles'];
    private const KINDS = ['hardware' => ['disk'], 'security' => ['bitlocker', 'antivirus', 'firewall', 'local_admin'], 'network' => ['network'], 'ports' => ['port']];

    private static function s(mixed $v, int $max): ?string
    {
        if (!is_string($v) && !is_int($v) && !is_float($v)) return null;
        $v = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)$v) ?? '');
        return $v === '' ? null : mb_substr($v, 0, $max);
    }
    private static function n(mixed $v, int $max = PHP_INT_MAX): ?int { return is_numeric($v) && $v >= 0 && $v <= $max ? (int)$v : null; }
    private static function b(mixed $v): ?int { return $v === null || $v === '' ? null : ((is_bool($v) ? $v : in_array(strtolower((string)$v), ['1', 'true', 'yes', 'on'], true)) ? 1 : 0); }
    private static function d(mixed $v): ?string
    {
        $v = self::s($v, 20); if ($v === null) return null;
        foreach (['!Y-m-d', '!Ymd', '!m/d/Y', '!Y-m-d\TH:i:s'] as $f) { $d = \DateTime::createFromFormat($f, $v); if ($d && $d->format(ltrim($f, '!')) === $v) return $d->format('Y-m-d'); }
        return null;
    }
    private static function num(mixed $v): string { return is_numeric($v) ? (string)round((float)$v, 1) : ''; }

    /** Cleans the scan report an agent attaches: which categories ran and how each went. Reasons are clipped plain text, never account names. */
    private static function scanReport(mixed $r): ?array
    {
        if (!is_array($r) || !is_array($r['categories'] ?? null)) return null;
        $cats = [];
        foreach (array_slice($r['categories'], 0, 20) as $c) {
            $name = is_array($c) ? self::s($c['name'] ?? null, 20) : null;
            if ($name === null || !in_array($name, self::CATEGORIES, true) || isset($cats[$name])) continue;
            $status = in_array($c['status'] ?? '', ['ok', 'skipped', 'failed'], true) ? $c['status'] : 'failed';
            $cats[$name] = ['name' => $name, 'status' => $status, 'items' => (int)(self::n($c['items'] ?? null, 10000000) ?? 0), 'ms' => self::n($c['ms'] ?? null, 86400000), 'reason' => self::s($c['reason'] ?? null, 200)];
        }
        if (!$cats) return null;
        $agent = in_array($r['agent'] ?? '', ['collector', 'standalone'], true) ? $r['agent'] : 'unknown';
        return ['agent' => $agent, 'version' => self::s($r['version'] ?? null, 20), 'preset' => self::s($r['preset'] ?? null, 60), 'duration_ms' => self::n($r['duration_ms'] ?? null, 86400000), 'categories' => array_values($cats)];
    }

    /** @return array<string,mixed> cleaned snapshot; throws when there is nothing usable */
    public static function normalize(array $in): array
    {
        $sys = is_array($in['system'] ?? null) ? $in['system'] : [];
        $out = ['system' => [
            'hostname' => Validator::computerName(is_string($sys['hostname'] ?? null) ? $sys['hostname'] : null), 'serial_number' => Validator::serial($sys['serial_number'] ?? null), 'machine_guid' => Validator::uuid($sys['machine_guid'] ?? null),
            'manufacturer' => self::s($sys['manufacturer'] ?? null, 100), 'model' => self::s($sys['model'] ?? null, 150), 'bios_version' => self::s($sys['bios_version'] ?? null, 100),
            'os_name' => self::s($sys['os_name'] ?? null, 100), 'os_version' => self::s($sys['os_version'] ?? null, 100), 'os_build' => self::s($sys['os_build'] ?? null, 50),
            'cpu' => self::s($sys['cpu'] ?? null, 150), 'cpu_cores' => self::n($sys['cpu_cores'] ?? null, 1024), 'ram_mb' => self::n($sys['ram_mb'] ?? null, 100000000),
            'domain' => self::s($sys['domain'] ?? null, 150), 'machine_type' => self::s($sys['machine_type'] ?? null, 40),
            'tpm_present' => self::b($sys['tpm_present'] ?? null), 'secure_boot' => self::b($sys['secure_boot_enabled'] ?? $sys['secure_boot'] ?? null),
        ]];
        $list = static fn (string $k): array => array_slice(array_values(array_filter(is_array($in[$k] ?? null) ? $in[$k] : [], 'is_array')), 0, self::MAX[$k]);
        $out['software'] = []; foreach ($list('software') as $r) if (($n = self::s($r['name'] ?? null, 190)) !== null) $out['software'][$n . "\0" . (self::s($r['version'] ?? null, 80) ?? '')] = ['name' => $n, 'version' => self::s($r['version'] ?? null, 80) ?? '', 'publisher' => self::s($r['publisher'] ?? null, 150), 'install_date' => self::d($r['install_date'] ?? null)];
        $out['patches'] = []; foreach ($list('patches') as $r) if (($h = self::s($r['hotfix_id'] ?? null, 40)) !== null) $out['patches'][$h] = ['hotfix_id' => $h, 'description' => self::s($r['description'] ?? null, 150), 'installed_on' => self::d($r['installed_on'] ?? null)];
        $items = [];
        foreach ($list('disks') as $r) if (($n = self::s($r['drive_letter'] ?? null, 20)) !== null) $items[] = ['disk', $n, [self::s($r['label'] ?? null, 60), self::num($r['total_gb'] ?? null), self::num($r['free_gb'] ?? null), self::s($r['media_type'] ?? null, 20)]];
        foreach ($list('network') as $r) if (($n = self::s($r['adapter_name'] ?? null, 150)) !== null) $items[] = ['network', $n, [self::s($r['mac_address'] ?? null, 17), self::s($r['ip_address'] ?? null, 100), self::s($r['gateway'] ?? null, 60), self::b($r['dhcp_enabled'] ?? null)]];
        foreach ($list('bitlocker') as $r) if (($n = self::s($r['mount_point'] ?? null, 20)) !== null) $items[] = ['bitlocker', $n, [self::s($r['protection_status'] ?? null, 30), self::n($r['encryption_percent'] ?? null, 100), self::s($r['volume_type'] ?? null, 30)]];
        foreach ($list('antivirus') as $r) if (($n = self::s($r['name'] ?? null, 150)) !== null) $items[] = ['antivirus', $n, [self::s($r['state'] ?? $r['state_code'] ?? null, 40)]];
        foreach ($list('firewall') as $r) if (($n = self::s($r['profile'] ?? null, 30)) !== null) $items[] = ['firewall', $n, [self::b($r['enabled'] ?? null)]];
        foreach ($list('local_admins') as $r) if (($n = self::s($r['name'] ?? $r['principal'] ?? null, 190)) !== null) $items[] = ['local_admin', $n, [self::s($r['object_type'] ?? null, 30)]];
        foreach ($list('listening_ports') as $r) if (self::n($r['local_port'] ?? null, 65535) !== null) $items[] = ['port', strtoupper(self::s($r['protocol'] ?? 'TCP', 5) ?? 'TCP') . '/' . (int)$r['local_port'], [self::s($r['local_address'] ?? null, 60), self::s($r['process_name'] ?? null, 100)]];
        $out['items'] = $items;
        $out['services'] = []; foreach ($list('services') as $r) if (($n = self::s($r['name'] ?? null, 190)) !== null) $out['services'][$n] = ['name' => $n, 'display_name' => self::s($r['display_name'] ?? null, 255), 'state' => self::s($r['state'] ?? null, 20), 'start_mode' => self::s($r['start_mode'] ?? null, 20), 'run_as' => self::s($r['run_as'] ?? null, 190)];
        $out['certificates'] = [];
        foreach ($list('certificates') as $r) {
            $tp = strtoupper((string)self::s($r['thumbprint'] ?? null, 40)); if (!preg_match('/^[A-F0-9]{40}$/', $tp)) continue;
            $st = self::s($r['store'] ?? null, 40);
            $out['certificates'][$tp . '|' . $st] = ['thumbprint' => $tp, 'store' => $st, 'subject' => self::s($r['subject'] ?? null, 300), 'issuer' => self::s($r['issuer'] ?? null, 300), 'not_before' => self::d($r['not_before'] ?? null), 'not_after' => self::d($r['not_after'] ?? null), 'key_size' => self::n($r['key_size'] ?? null, 65535), 'self_signed' => self::b($r['self_signed'] ?? null)];
        }
        $out['accounts'] = [];
        foreach ($list('accounts') as $r) if (($n = self::s($r['name'] ?? null, 190)) !== null) $out['accounts'][$n] = ['name' => $n, 'account_type' => in_array($r['account_type'] ?? '', ['local', 'domain', 'service'], true) ? $r['account_type'] : 'local', 'is_enabled' => self::b($r['enabled'] ?? $r['is_enabled'] ?? null), 'is_admin' => (int)(self::b($r['is_admin'] ?? null) ?? 0), 'password_required' => self::b($r['password_required'] ?? null), 'last_logon' => self::d($r['last_logon'] ?? null)];
        $out['accounts'] = array_values($out['accounts']);
        $out['roles'] = ServiceDiscovery::cleanRoles($in['server_roles'] ?? null);
        $out['services'] = array_values($out['services']); $out['certificates'] = array_values($out['certificates']);
        $out['connections'] = Dependencies::clean($in['connections'] ?? null);
        $out['scan'] = self::scanReport($in['scan'] ?? null);
        // null = an older agent or a legacy file that does not say what it scanned: everything it sent replaces what is stored (the previous behaviour).
        $out['scanned'] = $out['scan'] === null ? null : array_values(array_map(static fn ($c) => $c['name'], array_filter($out['scan']['categories'], static fn ($c) => $c['status'] === 'ok')));
        if (!array_filter($out['system']) && !$out['software'] && !$out['patches'] && !$items && !$out['services'] && !$out['certificates'] && !$out['connections'] && !$out['accounts']) throw new ApiException(422, 'invalid_file', 'The scan has no usable inventory data.');
        $out['software'] = array_values($out['software']); $out['patches'] = array_values($out['patches']);
        return $out;
    }

    /** Finds the asset a scan belongs to (never an ignored one): serial number, then machine GUID, then host name. */
    public static function match(int $tenant, array $system): ?array
    {
        foreach ([['serial_number', $system['serial_number'] ?? null], ['machine_guid', $system['machine_guid'] ?? null], ['hostname', $system['hostname'] ?? null]] as [$col, $v]) {
            if ($v === null) continue;
            $rows = Db::all("SELECT id, hostname FROM assets WHERE tenant_id = ? AND $col = ? AND state <> 'ignored' ORDER BY (state = 'managed') DESC, id LIMIT 2", [$tenant, $v]);
            if ($rows) return $rows[0] + ['by' => $col];
        }
        return null;
    }

    /** Replaces the stored inventory of the asset with this snapshot. Software and patches keep their first-seen date and are marked inactive when they disappear. */
    public static function store(int $tenant, int $assetId, array $n, string $source): array
    {
        $sys = $n['system']; $now = gmdate('Y-m-d H:i:s'); $scanned = $n['scanned'] ?? null;
        // Only categories the licence covers are stored. What is already stored for the others is kept untouched (never wiped), it is just not updated.
        $lic = Licensing::scanCategories($tenant);
        if (array_diff(self::CATEGORIES, $lic)) $scanned = $scanned === null ? $lic : array_values(array_intersect($scanned, $lic));   // everything licensed: behave exactly as before
        $has = static fn (string $c): bool => $scanned === null || in_array($c, $scanned, true);
        $pdo = Db::pdo(); $pdo->beginTransaction();
        try {
            Db::run('UPDATE assets SET manufacturer = COALESCE(manufacturer, ?), model = COALESCE(model, ?), os_name = COALESCE(?, os_name), serial_number = COALESCE(serial_number, ?), machine_guid = COALESCE(machine_guid, ?), updated_at = UTC_TIMESTAMP() WHERE id = ? AND tenant_id = ?',
                [$sys['manufacturer'], $sys['model'], $sys['os_name'], $sys['serial_number'], $sys['machine_guid'], $assetId, $tenant]);
            if ($has('hardware')) Db::run('INSERT INTO asset_hardware (asset_id, tenant_id, bios_version, os_version, os_build, cpu, cpu_cores, ram_mb, domain, machine_type, tpm_present, secure_boot, source, scanned_at, manufacturer, model, serial_number, os_name, hostname_seen) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                     ON DUPLICATE KEY UPDATE bios_version = VALUES(bios_version), os_version = VALUES(os_version), os_build = VALUES(os_build), cpu = VALUES(cpu), cpu_cores = VALUES(cpu_cores), ram_mb = VALUES(ram_mb), domain = VALUES(domain),
                        machine_type = VALUES(machine_type), tpm_present = VALUES(tpm_present), secure_boot = VALUES(secure_boot), source = VALUES(source), scanned_at = VALUES(scanned_at),
                        manufacturer = VALUES(manufacturer), model = VALUES(model), serial_number = VALUES(serial_number), os_name = VALUES(os_name), hostname_seen = VALUES(hostname_seen)',
                [$assetId, $tenant, $sys['bios_version'], $sys['os_version'], $sys['os_build'], $sys['cpu'], $sys['cpu_cores'], $sys['ram_mb'], $sys['domain'], $sys['machine_type'], $sys['tpm_present'], $sys['secure_boot'], $source, $now, $sys['manufacturer'], $sys['model'], $sys['serial_number'], $sys['os_name'], $sys['hostname']]);
            if ($has('software')) {
                Db::run('UPDATE asset_software SET is_active = 0 WHERE asset_id = ?', [$assetId]);
                $st = $pdo->prepare('INSERT INTO asset_software (asset_id, tenant_id, name, version, publisher, install_date, is_active, first_seen, last_seen) VALUES (?,?,?,?,?,?,1,?,?)
                                     ON DUPLICATE KEY UPDATE publisher = VALUES(publisher), install_date = VALUES(install_date), is_active = 1, last_seen = VALUES(last_seen)');
                foreach ($n['software'] as $r) $st->execute([$assetId, $tenant, $r['name'], $r['version'], $r['publisher'], $r['install_date'], $now, $now]);
            }
            if ($has('software')) {
                Db::run('UPDATE asset_patches SET is_active = 0 WHERE asset_id = ?', [$assetId]);
                $st = $pdo->prepare('INSERT INTO asset_patches (asset_id, hotfix_id, description, installed_on, is_active, first_seen, last_seen) VALUES (?,?,?,?,1,?,?)
                                     ON DUPLICATE KEY UPDATE description = VALUES(description), installed_on = VALUES(installed_on), is_active = 1, last_seen = VALUES(last_seen)');
                foreach ($n['patches'] as $r) $st->execute([$assetId, $r['hotfix_id'], $r['description'], $r['installed_on'], $now, $now]);
            }
            $kinds = $scanned === null ? null : array_merge([], ...array_map(static fn ($c) => self::KINDS[$c] ?? [], $scanned));
            if ($kinds === null) Db::run('DELETE FROM asset_inventory_items WHERE asset_id = ?', [$assetId]);
            elseif ($kinds) Db::run('DELETE FROM asset_inventory_items WHERE asset_id = ? AND kind IN (' . implode(',', array_fill(0, count($kinds), '?')) . ')', [$assetId, ...$kinds]);
            $st = $pdo->prepare('INSERT INTO asset_inventory_items (asset_id, kind, name, detail) VALUES (?,?,?,?)');
            foreach ($n['items'] as [$kind, $name, $detail]) if ($kinds === null || in_array($kind, $kinds, true)) $st->execute([$assetId, $kind, $name, mb_substr((string)json_encode($detail, JSON_UNESCAPED_UNICODE), 0, 600)]);
            if ($scanned !== null && in_array('services', $scanned, true)) {
                Db::run('UPDATE asset_services SET is_active = 0 WHERE asset_id = ?', [$assetId]);
                $st = $pdo->prepare('INSERT INTO asset_services (asset_id, tenant_id, name, display_name, state, start_mode, run_as, is_active, first_seen, last_seen) VALUES (?,?,?,?,?,?,?,1,?,?)
                                     ON DUPLICATE KEY UPDATE display_name = VALUES(display_name), state = VALUES(state), start_mode = VALUES(start_mode), run_as = VALUES(run_as), is_active = 1, last_seen = VALUES(last_seen)');
                foreach ($n['services'] as $r) $st->execute([$assetId, $tenant, $r['name'], $r['display_name'], $r['state'], $r['start_mode'], $r['run_as'], $now, $now]);
            }
            if ($scanned !== null && in_array('certificates', $scanned, true)) {
                Db::run('UPDATE asset_certificates SET is_active = 0 WHERE asset_id = ?', [$assetId]);
                $st = $pdo->prepare('INSERT INTO asset_certificates (asset_id, tenant_id, thumbprint, store, subject, issuer, not_before, not_after, key_size, self_signed, is_active, first_seen, last_seen) VALUES (?,?,?,?,?,?,?,?,?,?,1,?,?)
                                     ON DUPLICATE KEY UPDATE subject = VALUES(subject), issuer = VALUES(issuer), not_before = VALUES(not_before), not_after = VALUES(not_after), key_size = VALUES(key_size), self_signed = VALUES(self_signed), is_active = 1, last_seen = VALUES(last_seen)');
                foreach ($n['certificates'] as $r) $st->execute([$assetId, $tenant, $r['thumbprint'], $r['store'], $r['subject'], $r['issuer'], $r['not_before'], $r['not_after'], $r['key_size'], $r['self_signed'], $now, $now]);
            }
            // Server roles (features, IIS sites, share names, DHCP scopes, DNS zones) are stored only when the company has switched role collection on.
            if ($scanned !== null && in_array('roles', $scanned, true) && (int)Db::val('SELECT roles_enabled FROM tenants WHERE id = ?', [$tenant]) === 1) {
                Db::run('DELETE FROM asset_roles WHERE asset_id = ?', [$assetId]);
                $st = $pdo->prepare('INSERT INTO asset_roles (asset_id, tenant_id, kind, name, detail, last_seen) VALUES (?,?,?,?,?,?)');
                foreach ($n['roles'] as $r) $st->execute([$assetId, $tenant, $r['kind'], $r['name'], $r['detail'], $now]);
                try { Virtualization::link($tenant, $assetId); } catch (\Throwable $e) { error_log('vm link: ' . $e->getMessage()); }
            }
            // Accounts are stored only when the company has switched account collection on. Otherwise they are dropped, never kept "just in case".
            if ($scanned !== null && in_array('accounts', $scanned, true) && (int)Db::val('SELECT accounts_enabled FROM tenants WHERE id = ?', [$tenant]) === 1) {
                Db::run('UPDATE asset_accounts SET is_active = 0 WHERE asset_id = ?', [$assetId]);
                $st = $pdo->prepare('INSERT INTO asset_accounts (asset_id, tenant_id, name, account_type, is_enabled, is_admin, password_required, last_logon, is_active, first_seen, last_seen) VALUES (?,?,?,?,?,?,?,?,1,?,?)
                                     ON DUPLICATE KEY UPDATE account_type = VALUES(account_type), is_enabled = VALUES(is_enabled), is_admin = VALUES(is_admin), password_required = VALUES(password_required), last_logon = VALUES(last_logon), is_active = 1, last_seen = VALUES(last_seen)');
                foreach ($n['accounts'] as $r) $st->execute([$assetId, $tenant, $r['name'], $r['account_type'], $r['is_enabled'], $r['is_admin'], $r['password_required'], $r['last_logon'], $now, $now]);
            }
            if ($scanned !== null && in_array('connections', $scanned, true)) Dependencies::record($tenant, $assetId, $n['connections'], $now);
            self::recordRun($tenant, $assetId, $n, $source, $now);
            $pdo->commit();
        } catch (\Throwable $e) { $pdo->rollBack(); throw $e; }
        try { ServiceDiscovery::run($tenant, [$assetId]); } catch (\Throwable $e) { error_log('service discovery: ' . $e->getMessage()); }
        try { TypeRules::apply($tenant, [$assetId]); } catch (\Throwable $e) { error_log('type rules: ' . $e->getMessage()); }
        // Compare the new scan with the managed baseline and flag deviations at once. A failure here must never lose the scan that was just stored.
        try { Baseline::evaluate($tenant, $assetId, 'scanner'); } catch (\Throwable $e) { error_log('baseline evaluate: ' . $e->getMessage()); }
        return ['software' => count($n['software']), 'patches' => count($n['patches']), 'items' => count($n['items'])];
    }

    /** Records one scan run and the latest result per category. A scan with no report (older agent, hand-made file) still counts as a run. */
    private static function recordRun(int $tenant, int $assetId, array $n, string $source, string $now): void
    {
        $r = $n['scan'];
        $cats = $r['categories'] ?? [];
        $ok = count(array_filter($cats, static fn ($c) => $c['status'] === 'ok')); $bad = count(array_filter($cats, static fn ($c) => $c['status'] === 'failed'));
        $status = !$cats || !$bad ? 'complete' : ($ok ? 'partial' : 'failed');
        $items = array_sum(array_column($cats, 'items')) ?: count($n['software']) + count($n['patches']) + count($n['items']);
        $type = $r['agent'] ?? ($source === 'collector' ? 'collector' : ($source === 'upload' ? 'upload' : 'unknown'));
        Db::run('INSERT INTO asset_scan_runs (tenant_id, asset_id, agent_type, agent_version, preset, status, items, duration_ms, categories, received_at) VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$tenant, $assetId, $type, $r['version'] ?? null, $r['preset'] ?? null, $status, $items, $r['duration_ms'] ?? null, json_encode($cats, JSON_UNESCAPED_UNICODE), $now]);
        Db::run('DELETE FROM asset_scan_runs WHERE asset_id = ? AND id NOT IN (SELECT id FROM (SELECT id FROM asset_scan_runs WHERE asset_id = ? ORDER BY id DESC LIMIT 100) k)', [$assetId, $assetId]);   // keep the last 100 per asset
        foreach ($cats as $c) {
            Db::run('INSERT INTO asset_scan_status (asset_id, category, status, items, reason, last_run_at, last_ok_at) VALUES (?,?,?,?,?,?,?)
                     ON DUPLICATE KEY UPDATE status = VALUES(status), items = VALUES(items), reason = VALUES(reason), last_run_at = VALUES(last_run_at), last_ok_at = IF(VALUES(status) = \'ok\', VALUES(last_run_at), last_ok_at)',
                [$assetId, $c['name'], $c['status'], $c['items'], $c['reason'], $now, $c['status'] === 'ok' ? $now : null]);
        }
    }

    /** @return array<string,mixed> everything stored for one asset of the company */
    public static function get(int $tenant, int $assetId, bool $security = true, bool $identity = true): array
    {
        $on = static fn (string $m): bool => Licensing::moduleOn($tenant, $m);   // detail modules: stored data of an unlicensed module is kept but not shown
        $kindModule = ['disk' => 'detail_hardware', 'network' => 'detail_connections', 'bitlocker' => 'detail_security', 'antivirus' => 'detail_security', 'firewall' => 'detail_security', 'port' => 'detail_security', 'local_admin' => 'detail_accounts'];
        $hw = !$on('detail_hardware') ? null : Db::one('SELECT h.*, a.manufacturer, a.model FROM asset_hardware h JOIN assets a ON a.id = h.asset_id WHERE h.asset_id = ? AND h.tenant_id = ?', [$assetId, $tenant]);
        $items = [];
        foreach (Db::all('SELECT kind, name, detail FROM asset_inventory_items WHERE asset_id = ? ORDER BY kind, name', [$assetId]) as $r) if ($on($kindModule[$r['kind']] ?? 'asset_discovery') && ($security || !in_array($r['kind'], ['port'], true)) && ($identity || $r['kind'] !== 'local_admin')) $items[$r['kind']][] = ['name' => $r['name'], 'detail' => json_decode((string)$r['detail'], true) ?: []];
        return [
            'hardware' => $hw ?: null,
            'software' => !$on('detail_software') ? [] : Db::all('SELECT name, version, publisher, install_date, is_active, first_seen, last_seen FROM asset_software WHERE asset_id = ? AND tenant_id = ? ORDER BY is_active DESC, name LIMIT 3000', [$assetId, $tenant]),
            'patches' => !$on('detail_security') ? [] : Db::all('SELECT hotfix_id, description, installed_on, is_active FROM asset_patches WHERE asset_id = ? ORDER BY is_active DESC, installed_on DESC, hotfix_id LIMIT 1500', [$assetId]),
            'items' => $items,
            // Services (with the account they run as) and certificates are security detail: only for roles holding assets.security.read.
            'services' => $security && $on('detail_services') ? Db::all('SELECT name, display_name, state, start_mode, run_as, is_active, first_seen, last_seen FROM asset_services WHERE asset_id = ? AND tenant_id = ? ORDER BY is_active DESC, name LIMIT 1500', [$assetId, $tenant]) : [],
            'certificates' => $security && $on('detail_security') ? Db::all('SELECT thumbprint, store, subject, issuer, not_before, not_after, key_size, self_signed, is_active, DATEDIFF(not_after, CURDATE()) AS days_left FROM asset_certificates WHERE asset_id = ? AND tenant_id = ? ORDER BY is_active DESC, (not_after IS NULL), not_after LIMIT 500', [$assetId, $tenant]) : [],
            'containers' => !$on('detail_services') ? [] : Db::all("SELECT name, detail, last_seen FROM asset_roles WHERE asset_id = ? AND tenant_id = ? AND kind = 'container' ORDER BY name", [$assetId, $tenant]),
            'scan_status' => Db::all('SELECT category, status, items, reason, last_run_at, last_ok_at FROM asset_scan_status WHERE asset_id = ? ORDER BY category', [$assetId]),
            'scan_runs' => Db::all('SELECT agent_type, agent_version, preset, status, items, duration_ms, received_at FROM asset_scan_runs WHERE tenant_id = ? AND asset_id = ? ORDER BY id DESC LIMIT 15', [$tenant, $assetId]),
        ];
    }
}
