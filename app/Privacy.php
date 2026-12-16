<?php
declare(strict_types=1);

namespace Saip;

/**
 * Privacy registers (Phase 2) for the NPC / Data Privacy Act view: which AI services may receive personal data, the privacy impact
 * assessment (PIA) for each, the vendors that process it, and the company's data protection officer and NPC registration details.
 * Stores categories, purposes and the status of paperwork only. The DPO name and email are personal data: shown only to people who can edit.
 */
final class Privacy
{
    public const BASES = ['consent' => 'Consent', 'contract' => 'Contract', 'legal_obligation' => 'Legal obligation', 'vital_interest' => 'Vital interest',
        'public_task' => 'Public function', 'legitimate_interest' => 'Legitimate interest'];
    public const PIA = ['not_started', 'in_progress', 'completed', 'not_required'];
    public const DPA = ['none', 'requested', 'signed', 'expired'];
    private const COMPANY = ['dpo_name' => 'privacy_dpo_name', 'dpo_email' => 'privacy_dpo_email', 'npc_registration_no' => 'privacy_npc_reg_no', 'npc_registration_renewal' => 'privacy_npc_reg_renewal'];

    // ---- shared validation ----
    private static function text(array $in, string $k, int $max, mixed $old = null): ?string
    {
        if (!array_key_exists($k, $in)) return $old === null ? null : (string)$old;
        $v = $in[$k];
        if ($v === null || $v === '') return null;
        if (!is_string($v) || mb_strlen(trim($v)) > $max) throw new ApiException(422, 'validation_failed', "$k is invalid or too long.", [$k => 'invalid']);
        return trim($v);
    }

    private static function date(array $in, string $k, mixed $old = null): ?string
    {
        if (!array_key_exists($k, $in)) return $old === null ? null : (string)$old;
        $v = $in[$k];
        if ($v === null || $v === '') return null;
        if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4))) throw new ApiException(422, 'validation_failed', "$k must be a date (YYYY-MM-DD).", [$k => 'invalid']);
        return $v;
    }

    private static function flag(array $in, string $k, mixed $old): int
    {
        return array_key_exists($k, $in) ? ($in[$k] ? 1 : 0) : (int)$old;
    }

    private static function pick(array $in, string $k, array $allowed, mixed $old, bool $nullable = false): ?string
    {
        if (!array_key_exists($k, $in)) return $old === null ? null : (string)$old;
        $v = $in[$k];
        if (($v === null || $v === '') && $nullable) return null;
        if (!is_string($v) || !in_array($v, $allowed, true)) throw new ApiException(422, 'validation_failed', "Invalid $k.", [$k => 'invalid']);
        return $v;
    }

    // ---- company details (DPO, NPC registration) ----
    public static function company(int $t, bool $withContact): array
    {
        $s = [];
        foreach (Db::all("SELECT setting_key, setting_value FROM settings WHERE tenant_id = ? AND setting_key LIKE 'privacy\\_%'", [$t]) as $r) $s[$r['setting_key']] = $r['setting_value'];
        $out = ['dpo_designated' => ($s['privacy_dpo_name'] ?? '') !== '', 'npc_registration_no' => $s['privacy_npc_reg_no'] ?? null, 'npc_registration_renewal' => $s['privacy_npc_reg_renewal'] ?? null,
            'privacy_role' => (string)Db::val('SELECT privacy_role FROM tenants WHERE id = ?', [$t])];
        $out['dpo_name'] = $withContact ? ($s['privacy_dpo_name'] ?? null) : null;
        $out['dpo_email'] = $withContact ? ($s['privacy_dpo_email'] ?? null) : null;
        return $out;
    }

    public static function saveCompany(int $t, array $in, string $actor): void
    {
        $cur = self::company($t, true);
        $new = ['dpo_name' => self::text($in, 'dpo_name', 150, $cur['dpo_name']), 'dpo_email' => self::text($in, 'dpo_email', 200, $cur['dpo_email']),
            'npc_registration_no' => self::text($in, 'npc_registration_no', 100, $cur['npc_registration_no']), 'npc_registration_renewal' => self::date($in, 'npc_registration_renewal', $cur['npc_registration_renewal'])];
        if ($new['dpo_email'] !== null && !filter_var($new['dpo_email'], FILTER_VALIDATE_EMAIL)) throw new ApiException(422, 'validation_failed', 'The data protection officer email is not valid.', ['dpo_email' => 'invalid']);
        foreach (self::COMPANY as $field => $key) {
            if ($new[$field] === null) Db::run('DELETE FROM settings WHERE tenant_id = ? AND setting_key = ?', [$t, $key]);
            else Db::run('INSERT INTO settings (tenant_id, setting_key, setting_value) VALUES (?,?,?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)', [$t, $key, $new[$field]]);
        }
        // The audit trail records that details changed, not the personal values themselves.
        Audit::log($actor, 'privacy_company_updated', null, null, $t, null, ['dpo_designated' => $new['dpo_name'] !== null, 'npc_registration_no' => $new['npc_registration_no'], 'npc_registration_renewal' => $new['npc_registration_renewal']]);
    }

    // ---- processors ----
    public static function processors(int $t): array
    {
        $rows = Db::all("SELECT p.*, (SELECT COUNT(*) FROM privacy_profiles f WHERE f.processor_id = p.id) services FROM privacy_processors p WHERE p.tenant_id = ? ORDER BY p.name", [$t]);
        foreach ($rows as &$r) $r['dpa_effective'] = self::effective($r['dpa_status'], $r['dpa_expires_on']);
        return $rows;
    }

    /** A signed agreement whose end date has passed counts as expired. */
    private static function effective(?string $status, ?string $ends): string
    {
        $status ??= 'none';
        return $status === 'signed' && $ends !== null && $ends < gmdate('Y-m-d') ? 'expired' : $status;
    }

    public static function saveProcessor(int $t, ?int $id, array $in, string $actor): int
    {
        $old = $id ? Db::one('SELECT * FROM privacy_processors WHERE id = ? AND tenant_id = ?', [$id, $t]) : null;
        if ($id && !$old) throw new ApiException(404, 'not_found', 'Unknown vendor.');
        $old ??= [];
        $name = self::text($in, 'name', 150, $old['name'] ?? null);
        if ($name === null) throw new ApiException(422, 'validation_failed', 'name is required.', ['name' => 'required']);
        $row = ['name' => $name, 'country' => self::text($in, 'country', 80, $old['country'] ?? null), 'dpa_status' => self::pick($in, 'dpa_status', self::DPA, $old['dpa_status'] ?? 'none'),
            'dpa_signed_on' => self::date($in, 'dpa_signed_on', $old['dpa_signed_on'] ?? null), 'dpa_expires_on' => self::date($in, 'dpa_expires_on', $old['dpa_expires_on'] ?? null),
            'reference' => self::text($in, 'reference', 300, $old['reference'] ?? null), 'notes' => self::text($in, 'notes', 500, $old['notes'] ?? null)];
        if ($row['dpa_status'] === 'signed' && $row['dpa_signed_on'] === null) throw new ApiException(422, 'validation_failed', 'Record the date the agreement was signed.', ['dpa_signed_on' => 'required']);
        if ($row['dpa_signed_on'] && $row['dpa_expires_on'] && $row['dpa_expires_on'] < $row['dpa_signed_on']) throw new ApiException(422, 'validation_failed', 'The agreement cannot end before it was signed.', ['dpa_expires_on' => 'invalid']);
        if (Db::val('SELECT 1 FROM privacy_processors WHERE tenant_id = ? AND name = ? AND id <> ?', [$t, $name, (int)$id])) throw new ApiException(409, 'duplicate', 'A vendor with this name exists.');
        if ($id) {
            Db::run('UPDATE privacy_processors SET name=?, country=?, dpa_status=?, dpa_signed_on=?, dpa_expires_on=?, reference=?, notes=?, updated_at=UTC_TIMESTAMP(), updated_by=? WHERE id=? AND tenant_id=?',
                [...array_values($row), $actor, $id, $t]);
            Audit::log($actor, 'privacy_processor_updated', $name, null, $t, array_intersect_key($old, $row), $row);
            return $id;
        }
        Db::run('INSERT INTO privacy_processors (tenant_id, name, country, dpa_status, dpa_signed_on, dpa_expires_on, reference, notes, updated_by) VALUES (?,?,?,?,?,?,?,?,?)', [$t, ...array_values($row), $actor]);
        $new = Db::insertId();
        Audit::log($actor, 'privacy_processor_created', $name, null, $t, null, $row);
        return $new;
    }

    public static function deleteProcessor(int $t, int $id, string $actor): void
    {
        $old = Db::one('SELECT * FROM privacy_processors WHERE id = ? AND tenant_id = ?', [$id, $t]);
        if (!$old) throw new ApiException(404, 'not_found', 'Unknown vendor.');
        Db::run('DELETE FROM privacy_processors WHERE id = ? AND tenant_id = ?', [$id, $t]);   // profiles keep their service; the link is set to none
        Audit::log($actor, 'privacy_processor_deleted', $old['name'], null, $t, ['dpa_status' => $old['dpa_status']], null);
    }

    // ---- per-service profile and PIA ----
    /** Active AI services with their privacy profile (defaults when none saved). */
    public static function services(int $t): array
    {
        $rows = Db::all("SELECT s.id service_id, s.service_name, s.provider, s.data_class, s.sanction_status, s.owner, f.id profile_id, f.handles_personal, f.data_types, f.sensitive_data, f.data_subjects, f.purpose, f.lawful_basis,
                f.retention, f.cross_border, f.transfer_countries, f.processor_id, f.pia_status, f.pia_date, f.pia_reviewer, f.pia_outcome, f.pia_next_review, f.pia_reference, f.updated_at, f.updated_by,
                p.name processor_name, p.dpa_status, p.dpa_expires_on
            FROM ai_services s LEFT JOIN privacy_profiles f ON f.service_id = s.id AND f.tenant_id = s.tenant_id LEFT JOIN privacy_processors p ON p.id = f.processor_id
            WHERE s.tenant_id = ? AND s.archived = 0 AND s.active = 1 ORDER BY s.service_name", [$t]);
        $today = gmdate('Y-m-d');
        foreach ($rows as &$r) {
            $r['dpa_status'] = $r['processor_name'] === null ? null : self::effective($r['dpa_status'], $r['dpa_expires_on']);
            $r['saved'] = $r['profile_id'] !== null;
            $r['in_scope'] = $r['saved'] ? (bool)$r['handles_personal'] : $r['data_class'] === 'Restricted / PII';
            $r['pia_status'] ??= 'not_started';
            $r['handles_personal'] = (int)($r['handles_personal'] ?? ($r['data_class'] === 'Restricted / PII' ? 1 : 0));
            $r['pia_overdue'] = $r['pia_status'] === 'completed' && $r['pia_next_review'] !== null && $r['pia_next_review'] < $today;
            $r['pia_gap'] = $r['in_scope'] && in_array($r['pia_status'], ['not_started', 'in_progress'], true);
            $r['processor_gap'] = $r['in_scope'] && ($r['processor_id'] === null || ($r['dpa_status'] ?? 'none') !== 'signed');
        }
        unset($r);
        return $rows;
    }

    public static function saveProfile(int $t, int $serviceId, array $in, string $actor): array
    {
        if (!Db::val('SELECT 1 FROM ai_services WHERE id = ? AND tenant_id = ?', [$serviceId, $t])) throw new ApiException(404, 'not_found', 'Unknown AI service.');
        $old = Db::one('SELECT * FROM privacy_profiles WHERE tenant_id = ? AND service_id = ?', [$t, $serviceId]) ?: [];
        $row = ['handles_personal' => self::flag($in, 'handles_personal', $old['handles_personal'] ?? 0), 'data_types' => self::text($in, 'data_types', 300, $old['data_types'] ?? null),
            'sensitive_data' => self::flag($in, 'sensitive_data', $old['sensitive_data'] ?? 0), 'data_subjects' => self::text($in, 'data_subjects', 200, $old['data_subjects'] ?? null),
            'purpose' => self::text($in, 'purpose', 300, $old['purpose'] ?? null), 'lawful_basis' => self::pick($in, 'lawful_basis', array_keys(self::BASES), $old['lawful_basis'] ?? null, true),
            'retention' => self::text($in, 'retention', 100, $old['retention'] ?? null), 'cross_border' => self::flag($in, 'cross_border', $old['cross_border'] ?? 0),
            'transfer_countries' => self::text($in, 'transfer_countries', 200, $old['transfer_countries'] ?? null),
            'processor_id' => array_key_exists('processor_id', $in) ? ($in['processor_id'] === null || $in['processor_id'] === '' ? null : (int)$in['processor_id']) : ($old['processor_id'] ?? null),
            'pia_status' => self::pick($in, 'pia_status', self::PIA, $old['pia_status'] ?? 'not_started'), 'pia_date' => self::date($in, 'pia_date', $old['pia_date'] ?? null),
            'pia_reviewer' => self::text($in, 'pia_reviewer', 100, $old['pia_reviewer'] ?? null), 'pia_outcome' => self::pick($in, 'pia_outcome', ['low', 'medium', 'high'], $old['pia_outcome'] ?? null, true),
            'pia_next_review' => self::date($in, 'pia_next_review', $old['pia_next_review'] ?? null), 'pia_reference' => self::text($in, 'pia_reference', 300, $old['pia_reference'] ?? null)];
        if ($row['processor_id'] !== null && !Db::val('SELECT 1 FROM privacy_processors WHERE id = ? AND tenant_id = ?', [$row['processor_id'], $t])) throw new ApiException(422, 'validation_failed', 'Unknown vendor.', ['processor_id' => 'invalid']);
        if ($row['pia_status'] === 'completed' && ($row['pia_date'] === null || $row['pia_reference'] === null)) throw new ApiException(422, 'evidence_required', 'A completed assessment needs its date and a reference to the document.', ['pia_date' => 'required']);
        if ($row['pia_date'] !== null && $row['pia_date'] > gmdate('Y-m-d')) throw new ApiException(422, 'validation_failed', 'The assessment date cannot be in the future.', ['pia_date' => 'invalid']);
        if ($row['handles_personal'] && !$row['purpose'] && $row['pia_status'] === 'completed') throw new ApiException(422, 'validation_failed', 'Record the purpose before completing the assessment.', ['purpose' => 'required']);
        $cols = array_keys($row);
        Db::run('INSERT INTO privacy_profiles (tenant_id, service_id, ' . implode(', ', $cols) . ', updated_by) VALUES (?,?,' . implode(',', array_fill(0, count($cols), '?')) . ',?)
                 ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(static fn ($c) => "$c = VALUES($c)", $cols)) . ', updated_at = UTC_TIMESTAMP(), updated_by = VALUES(updated_by)',
            [$t, $serviceId, ...array_values($row), $actor]);
        Audit::log($actor, 'privacy_profile_updated', (string)Db::val('SELECT service_name FROM ai_services WHERE id = ?', [$serviceId]), null, $t, array_intersect_key($old, $row), $row);
        return $row;
    }

    // ---- summary and facts ----
    public static function kpis(int $t, ?array $services = null, ?array $procs = null): array
    {
        $services ??= self::services($t); $procs ??= self::processors($t);
        $in = array_filter($services, static fn ($s) => $s['in_scope']);
        $c = self::company($t, false); $today = gmdate('Y-m-d'); $soon = gmdate('Y-m-d', strtotime('+90 days'));
        $renew = $c['npc_registration_renewal'];
        return [
            'personal_services' => count($in),
            'pia_missing' => count(array_filter($in, static fn ($s) => $s['pia_gap'])),
            'pia_overdue' => count(array_filter($services, static fn ($s) => $s['pia_overdue'])),
            'pia_done' => count(array_filter($in, static fn ($s) => in_array($s['pia_status'], ['completed', 'not_required'], true))),
            'processor_gaps' => count(array_filter($in, static fn ($s) => $s['processor_gap'])),
            'dpa_expired' => count(array_filter($procs, static fn ($p) => $p['dpa_effective'] === 'expired')),
            'dpa_expiring' => count(array_filter($procs, static fn ($p) => $p['dpa_status'] === 'signed' && $p['dpa_expires_on'] && $p['dpa_expires_on'] >= $today && $p['dpa_expires_on'] <= $soon)),
            'cross_border' => count(array_filter($in, static fn ($s) => (int)$s['cross_border'] === 1)),
            'processors' => count($procs),
            'dpo_designated' => $c['dpo_designated'],
            'registration_recorded' => $c['npc_registration_no'] !== null,
            'registration_due' => $renew !== null && $renew <= $soon,
            'registration_overdue' => $renew !== null && $renew < $today,
        ];
    }

    /** Live facts for the NPC checklist (see Compliance::facts). */
    public static function facts(int $t): array
    {
        $k = self::kpis($t);
        $n = $k['personal_services'];
        return [
            'dpo' => ['ok' => $k['dpo_designated'], 'text' => $k['dpo_designated'] ? 'a data protection officer is recorded' : 'no data protection officer recorded'],
            'registration' => ['ok' => $k['registration_recorded'] && !$k['registration_overdue'], 'text' => $k['registration_recorded'] ? ($k['registration_overdue'] ? 'NPC registration renewal date has passed' : 'NPC registration details recorded') : 'no NPC registration details recorded'],
            'privacy_inventory' => ['ok' => $n > 0, 'text' => "$n AI service" . ($n === 1 ? '' : 's') . ' recorded as handling personal data'],
            'pia' => ['ok' => $n > 0 && $k['pia_missing'] === 0 && $k['pia_overdue'] === 0, 'text' => "{$k['pia_missing']} of $n personal-data services without a completed assessment, {$k['pia_overdue']} review(s) overdue"],
            'processors' => ['ok' => $n > 0 && $k['processor_gaps'] === 0 && $k['dpa_expired'] === 0, 'text' => "{$k['processor_gaps']} of $n personal-data services without a vendor under a signed agreement, {$k['dpa_expired']} agreement(s) expired"],
            'transfers' => ['ok' => $n > 0, 'text' => "{$k['cross_border']} personal-data service" . ($k['cross_border'] === 1 ? '' : 's') . ' marked as transferring data abroad'],
        ];
    }
}
