<?php
declare(strict_types=1);

namespace Saip;

/** Fleet security picture from what scans already stored: TPM, Secure Boot, firewall, antivirus, BitLocker and patches. Read-only; no account names or file paths. */
final class SecurityPosture
{
    public const STALE_PATCH_DAYS = 60;
    private const LIVE = "a.state = 'managed' AND a.lifecycle_status NOT IN ('disposed','retired')";

    private static function bool(?string $detail): ?bool
    {
        $d = json_decode((string)$detail, true); $v = is_array($d) ? ($d[0] ?? null) : null;
        return $v === null ? null : (bool)$v;
    }

    /** @return array{summary:array<string,int>,rows:list<array<string,mixed>>} */
    public static function posture(int $t, int $staleDays = self::STALE_PATCH_DAYS): array
    {
        $live = self::LIVE;
        $rows = Db::all("SELECT a.id, a.hostname, a.type_key, a.os_name, h.os_version, h.tpm_present, h.secure_boot, h.scanned_at,
                (SELECT COUNT(*) FROM asset_patches p WHERE p.asset_id = a.id AND p.is_active = 1) AS patches,
                (SELECT MAX(p.installed_on) FROM asset_patches p WHERE p.asset_id = a.id AND p.is_active = 1) AS last_patch
            FROM assets a JOIN asset_hardware h ON h.asset_id = a.id WHERE a.tenant_id = ? AND $live ORDER BY a.hostname LIMIT 5000", [$t]);
        $items = [];
        foreach (Db::all("SELECT i.asset_id, i.kind, i.name, i.detail FROM asset_inventory_items i JOIN assets a ON a.id = i.asset_id WHERE a.tenant_id = ? AND $live AND i.kind IN ('firewall','antivirus','bitlocker')", [$t]) as $i) $items[(int)$i['asset_id']][$i['kind']][] = $i;
        $sum = ['devices' => count($rows), 'no_tpm' => 0, 'secure_boot_off' => 0, 'firewall_off' => 0, 'no_antivirus' => 0, 'bitlocker_off' => 0, 'patches_stale' => 0, 'with_issues' => 0];
        $out = [];
        foreach ($rows as $r) {
            $id = (int)$r['id']; $it = $items[$id] ?? [];
            $fw = $it['firewall'] ?? []; $on = array_filter($fw, fn ($x) => self::bool($x['detail']) === true); $fwState = !$fw ? null : (count($on) === count($fw) ? 'on' : ($on ? 'partial' : 'off'));
            $av = array_map(static fn ($x) => $x['name'], $it['antivirus'] ?? []);
            $bl = $it['bitlocker'] ?? []; $blOn = array_filter($bl, static function ($x) { $d = json_decode((string)$x['detail'], true); return preg_match('/^(on|1|protected)/i', (string)($d[0] ?? '')) === 1; });
            $blState = !$bl ? null : (count($blOn) === count($bl) ? 'on' : ($blOn ? 'partial' : 'off'));
            $days = $r['last_patch'] ? (int)floor((time() - strtotime((string)$r['last_patch'])) / 86400) : null;
            $issues = [];
            if ($r['tpm_present'] !== null && !(int)$r['tpm_present']) { $issues[] = 'No TPM'; $sum['no_tpm']++; }
            if ($r['secure_boot'] !== null && !(int)$r['secure_boot']) { $issues[] = 'Secure Boot off'; $sum['secure_boot_off']++; }
            if ($fwState === 'off' || $fwState === 'partial') { $issues[] = $fwState === 'off' ? 'Firewall off' : 'Firewall partly off'; $sum['firewall_off']++; }
            if ($it && !$av) { $issues[] = 'No antivirus reported'; $sum['no_antivirus']++; }
            if ($blState === 'off' || $blState === 'partial') { $issues[] = 'BitLocker not protecting'; $sum['bitlocker_off']++; }
            if ($days !== null && $days > $staleDays) { $issues[] = "No patch for $days days"; $sum['patches_stale']++; }
            if ($issues) $sum['with_issues']++;
            $out[] = ['id' => $id, 'hostname' => $r['hostname'], 'type' => $r['type_key'] ? AssetTypes::label($r['type_key']) : 'Unclassified', 'os' => trim(($r['os_name'] ?? '') . ' ' . ($r['os_version'] ?? '')),
                'tpm' => $r['tpm_present'] === null ? null : (bool)(int)$r['tpm_present'], 'secure_boot' => $r['secure_boot'] === null ? null : (bool)(int)$r['secure_boot'], 'firewall' => $fwState, 'antivirus' => $av, 'bitlocker' => $blState,
                'patches' => (int)$r['patches'], 'last_patch' => $r['last_patch'], 'patch_days' => $days, 'scanned_at' => $r['scanned_at'], 'issues' => $issues];
        }
        return ['summary' => $sum, 'rows' => $out];
    }

    /** Installed hotfixes across the fleet. @return list<array<string,mixed>> */
    public static function hotfixes(int $t): array
    {
        return array_map(static fn ($r) => ['hotfix_id' => $r['hotfix_id'], 'description' => $r['description'], 'devices' => (int)$r['devices'], 'latest' => $r['latest']],
            Db::all('SELECT p.hotfix_id, MAX(p.description) AS description, COUNT(DISTINCT p.asset_id) AS devices, MAX(p.installed_on) AS latest FROM asset_patches p JOIN assets a ON a.id = p.asset_id
                     WHERE a.tenant_id = ? AND p.is_active = 1 AND a.state <> \'ignored\' GROUP BY p.hotfix_id ORDER BY devices DESC, latest DESC LIMIT 500', [$t]));
    }
}
