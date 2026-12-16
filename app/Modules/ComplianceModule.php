<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, Audit, Compliance, Db, Incidents, Privacy, RiskRegister, Snapshots};
use Saip\Security\Rbac;
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Slim\Routing\RouteCollectorProxy as Group;

/** Compliance frameworks: NIST AI RMF, NIST CSF 2.0 and the NPC / Data Privacy Act checklist, beside ISO/IEC 42001. */
final class ComplianceModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->get('/compliance', [self::class, 'overview'])->add(new Need('compliance.read'));
        $g->get('/compliance/summary', [self::class, 'summary'])->add(new Need('compliance.read'));
        $g->get('/compliance/{fw:[a-z0-9-]+}', [self::class, 'framework'])->add(new Need('compliance.read'));
        $g->post('/compliance/{fw:[a-z0-9-]+}/{ref}', [self::class, 'save'])->add(new Need('compliance.write'));
        $g->get('/export/compliance', [self::class, 'export'])->add(new Need('compliance.read'));
        $g->get('/privacy', [self::class, 'privacy'])->add(new Need('compliance.read'));
        $g->post('/privacy/company', [self::class, 'privacyCompany'])->add(new Need('compliance.write'));
        $g->post('/privacy/services/{id:\d+}', [self::class, 'privacyService'])->add(new Need('compliance.write'));
        $g->post('/privacy/processors', [self::class, 'processorSave'])->add(new Need('compliance.write'));
        $g->post('/privacy/processors/{id:\d+}', [self::class, 'processorSave'])->add(new Need('compliance.write'));
        $g->post('/privacy/processors/{id:\d+}/delete', [self::class, 'processorDelete'])->add(new Need('compliance.write'));
        $g->get('/export/privacy', [self::class, 'privacyExport'])->add(new Need('compliance.read'));
        $g->get('/incidents', [self::class, 'incidents'])->add(new Need('compliance.read'));
        $g->get('/incidents/report', [self::class, 'incidentReport'])->add(new Need('compliance.read'));
        $g->get('/incidents/{id:\d+}', [self::class, 'incident'])->add(new Need('compliance.read'));
        $g->post('/incidents', [self::class, 'incidentSave'])->add(new Need('compliance.write'));
        $g->post('/incidents/{id:\d+}', [self::class, 'incidentSave'])->add(new Need('compliance.write'));
        $g->post('/incidents/{id:\d+}/notes', [self::class, 'incidentNote'])->add(new Need('compliance.write'));
        $g->get('/export/incidents', [self::class, 'incidentExport'])->add(new Need('compliance.read'));
        $g->get('/risks', [self::class, 'risks'])->add(new Need('compliance.read'));
        $g->post('/risks', [self::class, 'riskSave'])->add(new Need('compliance.write'));
        $g->post('/risks/method', [self::class, 'riskMethod'])->add(new Need('compliance.write'));
        $g->post('/risks/{id:\d+}', [self::class, 'riskSave'])->add(new Need('compliance.write'));
        $g->get('/export/risks', [self::class, 'riskExport'])->add(new Need('compliance.read'));
        $g->get('/snapshots', [self::class, 'snapshots'])->add(new Need('compliance.read'));
        $g->post('/snapshots', [self::class, 'snapshotTake'])->add(new Need('compliance.write'));
        $g->get('/snapshots/{id:\d+}', [self::class, 'snapshot'])->add(new Need('compliance.read'));
        $g->get('/snapshots/{id:\d+}/compare', [self::class, 'snapshotCompare'])->add(new Need('compliance.read'));
        $g->post('/snapshots/{id:\d+}/signoff', [self::class, 'snapshotSign'])->add(new Need('compliance.write'));
        $g->get('/export/snapshot/{id:\d+}', [self::class, 'snapshotExport'])->add(new Need('compliance.read'));
    }

    public function overview(Request $req, Response $res): Response
    {
        $t = $this->tid($req);
        return $this->json($res, Compliance::overview($t) + ['privacy_role' => (string)Db::val('SELECT privacy_role FROM tenants WHERE id = ?', [$t])]);
    }

    public function summary(Request $req, Response $res): Response
    {
        return $this->json($res, Compliance::summary($this->tid($req)));
    }

    public function framework(Request $req, Response $res, array $a): Response
    {
        if (!Compliance::has($a['fw'])) throw new ApiException(404, 'not_found', 'Unknown framework.');
        return $this->json($res, ['framework' => Compliance::framework($this->tid($req), $a['fw'])]);
    }

    public function save(Request $req, Response $res, array $a): Response
    {
        $new = Compliance::save($this->tid($req), $a['fw'], rawurldecode($a['ref']), $this->body($req), $this->actor($req));
        return $this->json($res, ['status' => 'ok', 'control' => $new]);
    }

    /** CSV of one framework (?framework=nist-csf) or of all, with status, owner, evidence and review dates. */
    public function export(Request $req, Response $res): Response
    {
        $t = $this->tid($req);
        $want = (string)$this->q($req, 'framework', '');
        if ($want !== '' && !Compliance::has($want)) throw new ApiException(404, 'not_found', 'Unknown framework.');
        $rows = [];
        foreach (array_keys(Compliance::frameworks()) as $fw) {
            if ($want !== '' && $want !== $fw) continue;
            $f = Compliance::framework($t, $fw);
            foreach ($f['controls'] as $c) {
                $rows[] = [$f['name'], $c['ref'], $c['title'], $c['status'], $c['owner'], $c['evidence'], $c['last_reviewed'], $c['next_review'], $c['fact']['text'] ?? '', implode(' ', $c['iso'])];
            }
        }
        Audit::log($this->actor($req), 'export_compliance', $want ?: 'all', null, $t);
        $csv = $this->csv(['Framework', 'Control', 'Title', 'Status', 'Owner', 'Evidence', 'Last reviewed', 'Next review', 'Live platform fact', 'Related ISO 42001 controls'], $rows);
        return $this->raw($res, $csv, 'text/csv; charset=utf-8', 'compliance-' . ($want ?: 'all') . '.csv');
    }

    // ---- privacy registers (NPC / Data Privacy Act) ----
    public function privacy(Request $req, Response $res): Response
    {
        $t = $this->tid($req);
        $sv = Privacy::services($t); $pr = Privacy::processors($t);
        $w = Rbac::can((string)$this->user($req)['role'], 'compliance.write');
        return $this->json($res, ['company' => Privacy::company($t, $w), 'services' => $sv, 'processors' => $pr, 'kpis' => Privacy::kpis($t, $sv, $pr), 'bases' => Privacy::BASES]);
    }

    public function privacyCompany(Request $req, Response $res): Response
    {
        Privacy::saveCompany($this->tid($req), $this->body($req), $this->actor($req));
        return $this->json($res, ['status' => 'ok']);
    }

    public function privacyService(Request $req, Response $res, array $a): Response
    {
        return $this->json($res, ['status' => 'ok', 'profile' => Privacy::saveProfile($this->tid($req), (int)$a['id'], $this->body($req), $this->actor($req))]);
    }

    public function processorSave(Request $req, Response $res, array $a = []): Response
    {
        $id = Privacy::saveProcessor($this->tid($req), isset($a['id']) ? (int)$a['id'] : null, $this->body($req), $this->actor($req));
        return $this->json($res, ['id' => $id], isset($a['id']) ? 200 : 201);
    }

    public function processorDelete(Request $req, Response $res, array $a): Response
    {
        Privacy::deleteProcessor($this->tid($req), (int)$a['id'], $this->actor($req));
        return $this->json($res, ['status' => 'ok']);
    }

    /** CSV of the personal data inventory with PIA status (?kind=services, default) or the vendor list (?kind=processors). */
    public function privacyExport(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $kind = (string)$this->q($req, 'kind', 'services');
        if ($kind === 'processors') {
            $rows = array_map(static fn ($p) => [$p['name'], $p['country'], $p['dpa_status'], $p['dpa_signed_on'], $p['dpa_expires_on'], $p['reference'], $p['services']], Privacy::processors($t));
            $csv = $this->csv(['Vendor', 'Country', 'Agreement status', 'Signed on', 'Ends on', 'Reference', 'AI services'], $rows);
        } else {
            $rows = array_map(static fn ($s) => [$s['service_name'], $s['provider'], $s['data_class'], $s['in_scope'] ? 'yes' : 'no', $s['data_types'], $s['sensitive_data'] ? 'yes' : 'no', $s['data_subjects'], $s['purpose'], $s['lawful_basis'],
                $s['retention'], $s['cross_border'] ? 'yes' : 'no', $s['transfer_countries'], $s['processor_name'], $s['dpa_status'], $s['pia_status'], $s['pia_date'], $s['pia_outcome'], $s['pia_next_review'], $s['pia_reference']], Privacy::services($t));
            $csv = $this->csv(['Service', 'Provider', 'Data class', 'Handles personal data', 'Personal data types', 'Sensitive', 'Data subjects', 'Purpose', 'Lawful basis', 'Retention', 'Transfers abroad', 'Countries', 'Vendor', 'Agreement', 'Assessment', 'Assessed on', 'Outcome', 'Next review', 'Reference'], $rows);
        }
        Audit::log($this->actor($req), 'export_privacy', $kind, null, $t);
        return $this->raw($res, $csv, 'text/csv; charset=utf-8', "privacy-$kind.csv");
    }

    // ---- breach and incident register ----
    public function incidents(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $list = Incidents::list($t);
        return $this->json($res, ['incidents' => $list, 'kpis' => Incidents::kpis($t, $list), 'notify_hours' => Incidents::NOTIFY_HOURS, 'kinds' => Incidents::KINDS,
            'services' => Db::all('SELECT id, service_name FROM ai_services WHERE tenant_id = ? AND archived = 0 AND active = 1 ORDER BY service_name', [$t])]);
    }

    public function incident(Request $req, Response $res, array $a): Response
    {
        return $this->json($res, ['incident' => Incidents::get($this->tid($req), (int)$a['id'])]);
    }

    public function incidentSave(Request $req, Response $res, array $a = []): Response
    {
        $id = Incidents::save($this->tid($req), isset($a['id']) ? (int)$a['id'] : null, $this->body($req), $this->actor($req));
        return $this->json($res, ['id' => $id], isset($a['id']) ? 200 : 201);
    }

    public function incidentNote(Request $req, Response $res, array $a): Response
    {
        $b = $this->body($req);
        Incidents::addNote($this->tid($req), (int)$a['id'], (string)($b['note'] ?? ''), $this->actor($req));
        return $this->json($res, ['status' => 'ok']);
    }

    /** Annual incident report (?year=2026), as JSON for the on-screen report. */
    public function incidentReport(Request $req, Response $res): Response
    {
        $y = (int)$this->q($req, 'year', gmdate('Y'));
        if ($y < 2000 || $y > 2100) throw new ApiException(422, 'validation_failed', 'Invalid year.', ['year' => 'invalid']);
        $t = $this->tid($req);
        Audit::log($this->actor($req), 'view_incident_report', (string)$y, null, $t);
        return $this->json($res, ['report' => Incidents::report($t, $y), 'company' => (string)Db::val('SELECT name FROM tenants WHERE id = ?', [$t]), 'generated_utc' => gmdate('c'), 'notify_hours' => Incidents::NOTIFY_HOURS]);
    }

    public function incidentExport(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $y = (string)$this->q($req, 'year', '');
        $rows = array_map(static fn ($r) => [$r['reference'], $r['title'], $r['kind'], $r['severity'], $r['status'], $r['occurred_at'], $r['detected_at'], $r['aware_at'], $r['affected_count'], $r['sensitive_data'] ? 'yes' : 'no', $r['data_categories'],
            $r['npc_required'], $r['npc_deadline'], $r['npc_notified_at'], $r['npc_reference'], $r['clock'], $r['subjects_notified_at'], $r['root_cause'], $r['actions']],
            array_values(array_filter(Incidents::list($t), static fn ($r) => $y === '' || substr($r['aware_at'], 0, 4) === $y)));
        Audit::log($this->actor($req), 'export_incidents', $y ?: 'all', null, $t);
        return $this->raw($res, $this->csv(['Reference', 'Title', 'Kind', 'Severity', 'Status', 'Occurred (UTC)', 'Detected (UTC)', 'Aware (UTC)', 'People affected (count)', 'Sensitive data', 'Data categories',
            'NPC notice needed', 'NPC deadline (UTC)', 'NPC notified (UTC)', 'NPC reference', 'Notification clock', 'Individuals notified (UTC)', 'Root cause', 'Actions'], $rows), 'text/csv; charset=utf-8', 'incidents-' . ($y ?: 'all') . '.csv');
    }

    // ---- risk register and scoring method ----
    public function risks(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $list = RiskRegister::list($t);
        return $this->json($res, ['risks' => $list, 'kpis' => RiskRegister::kpis($t, $list), 'suggestions' => RiskRegister::suggestions($t), 'method' => RiskRegister::method($t), 'bands' => RiskRegister::BANDS,
            'categories' => RiskRegister::CATEGORIES, 'treatments' => RiskRegister::TREATMENTS, 'services' => Db::all('SELECT id, service_name FROM ai_services WHERE tenant_id = ? AND archived = 0 AND active = 1 ORDER BY service_name', [$t])]);
    }

    public function riskSave(Request $req, Response $res, array $a = []): Response
    {
        $id = RiskRegister::save($this->tid($req), isset($a['id']) ? (int)$a['id'] : null, $this->body($req), $this->actor($req));
        return $this->json($res, ['id' => $id], isset($a['id']) ? 200 : 201);
    }

    public function riskMethod(Request $req, Response $res): Response
    {
        $n = RiskRegister::saveMethod($this->tid($req), $this->body($req), $this->actor($req));
        return $this->json($res, ['status' => 'ok', 'services_rescored' => $n, 'method' => RiskRegister::method($this->tid($req))]);
    }

    public function riskExport(Request $req, Response $res): Response
    {
        $t = $this->tid($req);
        $rows = array_map(static fn ($r) => [$r['reference'], $r['title'], $r['category'], $r['service_name'], $r['likelihood'], $r['impact'], $r['inherent'], $r['inherent_level'], $r['treatment'], $r['treatment_plan'],
            $r['residual_likelihood'], $r['residual_impact'], $r['residual'], $r['status'], $r['owner'], $r['due_date'], $r['treatment_overdue'] ? 'yes' : 'no', $r['accepted_by'], $r['accepted_on'], $r['review_date']], RiskRegister::list($t));
        Audit::log($this->actor($req), 'export_risks', null, null, $t);
        return $this->raw($res, $this->csv(['Reference', 'Risk', 'Category', 'AI service', 'Likelihood', 'Impact', 'Inherent score', 'Inherent level', 'Treatment', 'Plan', 'Residual likelihood', 'Residual impact', 'Residual score', 'Status',
            'Owner', 'Due', 'Overdue', 'Accepted by', 'Accepted on', 'Review date'], $rows), 'text/csv; charset=utf-8', 'risk-register.csv');
    }

    // ---- evidence snapshots ----
    public function snapshots(Request $req, Response $res): Response
    {
        return $this->json($res, ['snapshots' => Snapshots::list($this->tid($req))]);
    }

    public function snapshotTake(Request $req, Response $res): Response
    {
        $b = $this->body($req);
        $id = Snapshots::take($this->tid($req), (string)($b['label'] ?? 'Snapshot ' . gmdate('Y-m-d H:i') . ' UTC'), 'manual', $this->actor($req));
        return $this->json($res, ['id' => $id], 201);
    }

    public function snapshot(Request $req, Response $res, array $a): Response
    {
        $s = Snapshots::get($this->tid($req), (int)$a['id']);
        Audit::log($this->actor($req), 'compliance_snapshot_viewed', $s['label'], ['id' => $s['id']], $this->tid($req));
        return $this->json($res, ['snapshot' => $s]);
    }

    public function snapshotCompare(Request $req, Response $res, array $a): Response
    {
        return $this->json($res, Snapshots::compare($this->tid($req), (int)$a['id']));
    }

    public function snapshotSign(Request $req, Response $res, array $a): Response
    {
        Snapshots::signOff($this->tid($req), (int)$a['id'], $this->body($req), $this->actor($req));
        return $this->json($res, ['status' => 'ok']);
    }

    /** The frozen snapshot as a JSON file for an auditor, with its hash. */
    public function snapshotExport(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $s = Snapshots::get($t, (int)$a['id']);
        Audit::log($this->actor($req), 'export_snapshot', $s['label'], ['id' => $s['id']], $t);
        $out = ['label' => $s['label'], 'taken_at_utc' => $s['taken_at'], 'taken_by' => $s['taken_by'], 'app_version' => $s['app_version'], 'sha256' => $s['payload_hash'], 'intact' => $s['intact'],
            'signed_off_by' => $s['signed_by'], 'signed_off_at_utc' => $s['signed_at'], 'sign_off_note' => $s['sign_note'], 'content' => $s['payload']];
        return $this->raw($res, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'application/json', 'compliance-snapshot-' . $s['id'] . '.json');
    }
}
