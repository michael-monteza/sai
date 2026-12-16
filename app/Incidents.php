<?php
declare(strict_types=1);

namespace Saip;

/**
 * Breach and incident register (Phase 3). Records security incidents and personal data breaches, the clock for notifying the NPC, and a timeline.
 * Nothing is sent to the NPC from here: this is the record and the reminders. Counts only, no details of the people affected.
 *
 * NOTIFY_HOURS is the working period for notifying the National Privacy Commission from the time the company became aware of a breach that
 * needs notice (72 hours under NPC rules as generally understood). It is a setting of the register, not legal advice: the company's data
 * protection officer or counsel decides whether a given breach needs notice and confirms the period against the current NPC circulars.
 */
final class Incidents
{
    public const NOTIFY_HOURS = 72;
    public const KINDS = ['personal_data_breach' => 'Personal data breach', 'security_incident' => 'Security incident'];
    public const SEVERITIES = ['low', 'medium', 'high', 'critical'];
    public const STATUSES = ['open', 'contained', 'closed'];
    public const DECISIONS = ['unknown', 'yes', 'no'];

    private static function dt(array $in, string $k, mixed $old, bool $required = false): ?string
    {
        if (!array_key_exists($k, $in)) { if ($required && $old === null) throw new ApiException(422, 'validation_failed', "$k is required.", [$k => 'required']); return $old === null ? null : (string)$old; }
        $v = $in[$k];
        if ($v === null || $v === '') { if ($required) throw new ApiException(422, 'validation_failed', "$k is required.", [$k => 'required']); return null; }
        if (!is_string($v) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/', $v, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[4] > 23 || (int)$m[5] > 59) {
            throw new ApiException(422, 'validation_failed', "$k must be a date and time in UTC (YYYY-MM-DD HH:MM).", [$k => 'invalid']);
        }
        $out = sprintf('%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6] ?? '00');
        if (strtotime($out . ' UTC') > time() + 300) throw new ApiException(422, 'validation_failed', "$k cannot be in the future.", [$k => 'invalid']);
        return $out;
    }

    private static function text(array $in, string $k, int $max, mixed $old): ?string
    {
        if (!array_key_exists($k, $in)) return $old === null ? null : (string)$old;
        $v = $in[$k];
        if ($v === null || $v === '') return null;
        if (!is_string($v) || mb_strlen(trim($v)) > $max) throw new ApiException(422, 'validation_failed', "$k is invalid or too long.", [$k => 'invalid']);
        return trim($v);
    }

    private static function pick(array $in, string $k, array $allowed, mixed $old): string
    {
        $v = array_key_exists($k, $in) ? $in[$k] : $old;
        if (!is_string($v) || !in_array($v, $allowed, true)) throw new ApiException(422, 'validation_failed', "Invalid $k.", [$k => 'invalid']);
        return $v;
    }

    /** Adds the notification clock and flags to a row. */
    public static function decorate(array $r, ?int $now = null): array
    {
        $now ??= time();
        $applies = $r['npc_required'] === 'yes' || ($r['kind'] === 'personal_data_breach' && $r['npc_required'] === 'unknown');
        $deadline = strtotime($r['aware_at'] . ' UTC') + self::NOTIFY_HOURS * 3600;
        $r['clock_applies'] = $applies;
        $r['npc_deadline'] = $applies ? gmdate('Y-m-d H:i:s', $deadline) : null;
        $r['hours_left'] = null;
        if (!$applies) $r['clock'] = 'not_applicable';
        elseif ($r['npc_notified_at']) $r['clock'] = strtotime($r['npc_notified_at'] . ' UTC') <= $deadline ? 'notified_on_time' : 'notified_late';
        else {
            $r['hours_left'] = (int)floor(($deadline - $now) / 3600);
            $r['clock'] = $deadline < $now ? 'overdue' : ($deadline - $now <= 86400 ? 'due_soon' : 'running');
        }
        $r['awaiting_decision'] = $r['kind'] === 'personal_data_breach' && $r['npc_required'] === 'unknown';
        return $r;
    }

    public static function list(int $t): array
    {
        $rows = Db::all('SELECT i.*, s.service_name FROM privacy_incidents i LEFT JOIN ai_services s ON s.id = i.ai_service_id WHERE i.tenant_id = ? ORDER BY i.aware_at DESC, i.id DESC', [$t]);
        return array_map([self::class, 'decorate'], $rows);
    }

    public static function get(int $t, int $id): array
    {
        $r = Db::one('SELECT i.*, s.service_name FROM privacy_incidents i LEFT JOIN ai_services s ON s.id = i.ai_service_id WHERE i.id = ? AND i.tenant_id = ?', [$id, $t]);
        if (!$r) throw new ApiException(404, 'not_found', 'Unknown incident.');
        return self::decorate($r) + ['timeline' => Db::all('SELECT at, actor, note FROM privacy_incident_events WHERE incident_id = ? ORDER BY at, id', [$id])];
    }

    private static function note(int $t, int $id, string $actor, string $note): void
    {
        Db::run('INSERT INTO privacy_incident_events (tenant_id, incident_id, actor, note) VALUES (?,?,?,?)', [$t, $id, $actor, mb_substr($note, 0, 500)]);
    }

    private static function nextReference(int $t, string $awareAt): string
    {
        $y = substr($awareAt, 0, 4);
        $n = (int)Db::val('SELECT COUNT(*) FROM privacy_incidents WHERE tenant_id = ? AND reference LIKE ?', [$t, "INC-$y-%"]) + 1;
        while (Db::val('SELECT 1 FROM privacy_incidents WHERE tenant_id = ? AND reference = ?', [$t, sprintf('INC-%s-%03d', $y, $n)])) $n++;
        return sprintf('INC-%s-%03d', $y, $n);
    }

    /** Creates (id null) or updates an incident. @return int the incident id */
    public static function save(int $t, ?int $id, array $in, string $actor): int
    {
        $old = $id ? Db::one('SELECT * FROM privacy_incidents WHERE id = ? AND tenant_id = ?', [$id, $t]) : null;
        if ($id && !$old) throw new ApiException(404, 'not_found', 'Unknown incident.');
        $o = $old ?? [];
        $title = self::text($in, 'title', 150, $o['title'] ?? null);
        if ($title === null) throw new ApiException(422, 'validation_failed', 'title is required.', ['title' => 'required']);
        $detected = self::dt($in, 'detected_at', $o['detected_at'] ?? null, true);
        $aware = array_key_exists('aware_at', $in) ? self::dt($in, 'aware_at', null, true) : ($o['aware_at'] ?? $detected);
        $row = [
            'title' => $title, 'kind' => self::pick($in, 'kind', array_keys(self::KINDS), $o['kind'] ?? 'security_incident'), 'severity' => self::pick($in, 'severity', self::SEVERITIES, $o['severity'] ?? 'medium'),
            'status' => self::pick($in, 'status', self::STATUSES, $o['status'] ?? 'open'), 'description' => self::text($in, 'description', 1000, $o['description'] ?? null),
            'occurred_at' => self::dt($in, 'occurred_at', $o['occurred_at'] ?? null), 'detected_at' => $detected, 'aware_at' => $aware,
            'data_categories' => self::text($in, 'data_categories', 300, $o['data_categories'] ?? null), 'sensitive_data' => array_key_exists('sensitive_data', $in) ? ($in['sensitive_data'] ? 1 : 0) : (int)($o['sensitive_data'] ?? 0),
            'npc_required' => self::pick($in, 'npc_required', self::DECISIONS, $o['npc_required'] ?? 'unknown'), 'npc_decision_note' => self::text($in, 'npc_decision_note', 300, $o['npc_decision_note'] ?? null),
            'npc_notified_at' => self::dt($in, 'npc_notified_at', $o['npc_notified_at'] ?? null), 'npc_reference' => self::text($in, 'npc_reference', 100, $o['npc_reference'] ?? null),
            'subjects_notified_at' => self::dt($in, 'subjects_notified_at', $o['subjects_notified_at'] ?? null), 'root_cause' => self::text($in, 'root_cause', 500, $o['root_cause'] ?? null),
            'actions' => self::text($in, 'actions', 500, $o['actions'] ?? null), 'owner' => self::text($in, 'owner', 100, $o['owner'] ?? null),
        ];
        $count = $in['affected_count'] ?? ($o['affected_count'] ?? null);
        if ($count === '' ) $count = null;
        if ($count !== null && (!is_numeric($count) || (int)$count != $count || $count < 0 || $count > 2000000000)) throw new ApiException(422, 'validation_failed', 'affected_count must be a whole number.', ['affected_count' => 'invalid']);
        $row['affected_count'] = $count === null ? null : (int)$count;
        $sid = array_key_exists('ai_service_id', $in) ? ($in['ai_service_id'] === null || $in['ai_service_id'] === '' ? null : (int)$in['ai_service_id']) : ($o['ai_service_id'] ?? null);
        if ($sid !== null && !Db::val('SELECT 1 FROM ai_services WHERE id = ? AND tenant_id = ?', [$sid, $t])) throw new ApiException(422, 'validation_failed', 'Unknown AI service.', ['ai_service_id' => 'invalid']);
        $row['ai_service_id'] = $sid;

        if ($row['occurred_at'] && $row['occurred_at'] > $row['detected_at']) throw new ApiException(422, 'validation_failed', 'The incident cannot be detected before it happened.', ['detected_at' => 'invalid']);
        if ($row['aware_at'] < $row['detected_at']) throw new ApiException(422, 'validation_failed', 'The company cannot become aware before the incident was detected.', ['aware_at' => 'invalid']);
        if ($row['npc_notified_at'] && $row['npc_notified_at'] < $row['aware_at']) throw new ApiException(422, 'validation_failed', 'The NPC notification cannot be before the company became aware.', ['npc_notified_at' => 'invalid']);
        if ($row['npc_notified_at']) {
            if ($row['npc_required'] === 'no') throw new ApiException(422, 'validation_failed', 'A notification was recorded, so the decision cannot be "no notice needed".', ['npc_required' => 'invalid']);
            $row['npc_required'] = 'yes';
        }
        if ($row['npc_required'] === 'no' && $row['npc_decision_note'] === null) throw new ApiException(422, 'evidence_required', 'Record why notice to the NPC is not needed.', ['npc_decision_note' => 'required']);
        if ($row['status'] === 'closed') {
            if ($row['kind'] === 'personal_data_breach' && $row['npc_required'] === 'unknown') throw new ApiException(422, 'validation_failed', 'Decide whether the NPC must be notified before closing a breach.', ['npc_required' => 'required']);
            if ($row['npc_required'] === 'yes' && $row['npc_notified_at'] === null) throw new ApiException(422, 'validation_failed', 'Record the NPC notification before closing, or change the decision.', ['npc_notified_at' => 'required']);
            if ($row['root_cause'] === null) throw new ApiException(422, 'validation_failed', 'Record the root cause before closing.', ['root_cause' => 'required']);
        }
        $now = gmdate('Y-m-d H:i:s');
        $row['contained_at'] = in_array($row['status'], ['contained', 'closed'], true) ? ($o['contained_at'] ?? $now) : null;
        $row['closed_at'] = $row['status'] === 'closed' ? ($o['closed_at'] ?? $now) : null;

        if ($old) {
            $sets = array_map(static fn ($c) => "`$c` = ?", array_keys($row));
            Db::run('UPDATE privacy_incidents SET ' . implode(', ', $sets) . ', updated_at = UTC_TIMESTAMP(), updated_by = ? WHERE id = ? AND tenant_id = ?', [...array_values($row), $actor, $id, $t]);
            if ($row['status'] !== $old['status']) self::note($t, $id, $actor, 'Status changed from ' . $old['status'] . ' to ' . $row['status']);
            if ($row['npc_notified_at'] && !$old['npc_notified_at']) self::note($t, $id, $actor, 'NPC notified at ' . $row['npc_notified_at'] . ' UTC' . ($row['npc_reference'] ? ' (ref ' . $row['npc_reference'] . ')' : ''));
            if ($row['subjects_notified_at'] && !$old['subjects_notified_at']) self::note($t, $id, $actor, 'Affected individuals notified at ' . $row['subjects_notified_at'] . ' UTC');
            if ($row['npc_required'] !== $old['npc_required'] && !$row['npc_notified_at']) self::note($t, $id, $actor, 'Decision on notifying the NPC: ' . $row['npc_required']);
            Audit::log($actor, 'privacy_incident_updated', $old['reference'], null, $t, array_intersect_key($old, $row), array_diff_key($row, ['description' => 1]));
            return $id;
        }
        $row['reference'] = self::nextReference($t, $aware);
        $cols = array_keys($row);
        Db::run('INSERT INTO privacy_incidents (tenant_id, ' . implode(', ', array_map(static fn ($c) => "`$c`", $cols)) . ', created_by, updated_by) VALUES (?,' . implode(',', array_fill(0, count($cols), '?')) . ',?,?)', [$t, ...array_values($row), $actor, $actor]);
        $new = Db::insertId();
        self::note($t, $new, $actor, 'Incident recorded');
        Audit::log($actor, 'privacy_incident_created', $row['reference'], null, $t, null, array_diff_key($row, ['description' => 1]));
        EventBus::emit($t, 'privacy.incident', ['stage' => 'opened', 'reference' => $row['reference'], 'title' => $title, 'kind' => $row['kind'], 'severity' => $row['severity'], 'aware_at' => $aware]);
        return $new;
    }

    public static function addNote(int $t, int $id, string $text, string $actor): void
    {
        if (!Db::val('SELECT 1 FROM privacy_incidents WHERE id = ? AND tenant_id = ?', [$id, $t])) throw new ApiException(404, 'not_found', 'Unknown incident.');
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > 500) throw new ApiException(422, 'validation_failed', 'A note must be 1 to 500 characters.', ['note' => 'invalid']);
        self::note($t, $id, $actor, $text);
    }

    public static function kpis(int $t, ?array $list = null): array
    {
        $list ??= self::list($t);
        $year = gmdate('Y');
        $k = ['open' => 0, 'overdue' => 0, 'due_soon' => 0, 'awaiting_decision' => 0, 'late' => 0, 'this_year' => 0, 'total' => count($list)];
        foreach ($list as $r) {
            if ($r['status'] !== 'closed') $k['open']++;
            if ($r['clock'] === 'overdue') $k['overdue']++;
            if ($r['clock'] === 'due_soon') $k['due_soon']++;
            if ($r['awaiting_decision'] && $r['status'] !== 'closed') $k['awaiting_decision']++;
            if ($r['clock'] === 'notified_late') $k['late']++;
            if (substr($r['aware_at'], 0, 4) === $year) $k['this_year']++;
        }
        return $k;
    }

    /** Fact for the NPC checklist. */
    public static function fact(int $t): array
    {
        $k = self::kpis($t);
        return ['ok' => $k['overdue'] === 0 && $k['late'] === 0, 'text' => "{$k['total']} incident" . ($k['total'] === 1 ? '' : 's') . " in the register, {$k['open']} open, {$k['overdue']} past the notification deadline"];
    }

    /** Annual report for a calendar year (by the date the company became aware). */
    public static function report(int $t, int $year): array
    {
        $rows = array_values(array_filter(self::list($t), static fn ($r) => (int)substr($r['aware_at'], 0, 4) === $year));
        $by = static function (string $key, array $values) use ($rows): array { $o = array_fill_keys($values, 0); foreach ($rows as $r) $o[$r[$key]]++; return $o; };
        $notified = array_filter($rows, static fn ($r) => $r['npc_notified_at'] !== null);
        return ['year' => $year, 'total' => count($rows), 'by_kind' => $by('kind', array_keys(self::KINDS)), 'by_severity' => $by('severity', self::SEVERITIES), 'by_status' => $by('status', self::STATUSES),
            'affected_total' => array_sum(array_map(static fn ($r) => (int)$r['affected_count'], $rows)), 'sensitive' => count(array_filter($rows, static fn ($r) => (int)$r['sensitive_data'] === 1)),
            'npc_notified' => count($notified), 'notified_on_time' => count(array_filter($rows, static fn ($r) => $r['clock'] === 'notified_on_time')), 'notified_late' => count(array_filter($rows, static fn ($r) => $r['clock'] === 'notified_late')),
            'not_required' => count(array_filter($rows, static fn ($r) => $r['npc_required'] === 'no')), 'overdue' => count(array_filter($rows, static fn ($r) => $r['clock'] === 'overdue')),
            'subjects_notified' => count(array_filter($rows, static fn ($r) => $r['subjects_notified_at'] !== null)),
            'incidents' => array_map(static fn ($r) => array_intersect_key($r, array_flip(['reference', 'title', 'kind', 'severity', 'status', 'occurred_at', 'detected_at', 'aware_at', 'affected_count', 'sensitive_data', 'npc_required', 'npc_notified_at', 'npc_reference', 'subjects_notified_at', 'root_cause', 'actions', 'clock'])), $rows)];
    }

    /** Reminder events for the daily job: one when a notice deadline is within 24 hours, one when it has passed. Returns what was (or would be) sent. */
    public static function alerts(int $t, bool $dry = false): array
    {
        $out = [];
        foreach (Db::all("SELECT id FROM privacy_incidents WHERE tenant_id = ? AND status <> 'closed' AND npc_notified_at IS NULL", [$t]) as $x) {
            $r = self::decorate(Db::one('SELECT * FROM privacy_incidents WHERE id = ?', [(int)$x['id']]));
            $stage = $r['clock'] === 'overdue' ? 2 : ($r['clock'] === 'due_soon' ? 1 : 0);
            if ($stage === 0 || $stage <= (int)$r['alert_stage']) continue;
            $out[] = ['reference' => $r['reference'], 'stage' => $stage === 2 ? 'overdue' : 'due_soon'];
            if ($dry) continue;
            EventBus::emit($t, 'privacy.incident', ['stage' => $stage === 2 ? 'deadline_passed' : 'deadline_within_24h', 'reference' => $r['reference'], 'title' => $r['title'], 'severity' => $r['severity'], 'npc_deadline' => $r['npc_deadline']]);
            Db::run('UPDATE privacy_incidents SET alert_stage = ? WHERE id = ?', [$stage, $r['id']]);
        }
        return $out;
    }
}
