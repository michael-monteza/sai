<?php
declare(strict_types=1);

namespace Saip;

/**
 * Compliance evidence snapshots (Phase 5). A snapshot freezes the compliance position (framework scores and control answers, ISO 42001
 * register, privacy, incident and risk summaries, scoring method) at a moment, stores a SHA-256 of it, and can be signed off once by a named
 * reviewer. The snapshot is the evidence an auditor sees "as of" a date; the live pages keep changing. No personal data is stored: the data
 * protection officer's details are left out, and incidents and risks are counted, not listed.
 */
final class Snapshots
{
    private static function version(): string { return Installer::version(); }

    /** The content that is frozen. */
    public static function build(int $t): array
    {
        $o = Compliance::overview($t);
        $fw = [];
        foreach ($o['frameworks'] as $f) {
            $fw[] = ['id' => $f['id'], 'name' => $f['name'], 'short' => $f['short'], 'score' => $f['score'], 'total' => $f['total'], 'counts' => $f['counts'], 'overdue' => $f['overdue'], 'groups' => $f['groups'],
                'controls' => array_map(static fn ($c) => ['ref' => $c['ref'], 'group' => $c['group'], 'title' => $c['title'], 'status' => $c['status'], 'owner' => $c['owner'], 'evidence' => $c['evidence'],
                    'last_reviewed' => $c['last_reviewed'], 'next_review' => $c['next_review'], 'review_overdue' => $c['review_overdue'], 'evidence_stale' => $c['evidence_stale'], 'platform_fact' => $c['fact']['text'] ?? null, 'iso' => $c['iso']], $f['controls'])];
        }
        $iso = Iso::summary($t);
        $risk = RiskRegister::method($t);
        return [
            'as_of_utc' => gmdate('c'), 'app_version' => self::version(), 'company' => (string)Db::val('SELECT name FROM tenants WHERE id = ?', [$t]),
            'privacy_role' => (string)Db::val('SELECT privacy_role FROM tenants WHERE id = ?', [$t]),
            'frameworks' => $fw,
            'iso' => ['score' => $iso['score'], 'tier' => $iso['tier'], 'passed' => $iso['passed'], 'total' => $iso['total'],
                'controls' => array_map(static fn ($c) => ['code' => $c['control_code'], 'domain' => $c['domain'], 'name' => $c['name'], 'compliant' => (int)$c['compliant'] === 1, 'evidence' => $c['evidence'], 'updated_at' => $c['updated_at'] ?? null], $iso['controls'])],
            'privacy' => Privacy::kpis($t), 'incidents' => Incidents::kpis($t), 'risks' => RiskRegister::kpis($t),
            'scoring_method' => ['weights_and_bands' => $risk['config'], 'custom' => $risk['custom'], 'reviewed_on' => $risk['reviewed_on'], 'note' => $risk['note']],
            'limitations' => [
                'A readiness aid, not a certification, an audit opinion or legal advice.',
                'Statuses and evidence are what the company recorded; platform facts support them but do not prove compliance.',
                'The NPC / Data Privacy Act checklist is a working summary; the data protection officer or counsel confirms what applies and the current NPC rules.',
                'The platform cannot see what data is sent to an AI service; statements about personal data come from the company\'s own records.',
            ],
        ];
    }

    public static function take(int $t, string $label, string $kind, string $actor): int
    {
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > 150) throw new ApiException(422, 'validation_failed', 'Give the snapshot a label of 1 to 150 characters.', ['label' => 'invalid']);
        $payload = json_encode(self::build($t), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $p = json_decode($payload, true);
        $summary = json_encode(['scores' => array_merge([['id' => 'iso-42001', 'short' => 'ISO 42001', 'score' => $p['iso']['score']]], array_map(static fn ($f) => ['id' => $f['id'], 'short' => $f['short'], 'score' => $f['score']], $p['frameworks'])),
            'open_incidents' => $p['incidents']['open'], 'open_risks' => $p['risks']['open'], 'personal_services' => $p['privacy']['personal_services']], JSON_UNESCAPED_SLASHES);
        Db::run('INSERT INTO compliance_snapshots (tenant_id, label, kind, taken_by, app_version, summary, payload, payload_hash) VALUES (?,?,?,?,?,?,?,?)',
            [$t, $label, $kind, $actor, self::version(), $summary, $payload, hash('sha256', $payload)]);
        $id = Db::insertId();
        Audit::log($actor, 'compliance_snapshot_taken', $label, ['id' => $id, 'kind' => $kind], $t);
        return $id;
    }

    public static function list(int $t): array
    {
        $rows = Db::all('SELECT id, label, kind, taken_at, taken_by, app_version, summary, signed_by, signed_at FROM compliance_snapshots WHERE tenant_id = ? ORDER BY taken_at DESC, id DESC LIMIT 200', [$t]);
        foreach ($rows as &$r) { $r['summary'] = json_decode((string)$r['summary'], true) ?: []; $r['signed'] = $r['signed_at'] !== null; }
        return $rows;
    }

    public static function get(int $t, int $id): array
    {
        $r = Db::one('SELECT * FROM compliance_snapshots WHERE id = ? AND tenant_id = ?', [$id, $t]);
        if (!$r) throw new ApiException(404, 'not_found', 'Unknown snapshot.');
        $r['intact'] = hash_equals($r['payload_hash'], hash('sha256', (string)$r['payload']));
        $r['payload'] = json_decode((string)$r['payload'], true);
        $r['summary'] = json_decode((string)$r['summary'], true) ?: [];
        $r['signed'] = $r['signed_at'] !== null;
        return $r;
    }

    /** One-time sign-off by a named reviewer. The snapshot must still match its hash. */
    public static function signOff(int $t, int $id, array $in, string $actor): void
    {
        $s = self::get($t, $id);
        if ($s['signed']) throw new ApiException(409, 'already_signed', 'This snapshot has already been signed off.');
        if (Licensing::separation($t) && (string)$s['taken_by'] === $actor) throw new ApiException(409, 'separation_of_duties', 'This company requires a different person from the one who took the snapshot to sign it off.');
        if (!$s['intact']) throw new ApiException(409, 'integrity', 'This snapshot no longer matches its recorded hash, so it cannot be signed off.');
        $name = isset($in['name']) && is_string($in['name']) ? trim($in['name']) : '';
        if ($name === '' || mb_strlen($name) > 100) throw new ApiException(422, 'validation_failed', 'Enter the name of the reviewer (up to 100 characters).', ['name' => 'required']);
        $note = isset($in['note']) && is_string($in['note']) && trim($in['note']) !== '' ? trim($in['note']) : null;
        if ($note !== null && mb_strlen($note) > 300) throw new ApiException(422, 'validation_failed', 'note is too long.', ['note' => 'invalid']);
        $n = Db::run('UPDATE compliance_snapshots SET signed_by = ?, signed_actor = ?, signed_at = UTC_TIMESTAMP(), sign_note = ? WHERE id = ? AND tenant_id = ? AND signed_at IS NULL', [$name, $actor, $note, $id, $t]);
        Audit::log($actor, 'compliance_snapshot_signed', $s['label'], ['id' => $id, 'reviewer' => $name], $t);
    }

    /** What changed between a snapshot and now: score movement and every control whose status differs. */
    public static function compare(int $t, int $id): array
    {
        $s = self::get($t, $id); $now = self::build($t);
        $was = []; foreach ($s['payload']['frameworks'] as $f) foreach ($f['controls'] as $c) $was[$f['id'] . '|' . $c['ref']] = $c['status'];
        $scores = []; $changes = [];
        $old = array_column($s['payload']['frameworks'], null, 'id');
        foreach ($now['frameworks'] as $f) {
            $scores[] = ['id' => $f['id'], 'short' => $f['short'], 'then' => $old[$f['id']]['score'] ?? null, 'now' => $f['score']];
            foreach ($f['controls'] as $c) {
                $b = $was[$f['id'] . '|' . $c['ref']] ?? null;
                if ($b !== null && $b !== $c['status']) $changes[] = ['framework' => $f['short'], 'ref' => $c['ref'], 'title' => $c['title'], 'then' => $b, 'now' => $c['status']];
            }
        }
        array_unshift($scores, ['id' => 'iso-42001', 'short' => 'ISO 42001', 'then' => $s['payload']['iso']['score'], 'now' => $now['iso']['score']]);
        return ['snapshot' => ['id' => $s['id'], 'label' => $s['label'], 'taken_at' => $s['taken_at']], 'scores' => $scores, 'changes' => $changes];
    }

    /** For the scheduled job: a snapshot per company when the last scheduled one is older than $days (or none). @return int|null new id */
    public static function scheduled(int $t, int $days = 28, bool $force = false): ?int
    {
        $last = Db::val("SELECT MAX(taken_at) FROM compliance_snapshots WHERE tenant_id = ? AND kind = 'scheduled'", [$t]);
        if (!$force && $last && strtotime($last . ' UTC') > time() - $days * 86400) return null;
        return self::take($t, 'Scheduled snapshot ' . gmdate('Y-m-d'), 'scheduled', 'scheduled-job');
    }
}
