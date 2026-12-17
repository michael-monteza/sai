<?php
declare(strict_types=1);

namespace Saip;

/**
 * Risk register (Phase 4) and the company's scoring method for AI service risk.
 * A register risk is scored likelihood x impact (1 to 5 each, 1 to 25), before and after treatment. The AI service score (0 to 100) is a separate
 * measure that feeds suggestions here; its weights and level bands are the company's own settings, reviewed and recorded on the same page.
 */
final class RiskRegister
{
    public const CATEGORIES = ['AI', 'Privacy', 'Security', 'Vendor', 'Compliance', 'Operational'];
    public const TREATMENTS = ['undecided', 'mitigate', 'accept', 'transfer', 'avoid'];
    public const STATUSES = ['open', 'treating', 'accepted', 'closed'];
    /** Lowest score of each level on the 5 x 5 scale: 1-4 low, 5-9 medium, 10-16 high, 17-25 critical. */
    public const BANDS = ['medium' => 5, 'high' => 10, 'critical' => 17];

    public static function level(?int $score): ?string
    {
        if ($score === null) return null;
        return $score >= self::BANDS['critical'] ? 'critical' : ($score >= self::BANDS['high'] ? 'high' : ($score >= self::BANDS['medium'] ? 'medium' : 'low'));
    }

    private static function text(array $in, string $k, int $max, mixed $old): ?string
    {
        if (!array_key_exists($k, $in)) return $old === null ? null : (string)$old;
        $v = $in[$k];
        if ($v === null || $v === '') return null;
        if (!is_string($v) || mb_strlen(trim($v)) > $max) throw new ApiException(422, 'validation_failed', "$k is invalid or too long.", [$k => 'invalid']);
        return trim($v);
    }

    private static function date(array $in, string $k, mixed $old): ?string
    {
        if (!array_key_exists($k, $in)) return $old === null ? null : (string)$old;
        $v = $in[$k];
        if ($v === null || $v === '') return null;
        if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4))) throw new ApiException(422, 'validation_failed', "$k must be a date (YYYY-MM-DD).", [$k => 'invalid']);
        return $v;
    }

    private static function scale(array $in, string $k, mixed $old, bool $required): ?int
    {
        $v = array_key_exists($k, $in) ? $in[$k] : $old;
        if ($v === null || $v === '') { if ($required) throw new ApiException(422, 'validation_failed', "$k is required (1 to 5).", [$k => 'required']); return null; }
        if (!is_numeric($v) || (int)$v != $v || $v < 1 || $v > 5) throw new ApiException(422, 'validation_failed', "$k must be a whole number from 1 to 5.", [$k => 'invalid']);
        return (int)$v;
    }

    public static function decorate(array $r): array
    {
        $today = gmdate('Y-m-d');
        $r['inherent'] = (int)$r['likelihood'] * (int)$r['impact'];
        $r['residual'] = $r['residual_likelihood'] !== null && $r['residual_impact'] !== null ? (int)$r['residual_likelihood'] * (int)$r['residual_impact'] : null;
        $r['current'] = $r['residual'] ?? $r['inherent'];
        $r['inherent_level'] = self::level($r['inherent']); $r['residual_level'] = self::level($r['residual']); $r['current_level'] = self::level($r['current']);
        $r['treatment_overdue'] = in_array($r['status'], ['open', 'treating'], true) && $r['due_date'] !== null && $r['due_date'] < $today;
        $r['review_overdue'] = $r['status'] === 'accepted' && $r['review_date'] !== null && $r['review_date'] < $today;
        $r['accepted_high'] = $r['status'] === 'accepted' && in_array($r['current_level'], ['high', 'critical'], true);
        return $r;
    }

    public static function list(int $t): array
    {
        return array_map([self::class, 'decorate'], Db::all('SELECT r.*, s.service_name FROM risks r LEFT JOIN ai_services s ON s.id = r.ai_service_id WHERE r.tenant_id = ? ORDER BY r.id DESC', [$t]));
    }

    public static function save(int $t, ?int $id, array $in, string $actor): int
    {
        $old = $id ? Db::one('SELECT * FROM risks WHERE id = ? AND tenant_id = ?', [$id, $t]) : null;
        if ($id && !$old) throw new ApiException(404, 'not_found', 'Unknown risk.');
        $o = $old ?? [];
        $title = self::text($in, 'title', 150, $o['title'] ?? null);
        if ($title === null) throw new ApiException(422, 'validation_failed', 'title is required.', ['title' => 'required']);
        $pick = static function (string $k, array $allowed, string $def) use ($in, $o): string {
            $v = array_key_exists($k, $in) ? $in[$k] : ($o[$k] ?? $def);
            if (!is_string($v) || !in_array($v, $allowed, true)) throw new ApiException(422, 'validation_failed', "Invalid $k.", [$k => 'invalid']);
            return $v;
        };
        $row = ['title' => $title, 'description' => self::text($in, 'description', 1000, $o['description'] ?? null), 'category' => $pick('category', self::CATEGORIES, 'AI'),
            'likelihood' => self::scale($in, 'likelihood', $o['likelihood'] ?? null, true), 'impact' => self::scale($in, 'impact', $o['impact'] ?? null, true),
            'treatment' => $pick('treatment', self::TREATMENTS, 'undecided'), 'treatment_plan' => self::text($in, 'treatment_plan', 500, $o['treatment_plan'] ?? null),
            'residual_likelihood' => self::scale($in, 'residual_likelihood', $o['residual_likelihood'] ?? null, false), 'residual_impact' => self::scale($in, 'residual_impact', $o['residual_impact'] ?? null, false),
            'status' => $pick('status', self::STATUSES, 'open'), 'owner' => self::text($in, 'owner', 100, $o['owner'] ?? null), 'due_date' => self::date($in, 'due_date', $o['due_date'] ?? null),
            'review_date' => self::date($in, 'review_date', $o['review_date'] ?? null), 'accepted_by' => self::text($in, 'accepted_by', 100, $o['accepted_by'] ?? null), 'accepted_on' => self::date($in, 'accepted_on', $o['accepted_on'] ?? null)];
        $sid = array_key_exists('ai_service_id', $in) ? ($in['ai_service_id'] === null || $in['ai_service_id'] === '' ? null : (int)$in['ai_service_id']) : ($o['ai_service_id'] ?? null);
        if ($sid !== null && !Db::val('SELECT 1 FROM ai_services WHERE id = ? AND tenant_id = ?', [$sid, $t])) throw new ApiException(422, 'validation_failed', 'Unknown AI service.', ['ai_service_id' => 'invalid']);
        $row['ai_service_id'] = $sid;
        if (($row['residual_likelihood'] === null) !== ($row['residual_impact'] === null)) throw new ApiException(422, 'validation_failed', 'Give both residual likelihood and residual impact, or neither.', ['residual_likelihood' => 'invalid']);
        $st = $row['status'];
        if ($st === 'treating' && ($row['treatment'] === 'undecided' || $row['owner'] === null || $row['due_date'] === null)) throw new ApiException(422, 'validation_failed', 'A risk being treated needs a treatment, an owner and a due date.', ['treatment' => 'required']);
        if ($st === 'accepted') {
            if ($row['treatment'] !== 'accept') throw new ApiException(422, 'validation_failed', 'Set the treatment to "accept" to accept a risk.', ['treatment' => 'invalid']);
            if ($row['accepted_by'] === null || $row['accepted_on'] === null || $row['review_date'] === null) throw new ApiException(422, 'evidence_required', 'Accepting a risk needs who accepted it, the date, and a review date.', ['accepted_by' => 'required']);
            if (Licensing::separation($t) && (!$old || $old['status'] !== 'accepted') && (!$old || (string)$old['created_by'] === $actor)) throw new ApiException(409, 'separation_of_duties', 'This company requires a different person from the one who recorded the risk to accept it.');
            if ($row['accepted_on'] > gmdate('Y-m-d')) throw new ApiException(422, 'validation_failed', 'The acceptance date cannot be in the future.', ['accepted_on' => 'invalid']);
        }
        if ($st === 'closed' && $row['residual_likelihood'] === null) throw new ApiException(422, 'validation_failed', 'Record the residual likelihood and impact before closing.', ['residual_likelihood' => 'required']);
        if ($st !== 'accepted') { $row['accepted_by'] = $st === 'closed' ? $row['accepted_by'] : null; if ($st !== 'closed') $row['accepted_on'] = null; }

        if ($old) {
            Db::run('UPDATE risks SET ' . implode(', ', array_map(static fn ($c) => "`$c` = ?", array_keys($row))) . ', updated_at = UTC_TIMESTAMP(), updated_by = ? WHERE id = ? AND tenant_id = ?', [...array_values($row), $actor, $id, $t]);
            Audit::log($actor, 'risk_updated', $old['reference'], null, $t, array_intersect_key($old, $row), array_diff_key($row, ['description' => 1]));
            return $id;
        }
        $n = (int)Db::val('SELECT COUNT(*) FROM risks WHERE tenant_id = ?', [$t]) + 1;
        while (Db::val('SELECT 1 FROM risks WHERE tenant_id = ? AND reference = ?', [$t, sprintf('RISK-%03d', $n)])) $n++;
        $row['reference'] = sprintf('RISK-%03d', $n);
        $cols = array_keys($row);
        Db::run('INSERT INTO risks (tenant_id, ' . implode(', ', array_map(static fn ($c) => "`$c`", $cols)) . ', created_by, updated_by) VALUES (?,' . implode(',', array_fill(0, count($cols), '?')) . ',?,?)', [$t, ...array_values($row), $actor, $actor]);
        $new = Db::insertId();
        Audit::log($actor, 'risk_created', $row['reference'], null, $t, null, array_diff_key($row, ['description' => 1]));
        return $new;
    }

    /** AI services at or above the company's "High" band that no open risk refers to yet. */
    public static function suggestions(int $t): array
    {
        $high = Risk::config($t)['band_high'];
        return Db::all("SELECT s.id, s.service_name, s.provider, s.risk_score, s.data_class, s.sanction_status FROM ai_services s
            WHERE s.tenant_id = ? AND s.archived = 0 AND s.active = 1 AND s.risk_score >= ?
              AND NOT EXISTS (SELECT 1 FROM risks r WHERE r.tenant_id = s.tenant_id AND r.ai_service_id = s.id AND r.status <> 'closed')
            ORDER BY s.risk_score DESC, s.service_name LIMIT 20", [$t, $high]);
    }

    public static function kpis(int $t, ?array $list = null): array
    {
        $list ??= self::list($t);
        $open = array_filter($list, static fn ($r) => $r['status'] !== 'closed');
        return ['total' => count($list), 'open' => count($open), 'high_open' => count(array_filter($open, static fn ($r) => in_array($r['current_level'], ['high', 'critical'], true))),
            'treatments_overdue' => count(array_filter($list, static fn ($r) => $r['treatment_overdue'])), 'reviews_overdue' => count(array_filter($list, static fn ($r) => $r['review_overdue'])),
            'accepted_high' => count(array_filter($list, static fn ($r) => $r['accepted_high'])), 'undecided' => count(array_filter($open, static fn ($r) => $r['treatment'] === 'undecided'))];
    }

    public static function fact(int $t): array
    {
        $k = self::kpis($t); $m = self::method($t);
        $rev = $m['reviewed_on'] ? ", scoring method reviewed {$m['reviewed_on']}" : ', scoring method not yet reviewed';
        return ['ok' => $k['total'] > 0 && $k['treatments_overdue'] === 0 && $k['reviews_overdue'] === 0, 'text' => "{$k['total']} risk" . ($k['total'] === 1 ? '' : 's') . " in the register, {$k['open']} open, {$k['treatments_overdue']} treatment(s) overdue$rev"];
    }

    // ---- scoring method ----
    public static function method(int $t): array
    {
        $c = Risk::config($t);
        $s = [];
        foreach (Db::all("SELECT setting_key, setting_value FROM settings WHERE tenant_id = ? AND setting_key IN ('risk_reviewed_on','risk_method_note')", [$t]) as $r) $s[$r['setting_key']] = $r['setting_value'];
        return ['config' => $c, 'defaults' => Risk::DEFAULTS, 'custom' => $c !== Risk::DEFAULTS, 'reviewed_on' => $s['risk_reviewed_on'] ?? null, 'note' => $s['risk_method_note'] ?? null,
            'sensitivity' => Risk::SENSITIVITY, 'review_overdue' => isset($s['risk_reviewed_on']) && $s['risk_reviewed_on'] < gmdate('Y-m-d', strtotime('-365 days'))];
    }

    /** Saves weights and bands, records the review, and rescores every AI service. @return int services rescored */
    public static function saveMethod(int $t, array $in, string $actor): int
    {
        $old = Risk::config($t); $new = $old;
        foreach (array_keys(Risk::DEFAULTS) as $k) {
            if (!array_key_exists($k, $in)) continue;
            if (!is_numeric($in[$k]) || (int)$in[$k] != $in[$k] || $in[$k] < 0 || $in[$k] > 100) throw new ApiException(422, 'validation_failed', "$k must be a whole number from 0 to 100.", [$k => 'invalid']);
            $new[$k] = (int)$in[$k];
        }
        if ($new['w_data'] + $new['w_training'] + $new['w_vendor'] + $new['w_identity'] + $new['w_usage'] !== 100) throw new ApiException(422, 'validation_failed', 'The five weights must add up to 100.', ['w_data' => 'invalid']);
        if (!($new['band_medium'] > 0 && $new['band_medium'] < $new['band_high'] && $new['band_high'] < $new['band_critical'] && $new['band_critical'] <= 100)) throw new ApiException(422, 'validation_failed', 'The level bands must rise: Medium, then High, then Critical (each higher than the last, up to 100).', ['band_medium' => 'invalid']);
        $note = array_key_exists('note', $in) ? ($in['note'] === null || $in['note'] === '' ? null : (is_string($in['note']) && mb_strlen(trim($in['note'])) <= 500 ? trim($in['note']) : throw new ApiException(422, 'validation_failed', 'note is too long.', ['note' => 'invalid'])))
            : self::method($t)['note'];
        $set = static function (string $k, ?string $v) use ($t): void {
            if ($v === null) Db::run('DELETE FROM settings WHERE tenant_id = ? AND setting_key = ?', [$t, $k]);
            else Db::run('INSERT INTO settings (tenant_id, setting_key, setting_value) VALUES (?,?,?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)', [$t, $k, $v]);
        };
        foreach ($new as $k => $v) $set("risk_$k", $v === Risk::DEFAULTS[$k] ? null : (string)$v);   // defaults are not stored
        $set('risk_reviewed_on', gmdate('Y-m-d'));
        $set('risk_method_note', $note);
        Risk::forget();
        $n = Risk::recalculate($t);
        Audit::log($actor, 'risk_method_updated', null, ['services_rescored' => $n], $t, $old, $new);
        return $n;
    }
}
