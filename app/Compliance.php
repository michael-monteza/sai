<?php
declare(strict_types=1);

namespace Saip;

/**
 * Compliance frameworks (Phase 1): NIST AI RMF, NIST CSF 2.0 and an NPC / Data Privacy Act checklist, beside the ISO/IEC 42001 register.
 * Catalogues come from config/frameworks.php; each company's answers live in tenant_control_status. Everything here is a readiness aid:
 * a status is what the company records, and the live facts are supporting evidence only, never proof of compliance.
 */
final class Compliance
{
    public const STATUSES = ['not_started', 'partial', 'implemented', 'evidenced'];
    /** Weight of each status in the score: only recorded evidence counts in full. */
    private const WEIGHT = ['not_started' => 0, 'partial' => 0.4, 'implemented' => 0.7, 'evidenced' => 1.0];

    public static function catalog(): array
    {
        static $c = null;
        return $c ??= (require __DIR__ . '/../config/frameworks.php');
    }

    public static function frameworks(): array { return self::catalog()['frameworks']; }

    public static function has(string $fw): bool { return isset(self::catalog()['frameworks'][$fw]); }

    /** @return list<array{ref:string,group:string,title:string,description:string,auto:?string,iso:list<string>}> */
    public static function controls(string $fw): array
    {
        $out = [];
        foreach (self::catalog()['controls'][$fw] ?? [] as [$ref, $group, $title, $desc, $auto, $iso]) {
            $out[] = ['ref' => $ref, 'group' => $group, 'title' => $title, 'description' => $desc, 'auto' => $auto, 'iso' => $iso];
        }
        return $out;
    }

    public static function controlExists(string $fw, string $ref): bool
    {
        foreach (self::controls($fw) as $c) if ($c['ref'] === $ref) return true;
        return false;
    }

    /** Live facts from the platform that can support a control. Counts only; no personal data. */
    public static function facts(int $t): array
    {
        $svc = Db::one('SELECT COUNT(*) n, SUM(data_class <> \'Internal\') classified, SUM(risk_score > 0) scored, SUM(owner IS NOT NULL AND owner <> \'\') owned
                        FROM ai_services WHERE tenant_id = ? AND active = 1', [$t]) ?: [];
        $n = (int)($svc['n'] ?? 0);
        $pol = (int)Db::val("SELECT COUNT(*) FROM policies WHERE tenant_id = ? AND status = 'Enforced'", [$t]);
        $req = (int)Db::val('SELECT COUNT(*) FROM access_requests WHERE tenant_id = ?', [$t]);
        $dec = (int)Db::val("SELECT COUNT(*) FROM access_requests WHERE tenant_id = ? AND status <> 'pending'", [$t]);
        $col = (int)Db::val("SELECT COUNT(*) FROM collectors WHERE tenant_id = ? AND status = 'authorized'", [$t]);
        $evt = Db::val('SELECT MAX(event_timestamp) FROM ai_usage_events WHERE tenant_id = ?', [$t]);
        $aud = (int)Db::val('SELECT COUNT(*) FROM audit_logs WHERE tenant_id = ? AND timestamp > UTC_TIMESTAMP() - INTERVAL 90 DAY', [$t]);
        $users = (int)Db::val('SELECT COUNT(*) FROM admin_users WHERE tenant_id = ?', [$t]);
        $cov = Assets::coverage($t);
        $ret = Reports::retention($t);
        $f = [
            'policies'       => ['ok' => $pol > 0, 'text' => "$pol enforced AI usage polic" . ($pol === 1 ? 'y' : 'ies')],
            'access'         => ['ok' => $users > 0, 'text' => "$users console account" . ($users === 1 ? '' : 's') . ' with role-based access'],
            'requests'       => ['ok' => $req > 0, 'text' => "$req AI access request" . ($req === 1 ? '' : 's') . ' recorded'],
            'decisions'      => ['ok' => $dec > 0, 'text' => "$dec access request" . ($dec === 1 ? '' : 's') . ' decided and logged'],
            'inventory'      => ['ok' => $n > 0, 'text' => "$n AI service" . ($n === 1 ? '' : 's') . ' in the register'],
            'classification' => ['ok' => $n > 0 && (int)($svc['classified'] ?? 0) > 0, 'text' => (int)($svc['classified'] ?? 0) . " of $n services classified above Internal"],
            'risk'           => ['ok' => $n > 0 && (int)($svc['scored'] ?? 0) > 0, 'text' => (int)($svc['scored'] ?? 0) . " of $n services risk-scored"],
            'telemetry'      => ['ok' => $col > 0 && $evt !== null, 'text' => "$col authorized collector" . ($col === 1 ? '' : 's') . ($evt ? ', last event ' . $evt . ' UTC' : ', no events yet')],
            'coverage'       => ['ok' => (int)$cov['managed'] > 0 && (int)$cov['scanned'] > 0, 'text' => $cov['managed'] ? "{$cov['scanned']} of {$cov['managed']} managed devices scanned ({$cov['pct']}%)" : 'no managed devices yet'],
            'audit'          => ['ok' => $aud > 0, 'text' => "$aud audit-log entries in the last 90 days"],
            'retention'      => ['ok' => (int)$ret['retention_events_days'] > 0, 'text' => (int)$ret['retention_events_days'] > 0 ? "event retention set to {$ret['retention_events_days']} days" : 'event retention not set (events are kept indefinitely)'],
        ];
        $f += Privacy::facts($t) + ['incidents' => Incidents::fact($t), 'risk_register' => RiskRegister::fact($t)];
        // A fact whose source module is not licensed is shown as not available, never as a pass or a fail.
        $source = ['policies' => 'ai_governance', 'requests' => 'ai_governance', 'decisions' => 'ai_governance', 'inventory' => 'ai_shadow', 'classification' => 'ai_shadow', 'risk' => 'ai_shadow', 'telemetry' => 'ai_shadow', 'coverage' => 'asset_management'];
        foreach ($source as $k => $m) if (isset($f[$k]) && !Licensing::moduleOn($t, $m)) $f[$k] = ['ok' => false, 'na' => true, 'text' => 'Not available: the ' . Licensing::modules()[$m]['label'] . ' module is not licensed for this company'];
        return $f;
    }

    /** Stored answers keyed by control_ref. */
    private static function stored(int $t, string $fw): array
    {
        $out = [];
        foreach (Db::all('SELECT * FROM tenant_control_status WHERE tenant_id = ? AND framework = ?', [$t, $fw]) as $r) $out[$r['control_ref']] = $r;
        return $out;
    }

    /** One framework, with each control merged with the company's answer and live fact. */
    public static function framework(int $t, string $fw, ?array $facts = null): array
    {
        $meta = self::frameworks()[$fw];
        $facts ??= self::facts($t);
        $stored = self::stored($t, $fw);
        $today = gmdate('Y-m-d');
        $rows = []; $by = []; $sum = 0.0; $overdue = 0;
        foreach (self::controls($fw) as $c) {
            $s = $stored[$c['ref']] ?? null;
            $status = $s['status'] ?? 'not_started';
            $fact = $c['auto'] && isset($facts[$c['auto']]) ? $facts[$c['auto']] : null;
            $due = $s && $s['next_review'] && $s['next_review'] < $today;
            $stale = $status === 'evidenced' && $s && $s['last_reviewed'] && $s['last_reviewed'] < gmdate('Y-m-d', strtotime('-365 days'));
            if ($due) $overdue++;
            $sum += self::WEIGHT[$status];
            $by[$c['group']] ??= ['group' => $c['group'], 'label' => $meta['groups'][$c['group']] ?? $c['group'], 'total' => 0, 'sum' => 0.0, 'evidenced' => 0];
            $by[$c['group']]['total']++; $by[$c['group']]['sum'] += self::WEIGHT[$status]; $by[$c['group']]['evidenced'] += $status === 'evidenced' ? 1 : 0;
            $rows[] = $c + ['status' => $status, 'owner' => $s['owner'] ?? null, 'evidence' => $s['evidence'] ?? null, 'notes' => $s['notes'] ?? null,
                'last_reviewed' => $s['last_reviewed'] ?? null, 'next_review' => $s['next_review'] ?? null, 'updated_at' => $s['updated_at'] ?? null, 'updated_by' => $s['updated_by'] ?? null,
                'review_overdue' => (bool)$due, 'evidence_stale' => (bool)$stale, 'fact' => $fact];
        }
        $total = count($rows);
        $count = array_count_values(array_column($rows, 'status'));
        foreach ($by as &$g) { $g['score'] = $g['total'] ? (int)round($g['sum'] / $g['total'] * 100) : 0; unset($g['sum']); }
        unset($g);
        return ['id' => $fw, 'name' => $meta['name'], 'short' => $meta['short'], 'kind' => $meta['kind'], 'about' => $meta['about'],
            'total' => $total, 'score' => $total ? (int)round($sum / $total * 100) : 0, 'overdue' => $overdue,
            'counts' => array_merge(array_fill_keys(self::STATUSES, 0), $count), 'groups' => array_values($by), 'controls' => $rows];
    }

    /** All frameworks, plus ISO/IEC 42001 from its own register. */
    public static function overview(int $t): array
    {
        $facts = self::facts($t);
        $out = [];
        foreach (array_keys(self::frameworks()) as $fw) $out[] = self::framework($t, $fw, $facts);
        $iso = Iso::summary($t);
        return ['frameworks' => $out, 'iso' => ['id' => 'iso-42001', 'name' => 'ISO/IEC 42001:2023', 'short' => 'ISO 42001', 'kind' => 'AI management', 'total' => $iso['total'], 'passed' => $iso['passed'], 'score' => $iso['score'], 'tier' => $iso['tier']],
            'facts' => $facts];
    }

    /** Compact summary for the dashboard tile. */
    public static function summary(int $t): array
    {
        $o = self::overview($t);
        $rows = [['id' => $o['iso']['id'], 'short' => $o['iso']['short'], 'score' => $o['iso']['score']]];
        $overdue = 0;
        foreach ($o['frameworks'] as $f) { $rows[] = ['id' => $f['id'], 'short' => $f['short'], 'score' => $f['score']]; $overdue += $f['overdue']; }
        return ['frameworks' => $rows, 'reviews_overdue' => $overdue, 'privacy' => Privacy::kpis($t), 'incidents' => Incidents::kpis($t), 'risks' => RiskRegister::kpis($t)];
    }

    /** Saves a company's answer for one control. Evidence is required for "evidenced". @throws ApiException */
    public static function save(int $t, string $fw, string $ref, array $in, string $actor): array
    {
        if (!self::has($fw) || !self::controlExists($fw, $ref)) throw new ApiException(404, 'not_found', 'Unknown framework control.');
        $old = Db::one('SELECT * FROM tenant_control_status WHERE tenant_id = ? AND framework = ? AND control_ref = ?', [$t, $fw, $ref]) ?: [];
        $status = $in['status'] ?? ($old['status'] ?? 'not_started');
        if (!is_string($status) || !in_array($status, self::STATUSES, true)) throw new ApiException(422, 'validation_failed', 'Invalid status.', ['status' => 'invalid']);
        $text = static function (string $k, int $max) use ($in, $old): ?string {
            if (!array_key_exists($k, $in)) return $old[$k] ?? null;
            $v = $in[$k];
            if ($v === null || $v === '') return null;
            if (!is_string($v) || mb_strlen(trim($v)) > $max) throw new ApiException(422, 'validation_failed', "$k is invalid or too long.", [$k => 'invalid']);
            return trim($v);
        };
        $date = static function (string $k) use ($in, $old): ?string {
            if (!array_key_exists($k, $in)) return $old[$k] ?? null;
            $v = $in[$k];
            if ($v === null || $v === '') return null;
            if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4))) throw new ApiException(422, 'validation_failed', "$k must be a date (YYYY-MM-DD).", [$k => 'invalid']);
            return $v;
        };
        $owner = $text('owner', 100); $evidence = $text('evidence', 300); $notes = $text('notes', 500);
        $reviewed = $date('last_reviewed'); $next = $date('next_review');
        if ($status === 'evidenced' && ($evidence === null || $evidence === '')) throw new ApiException(422, 'evidence_required', 'Record the evidence before marking a control evidenced.', ['evidence' => 'required']);
        if ($reviewed !== null && $reviewed > gmdate('Y-m-d')) throw new ApiException(422, 'validation_failed', 'The review date cannot be in the future.', ['last_reviewed' => 'invalid']);
        if ($status === 'evidenced' && $reviewed === null) $reviewed = gmdate('Y-m-d');
        Db::run('INSERT INTO tenant_control_status (tenant_id, framework, control_ref, status, owner, evidence, notes, last_reviewed, next_review, updated_at, updated_by)
                 VALUES (?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),?)
                 ON DUPLICATE KEY UPDATE status = VALUES(status), owner = VALUES(owner), evidence = VALUES(evidence), notes = VALUES(notes),
                   last_reviewed = VALUES(last_reviewed), next_review = VALUES(next_review), updated_at = UTC_TIMESTAMP(), updated_by = VALUES(updated_by)',
            [$t, $fw, $ref, $status, $owner, $evidence, $notes, $reviewed, $next, $actor]);
        $new = ['status' => $status, 'owner' => $owner, 'evidence' => $evidence, 'notes' => $notes, 'last_reviewed' => $reviewed, 'next_review' => $next];
        Audit::log($actor, 'compliance_control_updated', "$fw $ref", null, $t, array_intersect_key($old, $new), $new);
        return $new;
    }
}
